<?php

namespace App\Support;

class VatTotals
{
    public static function rate(): float
    {
        return (float) config('invoices.default_vat_rate', 0.21);
    }

    public static function factor(?float $rate = null): float
    {
        return round(1 + ($rate ?? static::rate()), 4);
    }

    public static function grossFromNet(float $net, ?float $rate = null): float
    {
        if ($net <= 0) {
            return 0.0;
        }

        return round($net * static::factor($rate), 2);
    }

    public static function netFromGross(float $gross, ?float $rate = null): float
    {
        if ($gross <= 0) {
            return 0.0;
        }

        return round($gross / static::factor($rate), 2);
    }

    /**
     * @return array{net: float, vat: float, gross: float}
     */
    public static function breakdown(float $net, ?float $rate = null): array
    {
        $net = max(0.0, round($net, 2));
        $gross = static::grossFromNet($net, $rate);

        return [
            'net' => $net,
            'vat' => round($gross - $net, 2),
            'gross' => $gross,
        ];
    }
}
