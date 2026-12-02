<?php

namespace App\Services\Promo;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Акція Poster (clients.getPromotion) у зручному вигляді.
 * Години акції з Poster не враховуємо: сайт приймає замовлення лише в години «Акції дня».
 *
 * @see https://dev.joinposter.com/docs/v3/web/clients/getPromotion
 */
class PosterPromotion
{
    /** Точка, на яку йдуть замовлення сайту (PosterAuthController::createIncomingOrder). */
    public const SPOT_ID = '4';

    public const CONDITION_SUM = 0;

    public const CONDITION_CATEGORY = 1;

    public const CONDITION_PRODUCT = 2;

    public const RESULT_BONUS = 1;

    public const RESULT_PERCENT = 3;

    /** Спеціальна ціна на товари зі списку (discount_prices). Сайт рахує лише символічну ціну до 1 грн як «N+1». */
    public const RESULT_SPECIAL_PRICE = 4;

    /**
     * @param  array<int, bool>  $weekDays  1 = понеділок … 7 = неділя
     * @param  list<array{type: int, id: int, pcs: int, sum: float}>  $conditions  sum — у гривнях
     * @param  list<array{type: int, id: int}>  $bonusProducts
     * @param  list<array{type: int, id: int, price: float}>  $specialPrices  result_type 4; price — у гривнях
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly array $weekDays,
        public readonly ?Carbon $dateStart,
        public readonly ?Carbon $dateEnd,
        public readonly array $conditions,
        public readonly bool $allConditions,
        public readonly bool $repeat,
        public readonly int $resultType,
        public readonly float $discountPercent,
        public readonly array $bonusProducts,
        public readonly int $bonusPcs,
        public readonly ?float $bonusPercent,
        public readonly bool $onSpot,
        public readonly array $specialPrices = [],
    ) {}

    public static function fromPoster(array $raw): self
    {
        $params = $raw['params'] ?? [];
        $weekDays = [];
        foreach (array_values($params['week_days'] ?? []) as $i => $flag) {
            $weekDays[$i + 1] = (string) $flag === '1';
        }

        return new self(
            id: (int) $raw['promotion_id'],
            name: trim((string) ($raw['name'] ?? '')),
            weekDays: $weekDays,
            dateStart: self::date($raw['date_start'] ?? null),
            dateEnd: self::date($raw['date_end'] ?? null),
            conditions: array_map(fn (array $c) => [
                'type' => (int) ($c['type'] ?? 0),
                'id' => (int) ($c['id'] ?? 0),
                'pcs' => max(1, (int) ($c['pcs'] ?? 1)),
                'sum' => ((int) ($c['sum'] ?? 0)) / 100,
            ], $params['conditions'] ?? []),
            allConditions: ($params['conditions_rule'] ?? 'or') === 'and',
            // 1 — один раз у чеку, 2 — багато разів у чеку (3 — накопичення між чеками сайт не підтримує)
            repeat: (string) ($params['accumulation_type'] ?? '1') === '2',
            resultType: (int) ($params['result_type'] ?? 0),
            discountPercent: (float) ($params['discount_value'] ?? 0),
            bonusProducts: array_map(fn (array $b) => ['type' => (int) $b['type'], 'id' => (int) $b['id']], $params['bonus_products'] ?? []),
            bonusPcs: max(1, (int) ($params['bonus_products_pcs'] ?? 1)),
            bonusPercent: self::bonusPercent($params),
            onSpot: ! isset($params['available_for_spots']) || (bool) ($params['available_for_spots'][self::SPOT_ID] ?? false),
            // у discount_prices тип як в умовах (1 — категорія, 2 — товар), ціна в копійках
            specialPrices: array_map(fn (array $d) => [
                'type' => (int) ($d['type'] ?? 0),
                'id' => (int) ($d['id'] ?? 0),
                'price' => ((int) ($d['price'] ?? 0)) / 100,
            ], $params['discount_prices'] ?? []),
        );
    }

    /** Чи діє акція в цю дату на точці сайту (день тижня й період дії; години — ні). */
    public function activeOn(CarbonInterface $now, bool $ignoreWeekday = false): bool
    {
        if (! $this->onSpot || (! $ignoreWeekday && ! ($this->weekDays[$now->isoWeekday()] ?? false))) {
            return false;
        }
        if ($this->dateStart && $now->lt($this->dateStart)) {
            return false;
        }

        return ! $this->dateEnd || $now->lte($this->dateEnd);
    }

