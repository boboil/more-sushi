<?php

namespace App\Http\Controllers\Utils;

use App\Http\Controllers\Controller;
use App\Models\Shop\Category;
use App\Models\Shop\Product;
use App\Models\User;
use App\Services\PosterProductSync;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use GuzzleHttp\Client;
use Intervention\Image\Facades\Image;
use mysql_xdevapi\Exception;

class PosterAuthController extends Controller
{
//    protected $token = "712773:9192826f326dccc5d5e9b2e818b72c5b"; //my token
    protected $token = "726501:18290431aced2defb79f3e103ae5730a"; //Platon token
//    protected $token = "336946:30163278551298e56a8cb453dbfc660f"; //Roman token

    protected $baseUrl = "https://joinposter.com/api/";


    public function posterAuth()
    {
        $account = 'dmlushpi132';
//        $account = 'sofa-spa-jc';
        $code = 'd85b9a4090de3e00c472271689373619';

        $url = "https://$account.joinposter.com/api/v2/auth/access_token";

        $auth = [
            'application_id' => 3028,
            'application_secret' => 'b328dfb03c98097817d00c3d9c671762',
            'grant_type' => 'authorization_code',
            'redirect_uri' => 'https://bot.moresushi.in.ua/admin/auth',
            'code' => $code
        ];

        $data = $this->sendRequest($url, $auth, 'post');
        return $data['access_token'];
    }

    public function getMenu()
    {
        dd('nope');
        $url = 'https://joinposter.com/api/menu.getCategories'
            . '?token=' . $this->token
            . '&fiscal=1';

        $data = $this->sendRequest($url);
//        dd($data);
        $categories_id = [3, 5, 7, 15, 18, 23];

        $selected_categories = [];
        foreach ($data['response'] as $item) {
            if (in_array(intval($item['category_id']), $categories_id)) {
                $selected_categories[] = $item;
            }
        }
//        dd($selected_categories);
        $cat = Category::getEnableCategories();
        dd($cat);

    }

    public function saveImage($url)
    {
        $fullUrl = "https://dmlushpi13.joinposter.com" . $url;
        $filename = basename($fullUrl);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        $availableExt = ['jpg', 'png', 'gif', 'bmp', 'webp', 'jpeg'];
        $client = new Client();
        $response = $client->get($fullUrl);
        Storage::disk('public')->put('products/' . $filename, $response->getBody());
        if (in_array($extension, $availableExt)) {
            $img = Image::make('images/products/' . $filename);
            $path = 'images/products/converted/' . $img->filename . '.webp';
            if (!is_dir(dirname(public_path($path)))) {
                mkdir(dirname(public_path($path)), 0775, true);
            }
            $width = $img->width();
            if ($width > 600) {
                $img->resize(600, 600, function ($constraint) {
                    $constraint->aspectRatio();
                    $constraint->upsize();
                });
            }
            $img->encode('webp', 100)->save($path);
            return $path;
        }

//        Storage::disk('public')->delete('products/' . $filename, $response->getBody());
        return $filename;
    }

    /**
     * Синхронізація товарів з Poster: див. App\Services\PosterProductSync.
     */
    public function getProducts(Request $request)
    {
        $plan = app(PosterProductSync::class)->run();

        return response()->json([
            'status' => 'ok',
            'enabled' => $plan['enable']->count(),
            'disabled' => $plan['disable']->count(),
            'created' => $plan['create']->count(),
        ]);
    }

    /**
     * Товари категорії Poster (як і раніше, type=batchtickets).
     */
    public function menuProducts(int $posterCategoryId): mixed
    {
        return $this->sendRequest('https://joinposter.com/api/menu.getProducts?' . http_build_query([
            'token' => $this->token,
            'category_id' => $posterCategoryId,
            'type' => 'batchtickets',
        ]));
    }

    public function trasformIngridients($data)
    {
        $ingredients = "";

        foreach ($data as $item) {
            if ($ingredients != "") {
                $ingredients .= ", ";
            }
            $ingredients .= $item["ingredient_name"];
        }

        return $ingredients;
    }

