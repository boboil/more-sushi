<?php

namespace App\Filament\Resources\Shop\DeliveryZones\Pages;

use App\Filament\Resources\Shop\DeliveryZones\DeliveryZoneResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDeliveryZone extends EditRecord
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
