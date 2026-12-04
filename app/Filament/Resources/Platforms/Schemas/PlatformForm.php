<?php

namespace App\Filament\Resources\Platforms\Schemas;

use App\Connectors\ConnectorManager;
use App\Models\Platform;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PlatformForm
{
    private const ENTITIES = [
        'products' => 'Products',
        'inventory' => 'Inventory',
        'orders' => 'Orders',
        'fulfilment' => 'Fulfilment',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Platform')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(100),
                TextInput::make('slug')->disabled()->dehydrated(false),
                Select::make('status')
                    ->options([
                        Platform::STATUS_ACTIVE => 'On',
                        Platform::STATUS_COMING_SOON => 'Coming soon (visitors can join the waitlist)',
                        Platform::STATUS_HIDDEN => 'Hidden',
                    ])
                    ->required()
                    ->helperText('A platform can only be switched on once its connector is built.')
                    ->rules([
                        fn (?Platform $record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                            if ($value === Platform::STATUS_ACTIVE
                                && $record
                                && ! app(ConnectorManager::class)->isImplemented($record->slug)) {
                                $fail('There is no connector for this platform yet, so it cannot be switched on.');
                            }
                        },
                    ]),
                TextInput::make('sort_order')->numeric()->required()->default(0),
            ]),

            Section::make('Data a visitor can sync')->schema([
                CheckboxList::make('entities')
                    ->options(self::ENTITIES)
                    ->columns(4)
                    ->helperText('Narrow what the wizard offers for this platform.'),
            ]),

            Section::make('Mapping defaults')
                ->description('The field used to recognise a record that already exists, so duplicates are skipped.')
                ->columns(2)
                ->schema([
                    Select::make('mapping_defaults.match_keys.products')->label('Products matched by')
                        ->options(['sku' => 'SKU'])->default('sku')
                        ->helperText('Only SKU matching is built so far.'),
                    Select::make('mapping_defaults.match_keys.inventory')->label('Inventory matched by')
                        ->options(['sku' => 'SKU'])->default('sku'),
                    Select::make('mapping_defaults.match_keys.orders')->label('Orders matched by')
                        ->options(['reference' => 'Order reference']),
                    Select::make('mapping_defaults.match_keys.fulfilment')->label('Fulfilment matched by')
                        ->options(['order_reference' => 'Order reference']),
                ]),
        ]);
    }
}