    /** Механіки, які сайт уміє порахувати сам. Решту оператор застосовує на касі вручну. */
    public function supported(): bool
    {
        if ($this->conditions === []) {
            return false;
        }
        foreach ($this->conditions as $c) {
            if (! in_array($c['type'], [self::CONDITION_SUM, self::CONDITION_CATEGORY, self::CONDITION_PRODUCT], true)) {
                return false;
            }
        }

        return match ($this->resultType) {
            self::RESULT_PERCENT => $this->discountPercent > 0 && $this->discountPercent <= 100,
            // подарунок — або товари Poster (безкоштовно), або товари з кошика певної категорії
            self::RESULT_BONUS => $this->bonusPercent !== null && (
                ($this->bonusCategories() !== [] && $this->bonusProductIds() === [] && $this->bonusPercent > 0)
                || ($this->bonusProductIds() !== [] && $this->bonusCategories() === [] && $this->bonusPercent == 100)
            ),
            // «Роли 2+1» як спеціальна ціна 1 грн: на касі за кожні pcs позицій з умови ще одна — по 1 грн
            self::RESULT_SPECIAL_PRICE => $this->specialPrices !== []
                && collect($this->specialPrices)->every(fn ($d) => in_array($d['type'], [self::CONDITION_CATEGORY, self::CONDITION_PRODUCT], true) && $d['price'] <= 1)
                && collect($this->conditions)->every(fn ($c) => $c['type'] !== self::CONDITION_SUM),
            default => false,
        };
    }

    /** Подарунок — позиція з кошика (а не окремий товар Poster). */
    public function freeFromCart(): bool
    {
        return $this->resultType === self::RESULT_SPECIAL_PRICE
            || ($this->resultType === self::RESULT_BONUS && $this->bonusCategories() !== []);
    }

    /** Скільки позицій з кошика безкоштовні за одне виконання умови. */
    public function freePcs(): int
    {
        return $this->resultType === self::RESULT_SPECIAL_PRICE ? 1 : $this->bonusPcs;
    }

    /** Відсоток знижки на безкоштовну позицію з кошика (символічна ціна до 1 грн = 100%). */
    public function freePercent(): float
    {
        return $this->resultType === self::RESULT_SPECIAL_PRICE ? 100.0 : (float) $this->bonusPercent;
    }

    /** @return array{categories: list<int>, products: list<int>} з чого береться безкоштовна позиція */
    public function freePool(): array
    {
        $items = collect($this->resultType === self::RESULT_SPECIAL_PRICE ? $this->specialPrices : $this->bonusProducts);

        return [
            'categories' => $items->where('type', self::CONDITION_CATEGORY)->pluck('id')->values()->all(),
            'products' => $this->resultType === self::RESULT_SPECIAL_PRICE ? $items->where('type', self::CONDITION_PRODUCT)->pluck('id')->values()->all() : [],
        ];
    }

    /**
     * Чи передавати акцію в онлайн-замовлення Poster. Спеціальну ціну каса застосовує сама,
     * тож замовлення йде з усіма позиціями й рядком для оператора.
     */
    public function sendToPoster(): bool
    {
        return $this->resultType !== self::RESULT_SPECIAL_PRICE;
    }

    /** Спеціальна ціна (копійки), якою сайт передає безкоштовну позицію в Poster, коли акцію не передає. */
    public function specialPriceKop(): int
    {
        return (int) round(collect($this->specialPrices)->max('price') * 100);
    }

    /** @return list<int> категорії Poster, з яких подарунок береться з кошика */
    public function bonusCategories(): array
    {
        return collect($this->bonusProducts)->where('type', self::CONDITION_CATEGORY)->pluck('id')->values()->all();
    }

    /** @return list<int> товари Poster, які додаються в подарунок */
    public function bonusProductIds(): array
    {
        return collect($this->bonusProducts)->where('type', self::CONDITION_PRODUCT)->pluck('id')->values()->all();
    }

    /**
     * Знижка на бонусний товар у відсотках. 1 — відсоток (0…100); 3 — фіксована ціна в копійках:
     * символічна ціна до 1 грн (Poster не дає поставити 0) — це подарунок, тобто 100%.
     * Інші варіанти сайт не рахує.
     */
    private static function bonusPercent(array $params): ?float
    {
        $value = (float) ($params['bonus_products_condition_value'] ?? 0);

        return match ((string) ($params['bonus_products_condition_type'] ?? '')) {
            '1' => $value,
            '3' => $value <= 100 ? 100.0 : null,
            default => null,
        };
    }

    private static function date(?string $value): ?Carbon
    {
        if (! $value || str_starts_with($value, '0000')) {
            return null;
        }

        return Carbon::parse($value, config('app.timezone'));
    }
}
