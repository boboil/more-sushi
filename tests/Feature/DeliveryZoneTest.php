<?php

namespace Tests\Feature;

use App\Filament\Resources\Shop\DeliveryZones\Pages\CreateDeliveryZone;
use App\Http\Controllers\Utils\PosterAuthController;
use App\Models\Role;
use App\Models\User;
use Livewire\Livewire;
use App\Models\Shop\Delivery;
use App\Models\Shop\DeliveryZone;
use App\Models\Shop\Order;
use App\Models\Shop\Product;
use App\Services\Promo\PromoDays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Доставка за зонами на карті: бекенд сам визначає зону за точкою і рахує ціну. */
class DeliveryZoneTest extends TestCase
{
    use RefreshDatabase;

    // квадрат навколо центру Сум і більший квадрат-«околиці» навколо нього
    private const CENTER = [[50.90, 34.78], [50.90, 34.83], [50.93, 34.83], [50.93, 34.78]];

    private const OUTSKIRTS = [[50.85, 34.70], [50.85, 34.90], [50.98, 34.90], [50.98, 34.70]];

    private const IN_CENTER = [50.915, 34.814];

    private const IN_OUTSKIRTS = [50.87, 34.75];

    private const OUTSIDE = [51.20, 35.10];

    /** @var list<array> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        app(PromoDays::class)->setEnabled(false);
        $poster = Mockery::mock(PosterAuthController::class);
        $poster->shouldReceive('createIncomingOrder')->andReturnUsing(function ($products, $customer, $delivery, $comment) {
            $this->sent[] = compact('products', 'delivery', 'comment');

            return ['response' => ['incoming_order_id' => count($this->sent)]];
        });
        $this->app->instance(PosterAuthController::class, $poster);
    }

    public function test_point_in_polygon(): void
    {
        $zone = new DeliveryZone(['polygon' => self::CENTER]);

        $this->assertTrue($zone->contains(...self::IN_CENTER));
        $this->assertFalse($zone->contains(...self::IN_OUTSKIRTS));
        $this->assertFalse((new DeliveryZone(['polygon' => [[1, 1], [2, 2]]]))->contains(1.5, 1.5));
    }

    public function test_fee_is_free_from_threshold(): void
    {
        $zone = new DeliveryZone(['cost' => 80, 'free_from' => 700]);
        $this->assertSame(80, $zone->feeFor(699));
        $this->assertSame(0, $zone->feeFor(700));
        $this->assertSame(80, (new DeliveryZone(['cost' => 80, 'free_from' => null]))->feeFor(5000));
    }

    public function test_api_lists_only_active_zones_in_admin_order(): void
    {
        $this->outskirts(['sort_order' => 2]);
        $this->center(['sort_order' => 1]);
        $this->center(['name' => 'Вимкнена', 'is_active' => false]);

        $this->getJson('/api/shop/delivery-zones')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Центр')
            ->assertJsonPath('data.0.freeFrom', 500)
            ->assertJsonPath('data.0.polygon.0', [50.9, 34.78])
            ->assertJsonPath('data.1.name', 'Околиці');
    }

    public function test_zone_is_picked_by_point_and_inner_zone_wins(): void
    {
        $this->center(['sort_order' => 1]);
        $outskirts = $this->outskirts(['sort_order' => 2]);
        $roll = $this->product(300);

        $this->postJson('/api/shop/add-order', $this->order([$roll->id => 1], self::IN_OUTSKIRTS))->assertOk();
        $order = Order::query()->latest('id')->first();
        $this->assertSame($outskirts->id, $order->delivery_zone_id);
        $this->assertSame(100, $order->delivery_cost);
        $this->assertStringContainsString('Доставка: зона «Околиці», 100 грн', $this->sent[0]['comment']);
        $this->assertStringContainsString('https://maps.google.com/?q=50.870000,34.750000', $this->sent[0]['comment']);
        $this->assertSame(10000, $this->sent[0]['delivery']['delivery_price'], 'Poster: ціна доставки в копійках');
        $this->assertEquals(50.87, $this->sent[0]['delivery']['client_address']['lat']);
        $this->assertEquals(34.75, $this->sent[0]['delivery']['client_address']['lng']);

        $this->postJson('/api/shop/add-order', $this->order([$roll->id => 2], self::IN_CENTER))->assertOk();
        $order = Order::query()->latest('id')->first();
        $this->assertSame('Центр', DeliveryZone::find($order->delivery_zone_id)->name);
        $this->assertSame(0, $order->delivery_cost, 'від 500 грн у центрі безкоштовно');
        $this->assertStringContainsString('Доставка: зона «Центр», безкоштовно', $this->sent[1]['comment']);
        $this->assertSame(0, $this->sent[1]['delivery']['delivery_price']);
    }

    public function test_address_outside_zones_is_rejected(): void
    {
        $this->center();

        $this->postJson('/api/shop/add-order', $this->order([$this->product(300)->id => 1], self::OUTSIDE))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer.street' => 'не доставляємо']);
        $this->assertSame([], $this->sent);
    }

    public function test_min_order_for_zone(): void
    {
        $this->outskirts(['min_order' => 400]);

        $this->postJson('/api/shop/add-order', $this->order([$this->product(300)->id => 1], self::IN_OUTSKIRTS))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer.street' => 'Мінімальне замовлення для доставки в зону «Околиці» — 400 грн']);
    }

    public function test_without_point_order_passes_with_note_for_operator(): void
    {
        $this->center();
        Delivery::query()->create(['cost' => 60]);

        $this->postJson('/api/shop/add-order', $this->order([$this->product(300)->id => 1], null))->assertOk();
        $order = Order::query()->latest('id')->first();
        $this->assertNull($order->delivery_zone_id);
        $this->assertSame(60, $order->delivery_cost);
        $this->assertStringContainsString('точку на карті не вказано', $this->sent[0]['comment']);
        $this->assertArrayNotHasKey('delivery_price', $this->sent[0]['delivery'], 'зона невідома — ціну ставить оператор');
    }

    public function test_without_zones_old_single_price_works(): void
    {
        Delivery::query()->create(['cost' => 60]);

        $this->postJson('/api/shop/add-order', $this->order([$this->product(300)->id => 1], self::OUTSIDE))->assertOk();
        $order = Order::query()->latest('id')->first();
        $this->assertNull($order->delivery_zone_id);
        $this->assertSame(60, $order->delivery_cost);
        $this->assertStringNotContainsString('Доставка: зона', $this->sent[0]['comment']);
        $this->assertArrayNotHasKey('delivery_price', $this->sent[0]['delivery'], 'стара схема — без зміни для Poster');
    }

    public function test_pickup_ignores_zones(): void
    {
        $this->center();
        $body = $this->order([$this->product(300)->id => 1], self::OUTSIDE);
        $body['customer']['delivery'] = 'самовивiз';

        $this->postJson('/api/shop/add-order', $body)->assertOk();
        $this->assertNull(Order::query()->latest('id')->first()->delivery_cost);
        $this->assertSame(['service_mode' => 1, 'client_address' => null], $this->sent[0]['delivery']);
    }

    public function test_poster_request_carries_delivery_price(): void
    {
        config(['services.poster.fake_orders' => true]);
        $log = storage_path('logs/poster-fake-orders.log');
        $before = is_file($log) ? filesize($log) : 0;

        (new PosterAuthController())->createIncomingOrder(
            [['product_id' => 1, 'count' => 1]],
            collect(['name' => 'Тест', 'phone' => '+380990000000']),
            ['service_mode' => 3, 'client_address' => ['address1' => 'Соборна 2', 'address2' => '', 'lat' => 50.9, 'lng' => 34.8], 'delivery_price' => 6000],
            'коментар',
        );
        $sent = substr(file_get_contents($log), $before);
        $h = fopen($log, 'r+');
        ftruncate($h, $before); // лог локального тестування не засмічуємо
        fclose($h);
        $this->assertStringContainsString('"delivery_price": 6000', $sent);
        $this->assertStringContainsString('"lat": 50.9', $sent);
    }

    public function test_manager_draws_zone_in_admin(): void
    {
        $manager = User::factory()->create();
        $manager->roles()->attach(Role::query()->create(['name' => 'manager', 'label' => 'Менеджер']));
        $this->actingAs($manager)->get('/admin/delivery-zones/create')->assertOk()->assertSee('leaflet-geoman', false);

        Livewire::test(CreateDeliveryZone::class)
            ->set('data.name', 'Центр')->set('data.cost', 60)->set('data.free_from', 500)
            ->set('data.polygon', [[50.9, 34.78]])
            ->call('create')
            ->assertHasFormErrors(['polygon']);

        Livewire::test(CreateDeliveryZone::class)
            ->set('data.name', 'Центр')->set('data.cost', 60)->set('data.free_from', null)
            ->set('data.polygon', [[50.9, '34.78'], [50.9, 34.83], [50.931234567, 34.83]])
            ->call('create')
            ->assertHasNoFormErrors();

        $zone = DeliveryZone::query()->sole();
        $this->assertSame([[50.9, 34.78], [50.9, 34.83], [50.931235, 34.83]], $zone->polygon);
        $this->assertNull($zone->free_from);
        $this->assertTrue($zone->contains(50.91, 34.8));
    }

    private function center(array $attrs = []): DeliveryZone
    {
        return DeliveryZone::query()->create([
            'name' => 'Центр', 'polygon' => self::CENTER, 'cost' => 60, 'free_from' => 500, ...$attrs,
        ]);
    }

    private function outskirts(array $attrs = []): DeliveryZone
    {
        return DeliveryZone::query()->create([
            'name' => 'Околиці', 'polygon' => self::OUTSKIRTS, 'cost' => 100, 'free_from' => 900, ...$attrs,
        ]);
    }

    private function product(float $price): Product
    {
        static $posterId = 700;

        return Product::query()->create([
            'title' => 'Рол ' . $posterId, 'price' => $price, 'weight' => 250, 'count' => 1, 'isActive' => true,
            'main_image' => 'images/products/test.webp', 'poster_id' => $posterId++,
        ]);
    }

    private function order(array $lines, ?array $point): array
    {
        return [
            'customer' => [
                'name' => 'Тест', 'phone' => '+380991112233', 'delivery' => 'курʼєр',
                'street' => 'вул. Соборна 1', 'building' => '',
                ...($point ? ['lat' => $point[0], 'lng' => $point[1]] : []),
                'payment' => 'готівка', 'sticks' => ['educational' => 0, 'standard' => 1],
                'time' => ['day' => '', 'time' => ''], 'isAsSoonAsPossible' => 'true',
            ],
            'products' => collect($lines)->map(fn ($q, $id) => ['id' => $id, 'quantity' => $q])->values()->all(),
            'sum' => 1000,
        ];
    }
}
