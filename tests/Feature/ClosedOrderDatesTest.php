<?php

namespace Tests\Feature;

use App\Http\Controllers\Utils\PosterAuthController;
use App\Models\Shop\Order;
use App\Models\Shop\Product;
use App\Services\Promo\PromoDays;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Закриті дні: сайт не приймає замовлень на дату з services.shop.closed_dates. */
class ClosedOrderDatesTest extends TestCase
{
    use RefreshDatabase;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shop.closed_dates' => ['2026-12-31']]);
        app(PromoDays::class)->setEnabled(false);
        $poster = Mockery::mock(PosterAuthController::class);
        $poster->shouldReceive('createIncomingOrder')->andReturnUsing(function () {
            return ['response' => ['incoming_order_id' => ++$this->sent]];
        });
        $this->app->instance(PosterAuthController::class, $poster);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_order_for_time_on_closed_day_is_rejected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-30 12:00', 'Europe/Kyiv'));

        $this->postJson('/api/shop/add-order', $this->order('2026-12-31', '18:00'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer.time.day' => 'На 31.12 замовлення не приймаємо']);

        $this->assertSame(0, $this->sent);
        $this->assertSame(0, Order::count());
    }

    public function test_asap_order_on_closed_day_is_rejected(): void
    {
        // 00:30 31 грудня за Києвом — у UTC це ще 30 грудня
        Carbon::setTestNow(Carbon::parse('2026-12-31 00:30', 'Europe/Kyiv'));

        $this->postJson('/api/shop/add-order', $this->order())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer.isAsSoonAsPossible']);

        $this->assertSame(0, $this->sent);
    }

    public function test_other_days_are_accepted(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-30 12:00', 'Europe/Kyiv'));

        $this->postJson('/api/shop/add-order', $this->order())->assertOk();
        $this->postJson('/api/shop/add-order', $this->order('2027-01-01', '14:00'))->assertOk();

        $this->assertSame(2, $this->sent);
    }

    private function order(string $day = '', string $time = ''): array
    {
        $product = Product::query()->create([
            'title' => 'Рол', 'price' => 300, 'weight' => 250, 'count' => 1, 'isActive' => true,
            'main_image' => 'images/products/test.webp', 'poster_id' => 700 + Product::count(),
        ]);

        return [
            'customer' => [
                'name' => 'Тест', 'phone' => '+380991112233', 'delivery' => 'самовивiз',
                'street' => '', 'building' => '',
                'payment' => 'готівка', 'sticks' => ['educational' => 0, 'standard' => 1],
                'time' => ['day' => $day, 'time' => $time], 'isAsSoonAsPossible' => $day ? 'false' : 'true',
            ],
            'products' => [['id' => $product->id, 'quantity' => 1]],
            'sum' => 300,
        ];
    }
}
