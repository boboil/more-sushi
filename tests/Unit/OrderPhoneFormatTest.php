<?php

namespace Tests\Unit;

use App\Http\Controllers\Shop\OrderController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Номер для Poster: повторний код країни (380380…) і зайвий 0 прибираються. */
class OrderPhoneFormatTest extends TestCase
{
    public static function phones(): array
    {
        return [
            ['380991234567'], ['+380 99 123 45 67'], ['0991234567'], ['991234567'], ['80991234567'],
            ['+38 099 123 45 67'], ['380380991234567'], ['+380 380 99 123 45 67'], ['3800991234567'], ['+380 0 99 123 4567'],
        ];
    }

    #[DataProvider('phones')]
    public function test_country_code_is_added_once(string $input): void
    {
        $this->assertSame('380991234567', $this->format($input));
    }

    public function test_landline_and_code_39_are_kept(): void
    {
        $this->assertSame('380443334455', $this->format('044 333 44 55'));
        $this->assertSame('380391234567', $this->format('+380 39 123 45 67'));
    }

    private function format(string $phone): string
    {
        $method = new ReflectionMethod(OrderController::class, 'formatPhoneNumber');

        return $method->invoke((new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor(), $phone);
    }
}
