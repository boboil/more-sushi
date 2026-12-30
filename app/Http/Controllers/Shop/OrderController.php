<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Utils\PosterAuthController;
use App\Models\Shop\Order;
use App\Models\Landing\Order as LOrder;
use App\Models\Shop\Product;
use App\Models\Shop\Delivery;
use App\Models\Shop\DeliveryZone;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use App\Services\Notifications\PosterOrderAlert;
use App\Models\Shop\PromoDay;
use App\Services\Promo\PromoDays;
use App\Services\Promo\PromoQuote;
use Illuminate\Support\Facades\Log;
use App\Services\Statistics\OrderAttribution;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

class OrderController extends Controller
{
    public function addOrder(Request $request)
    {
        $validatedData = $request->validate([
            'customer.name' => 'required|string|max:255',
            'customer.phone' => ['required', 'regex:/^\+?[0-9]{9,15}$/'],
            'customer.delivery' => 'required|string',
            'customer.street' => 'nullable|string|max:255',
            'customer.building' => 'nullable|string|max:255',
            // точка на карті; з нею бекенд сам визначає зону і ціну доставки
            'customer.lat' => 'nullable|numeric|between:-90,90',
            'customer.lng' => 'nullable|numeric|between:-180,180',
            'customer.payment' => 'required|string',
            'customer.sticks.educational' => 'nullable|integer',
            'customer.sticks.standard' => 'nullable|integer',
            'customer.time.day' => 'nullable|date_format:Y-m-d',
            'customer.time.time' => 'nullable|date_format:H:i',
            'customer.isAsSoonAsPossible' => 'required|string',
            'products' => 'required|array',
            'sum' => 'required|numeric|min:0',
            'gift' => 'nullable|integer',
        ]);
        $this->rejectClosedDate($validatedData['customer']);
        $customer = collect($validatedData['customer']);
        $customer['phone'] = $this->formatPhoneNumber($validatedData['customer']['phone']);
        $products = collect($validatedData['products']);
        $deliveryQuote = $customer['delivery'] === 'курʼєр' ? $this->deliveryQuote($customer, $products) : null;
        // «Акція дня» за правилами Poster: безкоштовні позиції з кошика каса додасть сама як результат акції
        $quote = app(PromoDays::class)->quote(
            $products->groupBy('id')->map(fn ($l) => (int) $l->sum('quantity'))->all(),
            $validatedData['gift'] ?? null,
        );
        $free = $quote?->applied ? $quote->freeItems : [];
        // акцію Poster не передаємо (спеціальна ціна, Ср #97): безкоштовні позиції шлемо окремим рядком
        // з ціною акції (1 грн), щоб каса нічого не застосовувала
        $priced = $free && ! $quote->sendToPoster;
        $posterOrderProducts = [];
        $pricedLines = [];
        foreach ($products as $product) {
            $item = Product::find($product['id']);
            $freeHere = min($product['quantity'], $free[$item->id] ?? 0);
            $free[$item->id] = ($free[$item->id] ?? 0) - $freeHere;
            if ($product['quantity'] - $freeHere > 0) {
                $posterOrderProducts[] = ['product_id' => $item->poster_id, 'count' => $product['quantity'] - $freeHere];
            }
            if ($priced && $freeHere > 0) {
                $pricedLines[] = ['product_id' => $item->poster_id, 'count' => $freeHere, 'price' => $quote->freePrice];
            }
        }
        // інакше безкоштовні позиції каса додасть сама як результат акції
        $posterOrderProducts = [...$posterOrderProducts, ...$pricedLines];
        $service_type = $customer['delivery'] === 'курʼєр' ? 3 : 1;
        $delivery = [
            'service_mode' => 1,
            'client_address' => null
        ];
        if ($service_type === 3) {
            $delivery = [
                'service_mode' => 3,
                'client_address' => [
                    'address1' => $customer['street'],
                    'address2' => $customer['building']
                ]
            ];
            // точка з карти — в адресу клієнта в Poster
            if ($deliveryQuote && $deliveryQuote['lat'] !== null && $deliveryQuote['lng'] !== null) {
                $delivery['client_address']['lat'] = $deliveryQuote['lat'];
                $delivery['client_address']['lng'] = $deliveryQuote['lng'];
            }
            // ціна доставки окремим полем Poster (копійки) — лише коли зона визначена;
            // без зон (стара схема) доставку, як і раніше, додає оператор
            if ($deliveryQuote && $deliveryQuote['zone'] !== null) {
                $delivery['delivery_price'] = $deliveryQuote['cost'] * 100;
            }
        }
        $comment = $this->commentToPosterOrder($customer);
        if ($deliveryQuote && $deliveryQuote['comment'] !== '') {
            $comment = rtrim($comment) . PHP_EOL . $deliveryQuote['comment'] . PHP_EOL;
        }
        $promoLine = $quote
            ? $this->posterPromoComment($quote, $request->input('sum'))
            : $this->promoDayComment($products->pluck('id')->all(), $request->input('sum'));
        if ($promoLine) {
            $comment = rtrim($comment) . PHP_EOL . $promoLine;
        }
        $posterUtil = app(PosterAuthController::class); // через контейнер, щоб у тестах не ходити в Poster
        $promotion = $quote?->posterPromotion() ?? [];
        $posterOrder = $posterUtil->createIncomingOrder($posterOrderProducts, $customer, $delivery, $comment, $promotion);
        if (($promotion || $pricedLines) && ! PosterOrderAlert::accepted($posterOrder)) {
            // Poster не прийняв акцію / ціну — шлемо без неї: замовлення важливіше, акцію оператор бачить у коментарі
            Log::warning('Poster відхилив замовлення з акцією, повтор без акції', ['promotion' => $promotion, 'priced' => $pricedLines, 'response' => $posterOrder]);
            $restored = $products->map(fn ($p) => ['product_id' => Product::find($p['id'])->poster_id, 'count' => $p['quantity']])->all();
            $note = $pricedLines
                ? 'Знижку не застосовано автоматично — зробіть вказані позиції по 1 грн вручну (акцію Poster не застосовуйте)'
                : 'Акцію не застосовано автоматично — застосуйте вручну';
            $posterOrder = $posterUtil->createIncomingOrder($restored, $customer, $delivery, $comment . PHP_EOL . $note);
        }

        $time = Carbon::parse($customer['time']['day'] . $customer['time']['time']);
        $sum = $request->input('sum');
        $order = new Order();
        $order->customer_name = $customer['name'];
        $order->customer_phone = $customer['phone'];
        $order->customer_delivery_type = $customer['delivery'];
        $order->customer_street = $customer['street'];
        $order->customer_building = $customer['building'];
        if ($deliveryQuote) {
            $order->customer_lat = $deliveryQuote['lat'];
            $order->customer_lng = $deliveryQuote['lng'];
            $order->delivery_zone_id = $deliveryQuote['zone']?->id;
            $order->delivery_cost = $deliveryQuote['cost'];
        }
        $order->online_payment = $customer['payment'];
        $order->sticks_educational = $customer['sticks']['educational'];
        $order->sticks_standard = $customer['sticks']['standard'];
        $order->is_as_soon_as_possible = $customer['isAsSoonAsPossible'] == 'true' ? 1 : 0;
        $order->time = $time->toDateTime();
        $order->sum = $sum;
        // звідки прийшов відвідувач (UTM / реферер); у Poster не передаємо
        $order->attribution = OrderAttribution::sanitize($request->input('attribution'));
        $order->save();
        foreach ($products as $product) {
            $order->products()->attach($product['id'], ['shop_product_quantity' => $product['quantity']]);
        }
        // Клієнту все одно відповідаємо «прийнято», а оператору шлемо тривогу в Telegram
        if (! PosterOrderAlert::accepted($posterOrder)) {
            app(PosterOrderAlert::class)->report($order, $posterOrder);
        }
        return new JsonResponse([
            'data' => $order,
            'posterOrder' => $posterOrder
        ]);
    }

