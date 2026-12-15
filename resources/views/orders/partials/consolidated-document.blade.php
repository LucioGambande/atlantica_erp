@php
    $formatMoney = static fn (float $amount): string => number_format($amount, 2, ',', '.').' €';
    $withPrices = $document['with_prices'];
@endphp

<div class="invoice-page">
    <table width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td valign="top">
                <div class="header-title">{{ $document['title'] }}</div>
                <div style="font-weight: 700; font-size: 12px; margin-top: -4px;">NO VÁLIDO COMO FACTURA</div>
            </td>
            <td align="right" valign="top">
                @if ($logoBase64)
                    <img
                        src="data:image/png;base64,{{ $logoBase64 }}"
                        alt="Atlántica Terranova"
                        class="logo"
                    >
                @endif
            </td>
        </tr>
    </table>

    <table class="meta-table" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label">Documento:</td>
            <td>{{ $document['document_number'] }}</td>
        </tr>
        <tr>
            <td class="meta-label">Generado el:</td>
            <td>{{ $document['generated_at']->format('d/m/Y H:i') }}</td>
        </tr>
        <tr>
            <td class="meta-label">Pedidos incluidos:</td>
            <td>
                @foreach ($document['orders'] as $order)
                    #{{ $order->id }} ({{ $order->customer?->name ?? '—' }}){{ ! $loop->last ? ', ' : '' }}
                @endforeach
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th>Producto</th>
                <th>SKU</th>
                <th class="num">Unidades</th>
                @if ($withPrices)
                    <th class="num">Precio unitario</th>
                    <th class="num">IVA</th>
                    <th class="num">Importe</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($document['lines'] as $line)
                <tr>
                    <td>{{ $line['description'] }}</td>
                    <td>{{ $line['sku'] ?? '—' }}</td>
                    <td class="num">{{ $line['quantity'] }}</td>
                    @if ($withPrices)
                        <td class="num">{{ $formatMoney($line['unit_price']) }}</td>
                        <td class="num">{{ number_format($line['vat_rate'] * 100, 0) }}%</td>
                        <td class="num">{{ $formatMoney($line['line_total']) }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $withPrices ? 6 : 3 }}">Sin líneas</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if ($withPrices)
        <table class="totals-table" cellspacing="0" cellpadding="0">
            <tr>
                <td class="totals-spacer"></td>
                <td class="totals-box">
                    <table width="100%" cellspacing="0" cellpadding="0">
                        <tr>
                            <td class="totals-label">Base imponible</td>
                            <td class="totals-amount">{{ $formatMoney($document['subtotal']) }}</td>
                        </tr>
                        <tr>
                            <td class="totals-label">IVA ({{ number_format($document['vat_rate'] * 100, 0) }}%)</td>
                            <td class="totals-amount">{{ $formatMoney($document['vat_amount']) }}</td>
                        </tr>
                        <tr class="totals-grand">
                            <td class="totals-label">TOTAL</td>
                            <td class="totals-amount">{{ $formatMoney($document['total']) }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    @endif
</div>
