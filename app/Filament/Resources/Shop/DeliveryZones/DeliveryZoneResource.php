<?php

namespace App\Filament\Resources\Shop\DeliveryZones;

use App\Filament\Forms\Components\ZoneMap;
use App\Filament\Resources\Shop\DeliveryZones\Pages\CreateDeliveryZone;
use App\Filament\Resources\Shop\DeliveryZones\Pages\EditDeliveryZone;
use App\Filament\Resources\Shop\DeliveryZones\Pages\ListDeliveryZones;
use App\Models\Shop\DeliveryZone;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

class DeliveryZoneResource extends Resource
{
    protected static ?string $model = DeliveryZone::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $slug = 'delivery-zones';

    protected static ?string $modelLabel = 'зону доставки';

    protected static ?string $pluralModelLabel = 'Зони доставки';

    protected static string|UnitEnum|null $navigationGroup = 'Магазин';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Зона')->schema([
                    Grid::make(3)->schema([
                        TextInput::make('name')->label('Назва')->required()->maxLength(255)
                            ->helperText('Бачить клієнт, напр. «Центр», «Ковпаківський район»'),
                        ColorPicker::make('color')->label('Колір на карті')->default('#e4572e')->required(),
                        Toggle::make('is_active')->label('Активна')->default(true)->inline(false),
                        TextInput::make('cost')->label('Ціна доставки, грн')->numeric()->minValue(0)->default(0)->required(),
                        TextInput::make('free_from')->label('Безкоштовно від, грн')->numeric()->minValue(0)->default(500)
                            ->helperText('Сума кошика, від якої доставка безкоштовна. Порожньо — завжди платна'),
                        TextInput::make('min_order')->label('Мінімальне замовлення, грн')->numeric()->minValue(0)->default(0)->required(),
                    ]),
                ])->columnSpanFull(),
                Section::make('Межі зони')
                    ->description('Намалюйте багатокутник інструментом праворуч зверху; вершини можна перетягувати. Інші зони показані пунктиром. Де зони перетинаються, діє та, що вище в списку зон.')
                    ->schema([
                        ZoneMap::make('polygon')->hiddenLabel()->required(),
                    ])->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                ColorColumn::make('color')->label(''),
                TextColumn::make('name')->label('Назва')->searchable(),
                TextColumn::make('cost')->label('Ціна')->suffix(' грн'),
                TextColumn::make('free_from')->label('Безкоштовно від')->suffix(' грн')->placeholder('—'),
                TextColumn::make('min_order')->label('Мін. замовлення')->suffix(' грн'),
                ToggleColumn::make('is_active')->label('Активна'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveryZones::route('/'),
            'create' => CreateDeliveryZone::route('/create'),
            'edit' => EditDeliveryZone::route('/{record}/edit'),
        ];
    }
}