    /**
     * Зона і ціна доставки за точкою на карті. Ціну з сайту не беремо — рахуємо тут.
     * Поки зон немає (або старий фронт не шле координат) — стара єдина ціна, оператор уточнює.
     *
     * @return array{zone: ?DeliveryZone, cost: int, lat: ?float, lng: ?float, comment: string}
     */
    private function deliveryQuote($customer, $products): array
    {
        $subtotal = $products->sum(fn ($line) => (float) (Product::find($line['id'])?->price ?? 0) * (int) $line['quantity']);
        $legacyCost = (int) (Delivery::query()->value('cost') ?? 0);
        $legacy = fn (string $note) => [
            'zone' => null, 'lat' => null, 'lng' => null,
            'cost' => $subtotal >= self::LEGACY_FREE_DELIVERY_FROM ? 0 : $legacyCost,
            'comment' => $note,
        ];
        if (! DeliveryZone::query()->active()->exists()) {
            return $legacy('');
        }
        $lat = $customer['lat'] ?? null;
        $lng = $customer['lng'] ?? null;
        if ($lat === null || $lng === null) {
            return $legacy('ДОСТАВКА: точку на карті не вказано — уточніть зону і ціну доставки');
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        $zone = DeliveryZone::at($lat, $lng);
        if (! $zone) {
            throw ValidationException::withMessages([
                'customer.street' => 'На жаль, за цією адресою ми не доставляємо. Оберіть самовивіз або зателефонуйте нам.',
            ]);
        }
        if ($subtotal < $zone->min_order) {
            throw ValidationException::withMessages([
                'customer.street' => "Мінімальне замовлення для доставки в зону «{$zone->name}» — {$zone->min_order} грн",
            ]);
        }
        $cost = $zone->feeFor($subtotal);
        $map = sprintf('https://maps.google.com/?q=%.6F,%.6F', $lat, $lng);

        return [
            'zone' => $zone, 'cost' => $cost, 'lat' => $lat, 'lng' => $lng,
            'comment' => "Доставка: зона «{$zone->name}», " . ($cost > 0 ? "{$cost} грн" : 'безкоштовно') . PHP_EOL . "Точка на карті: {$map}",
        ];
    }

    /**
     * Закриті дні (config services.shop.closed_dates): замовлення на такий день не приймаємо.
     * «Якнайшвидше» — це сьогоднішній день за Києвом, «на час» — обрана дата.
     */
    private function rejectClosedDate(array $customer): void
    {
        $asap = ($customer['isAsSoonAsPossible'] ?? 'true') === 'true' || empty($customer['time']['day']);
        $day = $asap ? Carbon::now('Europe/Kyiv')->toDateString() : $customer['time']['day'];
        if (! in_array($day, config('services.shop.closed_dates', []), true)) {
            return;
        }
        $message = 'На ' . Carbon::parse($day)->format('d.m') . ' замовлення не приймаємо';
        throw ValidationException::withMessages([
            $asap ? 'customer.isAsSoonAsPossible' : 'customer.time.day' => $message,
        ]);
    }

    /** Поріг безкоштовної доставки до появи зон (як FREE_DELIVERY_FROM на фронті). */
    private const LEGACY_FREE_DELIVERY_FROM = 500;

    public function commentToPosterOrder($customer): string
    {
        $delivery = $customer['delivery'] === 'курʼєр' ? $customer['delivery'].': '.$customer['street'] . ' ' . $customer['building'] : $customer['delivery'];
        $time = Carbon::parse($customer['time']['day'] . $customer['time']['time']);
        $comment = "Заказ с сайта" .PHP_EOL;
        $comment .= "Клиент: " . $customer['name'].PHP_EOL;
        $comment .= $delivery .PHP_EOL;
        $comment .= "Оплата: " . $customer['payment'].PHP_EOL;
        $comment .= "Палочки: " . $customer['sticks']['standard'] .' стандартных.'. $customer['sticks']['educational'].' учебных.'.PHP_EOL;
        $comment .= $customer['isAsSoonAsPossible'] == 'true' ? 'Как можно быстрее' : 'На время: '. $time->format('d-m-Y H:i').PHP_EOL;
        return $comment;
    }

    /**
     * Рядок для оператора, якщо зараз діє «Акція дня» і вона стосується замовлення:
     * Poster рахує за своїми цінами, тож знижку з сайту оператор має бачити явно.
     */
    public function promoDayComment(array $productIds, mixed $sum): string
    {
        $promo = app(PromoDays::class)->current();
        if (! $promo) {
            return '';
        }
        $matched = $promo->products->whereIn('id', $productIds);
        // знижка діє лише на товари дня; подарунок без списку товарів — на будь-яке замовлення
        if ($matched->isEmpty() && ($promo->isPercent() || $promo->products->isNotEmpty())) {
            return '';
        }
        $offer = $promo->isPercent() ? "-{$promo->discount_percent}% {$promo->offer_title}" : trim(($promo->gift_badge ? $promo->gift_badge . ' ' : '') . $promo->offer_title);
        $line = 'АКЦІЯ ДНЯ (' . $promo->label() . "): {$offer}";
        if ($matched->isNotEmpty()) {
            $line .= '. Товари: ' . $matched->pluck('title')->map(fn ($t) => trim($t))->implode(', ');
        }

        return $line . '. Сума з сайту: ' . $sum . ' грн';
    }

    /** Рядок для оператора про акцію Poster, яку сайт застосував (або чому ні). */
    public function posterPromoComment(PromoQuote $quote, mixed $sum): string
    {
        $day = PromoDay::query()->where('weekday', $quote->weekday)->first();
        $line = 'АКЦІЯ ДНЯ (' . ($day?->label() ?? $quote->weekday) . ", Poster #{$quote->posterPromotionId})";
        if (! $quote->applied) {
            return $line . ': умови не виконано. Сума з сайту: ' . $sum . ' грн';
        }
        $parts = [];
        if ($quote->gifts) {
            $parts[] = 'Подарунок: ' . collect($quote->gifts)->map(fn ($g) => $g['name'] . ' ×' . $g['count'])->implode(', ');
        }
        if ($quote->freeItems) {
            $titles = Product::query()->whereIn('id', array_keys($quote->freeItems))->pluck('title', 'id');
            $parts[] = ($quote->sendToPoster ? 'Безкоштовно: ' : 'ВЖЕ ВРАХОВАНО (акцію #' . $quote->posterPromotionId . ' на касі НЕ застосовуйте), по 1 грн: ') . collect($quote->freeItems)->map(fn ($n, $id) => trim($titles[$id] ?? "#{$id}") . ' ×' . $n)->implode(', ');
        }
        if ($quote->discount) {
            $parts[] = "Знижка {$quote->discount} грн";
        }

        return $line . ': ' . implode('. ', $parts) . '. Сума з сайту: ' . $sum . ' грн';
    }

    public function index()
    {
        $orders = Order::getTodayOrders();
        dd($orders);
    }

    public function addLandingOrder(Request $request)
    {
        $customer = collect($request->input('customer'));
        $products = collect($request->input('products'));
        $sum = 0;
        foreach ($products as $product) {
            $sum += $product['price'] * $product['quantity'];
        }
        $time = Carbon::parse('31-12-2023 ' . $customer['time']);
        $order = new LOrder();
        $order->name = $customer['name'];
        $order->phone = $this->formatPhoneNumber($customer['phone']);
        $order->address = $customer['address'];
        $order->time = $time->toDateTime();
        $order->sum = $sum;
        $order->save();
        foreach ($products as $product) {
            $order->products()->attach($product['id'], ['shop_product_quantity' => $product['quantity']]);
        }
        return new JsonResponse([
            'data' => $order
        ]);
    }
    private function formatPhoneNumber($phone_number): string
    {
        // як normalizePhoneDigits на фронті: 099…, 8099…, 380 380 99…, 380 0 99… → 38099…
        $phone = preg_replace('/\D/', '', (string) $phone_number);
        foreach (['380', '80', '0'] as $prefix) {
            if (str_starts_with($phone, $prefix)) {
                $phone = substr($phone, strlen($prefix));
                break;
            }
        }
        while (true) {
            if (str_starts_with($phone, '380') && strlen($phone) > 3) {
                $phone = substr($phone, 3);
            } elseif (str_starts_with($phone, '80') && strlen($phone) > 2) {
                $phone = substr($phone, 2);
            } elseif (str_starts_with($phone, '0')) {
                $phone = substr($phone, 1);
            } else {
                break;
            }
        }

        return '380' . $phone;
    }
}
