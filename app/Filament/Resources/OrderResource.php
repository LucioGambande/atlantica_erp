<?php

namespace App\Filament\Resources;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Support\LotField;
use App\Filament\Support\StatusBadge;
use App\Filament\Support\TableUi;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Services\InvoiceService;
use App\Services\OrderPrintService;
use App\Services\PriceResolutionService;
use App\Support\ErpAuthorization;
use App\Support\LineItemTotals;
use App\Support\VatTotals;
use DomainException;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as RecordsCollection;
use Illuminate\Support\Number;
use RuntimeException;
use Throwable;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $navigationGroup = NavigationGroups::FACTURACION;

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'pedido';

    protected static ?string $pluralModelLabel = 'pedidos';

    protected static ?string $recordTitleAttribute = 'id';

    public static function canViewAny(): bool
    {
        return ErpAuthorization::userCan('manage orders');
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['id'];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['customer', 'invoice', 'orderItems']);
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Order $record */
        return [
            'Cliente' => $record->customer?->name ?? '—',
            'Estado' => $record->status,
        ];
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    public static function invoiceOrderFormSchema(): array
    {
        return [
            Forms\Components\Checkbox::make('generates_stock_movement')
                ->label('Genera movimiento de stock')
                ->helperText('Al facturar, el stock se descuenta automáticamente (puede quedar en negativo).')
                ->default(true),
        ];
    }

    public static function invoiceOrder(Order $order, array $data): ?Invoice
    {
        try {
            $invoice = app(InvoiceService::class)->createFromOrder(
                $order,
                (bool) ($data['generates_stock_movement'] ?? true),
            );

            Notification::make()
                ->title('Factura creada')
                ->body("Factura {$invoice->invoice_number} generada correctamente.")
                ->success()
                ->send();

            return $invoice;
        } catch (RuntimeException $exception) {
            Notification::make()
                ->title('No se pudo facturar el pedido')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        } catch (DomainException $exception) {
            Notification::make()
                ->title('No se pudo facturar el pedido')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('No se pudo facturar el pedido')
                ->body('Ocurrió un error inesperado al generar la factura. Revisá stock o configuración del pedido.')
                ->danger()
                ->send();

            return null;
        }
    }

    public static function recalculateLineTotal(Set $set, Get $get): void
    {
        $qty = max(0, (int) $get('quantity'));
        $unit = max(0, (float) $get('unit_price'));
        $disc = (float) ($get('discount_percent') ?? 0);
        $set('total_price', LineItemTotals::discountedLineTotal($unit, $qty, $disc));
    }

    /**
     * @param  mixed  $lines
     * @return array{net: float, vat: float, gross: float}
     */
    public static function orderItemsVatBreakdown($lines, ?Order $record): array
    {
        if (is_array($lines)) {
            $net = collect($lines)->sum(fn ($row): float => is_array($row) ? (float) ($row['total_price'] ?? 0) : 0);

            return VatTotals::breakdown($net);
        }

        if ($record !== null) {
            $gross = $record->grossAmount();
            $net = VatTotals::netFromGross($gross);

            return ['net' => $net, 'vat' => round($gross - $net, 2), 'gross' => $gross];
        }

        return ['net' => 0.0, 'vat' => 0.0, 'gross' => 0.0];
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Datos del pedido')
                    ->schema([
                        Forms\Components\Select::make('customer_id')
                            ->label('Cliente')
                            ->relationship('customer', 'name')
                            ->required()
                            ->searchable()
                            ->preload(),
                        Forms\Components\Select::make('warehouse_id')
                            ->label('Almacén')
                            ->relationship('warehouse', 'name', fn (Builder $query) => $query->active())
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->helperText('Almacén desde el que se despacha este pedido.'),
                        Forms\Components\Select::make('status')
                            ->label('Estado')
                            ->options([
                                'pending' => 'Pendiente',
                                'completed' => 'Completado',
                                'cancelled' => 'Cancelado',
                            ])
                            ->required()
                            ->default('pending'),
                        Forms\Components\DateTimePicker::make('ordered_at')
                            ->label('Fecha del pedido')
                            ->default(now())
                            ->required(fn (?Order $record): bool => $record === null),
                        Forms\Components\Hidden::make('total_amount')
                            ->default(0),
                        Forms\Components\Placeholder::make('order_subtotal_preview')
                            ->label('Subtotal (sin IVA)')
                            ->content(fn (Get $get, ?Order $record): string => Number::currency(
                                static::orderItemsVatBreakdown($get('orderItems'), $record)['net'],
                                'EUR',
                            )),
                        Forms\Components\Placeholder::make('order_vat_preview')
                            ->label('IVA')
                            ->content(fn (Get $get, ?Order $record): string => Number::currency(
                                static::orderItemsVatBreakdown($get('orderItems'), $record)['vat'],
                                'EUR',
                            )),
                        Forms\Components\Placeholder::make('order_total_preview')
                            ->label('Total (con IVA)')
                            ->content(fn (Get $get, ?Order $record): string => Number::currency(
                                static::orderItemsVatBreakdown($get('orderItems'), $record)['gross'],
                                'EUR',
                            )),
                    ])
                    ->columns(2),
                Forms\Components\Section::make('Líneas del pedido')
                    ->description('PVP al elegir producto (editable). Eliminar con el icono a la derecha.')
                    ->schema([
                        Forms\Components\Repeater::make('orderItems')
                            ->relationship()
                            ->live()
                            ->columns(15)
                            ->minItems(1)
                            ->defaultItems(1)
                            ->itemLabel(null)
                            ->collapsible(false)
                            ->reorderable(false)
                            ->reorderableWithDragAndDrop(false)
                            ->extraAttributes(['class' => 'order-items-one-line'])
                            ->deleteAction(
                                fn ($action) => $action->tooltip(__('Eliminar línea'))
                            )
                            ->schema([
                                Forms\Components\Select::make('product_id')
                                    ->label('Producto')
                                    ->relationship(
                                        name: 'product',
                                        titleAttribute: 'name',
                                        modifyQueryUsing: fn (Builder $query) => $query->orderBy('name'),
                                    )
                                    ->getOptionLabelFromRecordUsing(
                                        fn (Product $record): string => $record->name.' · '.$record->sku
                                    )
                                    ->searchable(['name', 'sku'])
                                    ->preload()
                                    ->required()
                                    ->columnSpan(4)
                                    ->live()
                                    ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                        if (! $state) {
                                            return;
                                        }
                                        $product = Product::query()->find($state);
                                        if ($product) {
                                            $customerId = $get('../../customer_id');
                                            $unitPrice = app(PriceResolutionService::class)
                                                ->resolvePriceForCustomerId($product, $customerId ? (int) $customerId : null);
                                            $set('unit_price', $unitPrice);
                                            $set('unit_price_with_vat', $unitPrice > 0 ? (string) VatTotals::grossFromNet((float) $unitPrice) : '');
                                        }
                                        static::recalculateLineTotal($set, $get);
                                    }),
                                LotField::make()
                                    ->columnSpan(2),
                                Forms\Components\TextInput::make('quantity')
                                    ->label('Cant.')
                                    ->required()
                                    ->integer()
                                    ->minValue(1)
                                    ->default(1)
                                    ->columnSpan(1)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Set $set, Get $get): void {
                                        static::recalculateLineTotal($set, $get);
                                    }),
                                Forms\Components\TextInput::make('unit_price')
                                    ->label('P. unit. (sin IVA)')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->prefix('€')
                                    ->columnSpan(2)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Set $set, Get $get): void {
                                        $net = max(0, (float) $get('unit_price'));
                                        $set('unit_price_with_vat', $net > 0 ? (string) VatTotals::grossFromNet($net) : '');
                                        static::recalculateLineTotal($set, $get);
                                    }),
                                Forms\Components\TextInput::make('unit_price_with_vat')
                                    ->label('P. unit. (con IVA)')
                                    ->dehydrated(false)
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->prefix('€')
                                    ->columnSpan(2)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Set $set, Get $get): void {
                                        $gross = max(0, (float) $get('unit_price_with_vat'));
                                        $net = $gross > 0 ? VatTotals::netFromGross($gross) : 0;
                                        $set('unit_price', (string) $net);
                                        static::recalculateLineTotal($set, $get);
                                    })
                                    ->afterStateHydrated(function (Set $set, Get $get): void {
                                        $net = (float) ($get('unit_price') ?? 0);
                                        $set('unit_price_with_vat', $net > 0 ? (string) VatTotals::grossFromNet($net) : '');
                                    }),
                                Forms\Components\TextInput::make('discount_percent')
                                    ->label('Dto. (%)')
                                    ->numeric()
                                    ->default(0)
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->suffix('%')
                                    ->columnSpan(2)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Set $set, Get $get): void {
                                        static::recalculateLineTotal($set, $get);
                                    }),
                                Forms\Components\TextInput::make('total_price')
                                    ->label('Subtotal')
                                    ->numeric()
                                    ->readOnly()
                                    ->prefix('€')
                                    ->columnSpan(2)
                                    ->dehydrated()
                                    ->default(0),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable()
                    ->toggleable(),
                TableUi::customerLink(
                    Tables\Columns\TextColumn::make('customer.name')
                        ->label('Cliente')
                        ->searchable(isIndividual: true, isGlobal: false)
                        ->sortable()
                        ->toggleable(),
                ),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => StatusBadge::orderLabel($state))
                    ->color(fn (string $state): string => StatusBadge::order($state))
                    ->extraHeaderAttributes(TableUi::headerSelectFilter('status', [
                        'pending' => 'Pendiente',
                        'completed' => 'Completado',
                        'cancelled' => 'Cancelado',
                    ]))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('gross_amount')
                    ->label('Total')
                    ->state(fn (Order $record): float => $record->grossAmount())
                    ->money('EUR')
                    ->sortable(query: function (Builder $query, string $direction): void {
                        $factor = VatTotals::factor();
                        $query->orderByRaw("(orders.total_amount * {$factor}) {$direction}");
                    })
                    ->toggleable(),
                TableUi::invoiceLink(
                    Tables\Columns\TextColumn::make('invoice.invoice_number')
                        ->label('Factura')
                        ->placeholder('—')
                        ->toggleable(),
                ),
                Tables\Columns\TextColumn::make('ordered_at')
                    ->label('Fecha pedido')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pendiente',
                        'completed' => 'Completado',
                        'cancelled' => 'Cancelado',
                    ]),
                Tables\Filters\Filter::make('created_at')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Desde'),
                        Forms\Components\DatePicker::make('until')->label('Hasta'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q) => $q->whereDate('created_at', '>=', $data['from']))
                            ->when($data['until'] ?? null, fn (Builder $q) => $q->whereDate('created_at', '<=', $data['until']));
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('invoiceOrder')
                    ->label('Facturar pedido')
                    ->icon('heroicon-o-document-text')
                    ->color('success')
                    ->visible(fn (Order $record): bool => $record->canBeInvoiced())
                    ->form(static::invoiceOrderFormSchema())
                    ->action(function (Order $record, array $data, $livewire): void {
                        $invoice = static::invoiceOrder($record, $data);

                        if ($invoice !== null) {
                            $livewire->redirect(InvoiceResource::getUrl('edit', ['record' => $invoice]));
                        }
                    }),
                Tables\Actions\Action::make('print')
                    ->label('Imprimir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->visible(fn (Order $record): bool => in_array($record->status, app(OrderPrintService::class)->printableStatuses(), true))
                    ->modalHeading('Imprimir albarán')
                    ->modalSubmitActionLabel('Imprimir')
                    ->form([
                        Forms\Components\Radio::make('with_prices')
                            ->label('Precios')
                            ->options([
                                '1' => 'Con precios',
                                '0' => 'Sin precios',
                            ])
                            ->default('1')
                            ->required(),
                    ])
                    ->action(function (Order $record, array $data, $livewire): void {
                        $url = route('orders.print', [
                            'order' => $record,
                            'with_prices' => $data['with_prices'],
                        ]);

                        $livewire->redirect($url);
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('printConsolidated')
                        ->label('Imprimir consolidado')
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->modalHeading('Imprimir consolidado')
                        ->modalSubmitActionLabel('Imprimir')
                        ->deselectRecordsAfterCompletion()
                        ->form([
                            Forms\Components\Radio::make('with_prices')
                                ->label('Precios')
                                ->options([
                                    '1' => 'Con precios',
                                    '0' => 'Sin precios',
                                ])
                                ->default('1')
                                ->required(),
                        ])
                        ->action(function (RecordsCollection $records, array $data, $livewire): void {
                            $url = route('orders.print.consolidated', [
                                'orders' => $records->pluck('id')->all(),
                                'with_prices' => $data['with_prices'],
                            ]);

                            $livewire->redirect($url);
                        }),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