    public function transformPrice($price)
    {
        return (int)$price / 100;
    }

    /**
     * @param  array  $promotion  акції для автозастосування на касі: [['id', 'involved_products', 'result_products']]
     */
    public function createIncomingOrder($products, $customer, $delivery, $comment, array $promotion = [])
    {
        $url = 'https://joinposter.com/api/incomingOrders.createIncomingOrder'
            . '?token=' . $this->token;
        $incoming_order = [
            'spot_id' => 4,
            'first_name' => $customer['name'],
            'phone' => $customer['phone'],
            'service_mode' => $delivery['service_mode'],
            'client_address' => $delivery['client_address'],
            'products' => $products,
            'comment' => $comment
        ];
        if (isset($delivery['delivery_price'])) {
            $incoming_order['delivery_price'] = (int) $delivery['delivery_price']; // копійки, лише для service_mode = 3
        }
        if ($promotion) {
            $incoming_order['promotion'] = $promotion;
        }
        if (config('services.poster.fake_orders')) {
            return $this->fakeIncomingOrder($incoming_order);
        }
        return $this->sendRequest($url, $incoming_order, 'post');
    }

    /** Локальне тестування (POSTER_FAKE_ORDERS): замість Poster — рядок у лог, відповідь «прийнято». */
    private function fakeIncomingOrder(array $incomingOrder): array
    {
        $id = 'local-' . now()->format('YmdHis');
        file_put_contents(
            storage_path('logs/poster-fake-orders.log'),
            json_encode(['id' => $id, 'at' => now()->toDateTimeString(), 'order' => $incomingOrder], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL,
            FILE_APPEND,
        );

        return ['response' => ['incoming_order_id' => $id, 'fake' => true]];
    }

    function sendRequest($url, $data = [], $method = 'get')
    {
        $ch = curl_init();
        if ($method == 'post') {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        $headers = [
            'Content-Type: application/x-www-form-urlencoded'
        ];
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $output = curl_exec($ch);
        if ($output === FALSE) {
            return 'CURL Error:' . curl_error($ch);
        }
        curl_close($ch);
        return json_decode($output, true);
    }


    /**
     * Фінансовий звіт Poster (finance.getReport): періоди, категорії і суми в копійках.
     */
    public function getFinanceReport(string $dateFrom = '20261122', string $dateTo = '20261122')
    {
        $url = $this->baseUrl . 'dash.getCategoriesSales?' . http_build_query([
            'token' => $this->token,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);

        return $this->sendRequest($url);
    }

    /** Локальна перевірка: /poster-finance-report?dateFrom=2024-10-01&dateTo=2024-11-01 */
    public function dumpFinanceReport(Request $request)
    {
        dd($this->getFinanceReport(
            $request->query('dateFrom', '20261122'),
            $request->query('dateTo', '20261122'),
        ));
    }

    public function getOrders()
    {
        $today = Carbon::today()->format('Ymd');
        $url = 'https://joinposter.com/api/dash.getTransactions'
            . '?token=' . $this->token.'&status=1&dateFrom='.$today.'&date_to='.$today.'&include_products=true';
        return $this->sendRequest($url);
    }

    public function getAction(string $dateFrom = '20261122', string $dateTo = '20261122')
    {
        $url = $this->baseUrl . 'clients.getPromotions?' . http_build_query([
                'token' => $this->token,
            ]);

        return response()->json($this->sendRequest($url), 200, [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** Одна акція Poster (clients.getPromotion); response — об'єкт акції або null */
    public function getPromotion(int $promotionId)
    {
        $url = $this->baseUrl . 'clients.getPromotion?' . http_build_query([
            'token' => $this->token,
            'promotion_id' => $promotionId,
        ]);

        return $this->sendRequest($url);
    }

    /** Усі товари Poster (menu.getProducts): потрібні категорії й ціни для умов акцій */
    public function getMenuProducts()
    {
        $url = $this->baseUrl . 'menu.getProducts?' . http_build_query(['token' => $this->token]);

        return $this->sendRequest($url);
    }

}
