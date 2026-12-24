<?php

namespace App\Receivables;

use App\Models\OrderLine;
use App\Models\Product;

/**
 * How many pallets a quantity ships on, for deposits and usage fees. Each
 * line counts on its own, so loose layers ship on (and pay for) one more.
 */
final class PalletCount
{
    public static function for(Product $product, float $quantity, float $baseQuantity): int
    {
        $perPallet = (float) ($product->per_pallet ?? 0);

        return $perPallet > 0
            ? (int) ceil($baseQuantity / $perPallet - 1e-9)
            : (int) ceil($quantity - 1e-9);
    }

    /**
     * Pallets used by the first part of a line, out of the ones it was
     * charged for. The whole line is always exactly what was charged, so a
     * line shipped in several loads never counts more.
     */
    public static function upTo(OrderLine $line, float $quantity, int $charged): int
    {
        if ($charged <= 0 || $quantity <= 0) {
            return 0;
        }

        if ($line->product === null || $quantity + 1e-9 >= (float) $line->quantity) {
            return $charged;
        }

        return min($charged, self::for($line->product, $quantity, $quantity * (float) ($line->unit_factor ?: 1)));
    }
}
