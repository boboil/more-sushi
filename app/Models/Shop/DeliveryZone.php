<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Зона доставки — багатокутник на карті зі своєю ціною.
 *
 * @property array<int, array{0: float, 1: float}> $polygon [[lat, lng], ...]
 */
class DeliveryZone extends Model
{
    protected $table = 'delivery_zones';

    protected $fillable = ['name', 'color', 'polygon', 'cost', 'free_from', 'min_order', 'is_active', 'sort_order'];

    protected $casts = [
        'polygon' => 'array',
        'cost' => 'integer',
        'free_from' => 'integer',
        'min_order' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    /** Перша активна зона (за порядком в адмінці), що містить точку. */
    public static function at(float $lat, float $lng): ?self
    {
        return self::query()->active()->get()->first(fn (self $zone) => $zone->contains($lat, $lng));
    }

    /** Ціна доставки для суми кошика (до знижок). */
    public function feeFor(float $subtotal): int
    {
        return $this->free_from !== null && $subtotal >= $this->free_from ? 0 : $this->cost;
    }

    /** Чи лежить точка всередині багатокутника (ray casting). Для міста площинного наближення достатньо. */
    public function contains(float $lat, float $lng): bool
    {
        $points = array_values($this->polygon ?? []);
        $n = count($points);
        if ($n < 3) {
            return false;
        }
        $inside = false;
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$latI, $lngI] = $points[$i];
            [$latJ, $lngJ] = $points[$j];
            if (($latI > $lat) !== ($latJ > $lat)
                && $lng < ($lngJ - $lngI) * ($lat - $latI) / ($latJ - $latI) + $lngI) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** Як зону бачить сайт. */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'color' => $this->color,
            'cost' => $this->cost,
            'freeFrom' => $this->free_from,
            'minOrder' => $this->min_order,
            'polygon' => array_map(fn ($p) => [(float) $p[0], (float) $p[1]], array_values($this->polygon ?? [])),
        ];
    }
}
