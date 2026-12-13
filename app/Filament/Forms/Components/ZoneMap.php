<?php

namespace App\Filament\Forms\Components;

use App\Models\Shop\DeliveryZone;
use Closure;
use Filament\Forms\Components\Field;

/**
 * Карта (Leaflet + OpenStreetMap) для малювання багатокутника зони доставки.
 * Стан — [[lat, lng], ...].
 */
class ZoneMap extends Field
{
    protected string $view = 'filament.forms.zone-map';

    /** Центр карти за замовчуванням — кафе на Троїцькій. */
    public const CENTER = [50.915289, 34.814198];

    protected function setUp(): void
    {
        parent::setUp();

        $this->default([]);
        $this->rule(fn (): Closure => function (string $attribute, $value, Closure $fail) {
            if (! is_array($value) || count($value) < 3) {
                $fail('Намалюйте межі зони на карті (щонайменше 3 точки).');
            }
        });
        $this->dehydrateStateUsing(fn ($state) => array_values(array_map(
            fn ($p) => [round((float) $p[0], 6), round((float) $p[1], 6)],
            is_array($state) ? $state : [],
        )));
    }

    /** Інші зони — для орієнтиру на карті. */
    public function getOtherZones(): array
    {
        $id = $this->getRecord()?->getKey();

        return DeliveryZone::query()
            ->when($id, fn ($q) => $q->whereKeyNot($id))
            ->orderBy('sort_order')
            ->get()
            ->map(fn (DeliveryZone $z) => ['name' => $z->name, 'color' => $z->color, 'polygon' => $z->polygon ?? []])
            ->all();
    }
}
