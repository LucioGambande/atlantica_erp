<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\VatTotals;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;

class OrderPrintService
{
    public function logoBase64(): ?string
    {
        $relativePath = (string) config('invoices.logo_path', 'images/brand/atlantica-terranova-logo.png');
        $absolutePath = public_path($relativePath);

        if (! is_file($absolutePath)) {
            return null;
        }

        $contents = file_get_contents($absolutePath);

        if ($contents === false) {
            return null;
        }

        return base64_encode($contents);
    }

    public function printableStatuses(): array
    {
        return ['pending', 'completed'];
    }

    public function findForPrint(int $orderId): Order
    {
        return Order::query()
            ->with(['customer', 'orderItems.product', 'orderItems.lot'])
            ->whereIn('status', $this->printableStatuses())
            ->findOrFail($orderId);
    }

    public function pdfFilename(Order $order): string
    {
        return 'Albaran-'.$order->id.'.pdf';
    }

    /**
     * @param  array<int, int>  $orderIds
     */
    public function findManyForPrint(array $orderIds): Collection
    {
        return Order::query()
            ->with(['customer', 'orderItems.product', 'orderItems.lot'])
            ->whereIn('status', $this->printableStatuses())
            ->whereIn('id', $orderIds)
            ->orderBy('id')
            ->get();
    }

    public function consolidatedPdfFilename(): string
    {
        return 'Consolidado-pedidos-'.now()->format('Ymd-His').'.pdf';
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<string, mixed>
     */
    public function buildConsolidatedPrintData(Collection $orders, bool $withPrices): array
    {
        $vatRate = VatTotals::rate();

        $lines = $orders
            ->flatMap(fn (Order $order): iterable => $order->orderItems)
            ->groupBy('product_id')
            ->map(function (BaseCollection $items) use ($vatRate): array {
                /** @var OrderItem $first */
                $first = $items->first();
                $quantity = (int) $items->sum('quantity');
                $lineTotal = round((float) $items->sum(fn (OrderItem $item): float => $item->discounted_total), 2);

                return [
                    'description' => $first->product?->name ?? 'Producto',
                    'sku' => $first->product?->sku,
                    'quantity' => $quantity,
                    'vat_rate' => $vatRate,
                    'unit_price' => $quantity > 0 ? round($lineTotal / $quantity, 2) : 0.0,
                    'line_total' => $lineTotal,
                ];
            })
            ->sortBy('description')
            ->values();

        $subtotal = round($lines->sum('line_total'), 2);
        $vatAmount = round($subtotal * $vatRate, 2);
        $total = round($subtotal + $vatAmount, 2);

        return [
            'title' => 'CONSOLIDADO DE PEDIDOS',
            'document_number' => 'Consolidado-'.now()->format('Ymd-His'),
            'with_prices' => $withPrices,
            'generated_at' => now(),
            'orders' => $orders,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'vat_amount' => $vatAmount,
            'total' => $total,
            'vat_rate' => $vatRate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPrintData(Order $order, bool $withPrices): array
    {
        $vatRate = $order->vatRate();
        $issuer = config('invoices.issuer', []);
        $customer = $order->customer;

        $lines = $order->orderItems->map(fn ($item): array => [
            'description' => $item->product?->name ?? 'Línea',
            'lot' => $item->lot?->code,
            'quantity' => (int) $item->quantity,
            'unit_price' => round((float) $item->unit_price, 2),
            'vat_rate' => $vatRate,
            'discount_percent' => round((float) $item->discount_percent, 2),
            'line_total' => round((float) $item->discounted_total, 2),
        ]);

        $subtotal = round($lines->sum(fn (array $line): float => $line['line_total']), 2);
        $vatAmount = round($subtotal * $vatRate, 2);
        $total = round($subtotal + $vatAmount, 2);

        return [
            'order' => $order,
            'title' => 'ALBARÁN',
            'document_number' => 'Albaran-'.$order->id,
            'with_prices' => $withPrices,
            'ordered_at' => Carbon::parse($order->ordered_at ?? $order->created_at),
            'issuer' => $issuer,
            'iban' => $issuer['iban'] ?? null,
            'customer' => [
                'name' => $customer?->name ?? '—',
                'address' => $customer?->address,
                'tax_id' => $customer?->tax_id,
                'postal_code' => $customer?->postal_code,
                'city' => $customer?->city,
                'email' => $customer?->email,
            ],
            'lines' => $lines,
            'subtotal' => $subtotal,
            'vat_amount' => $vatAmount,
            'total' => $total,
            'vat_rate' => $vatRate,
        ];
    }
}
