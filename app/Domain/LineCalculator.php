<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/**
 * Résout une ligne de vente à partir de deux valeurs parmi
 * quantité / prix unitaire / total (cahier des charges §5.2, §5.3, §6.1).
 */
final class LineCalculator
{
    public const QTY_SCALE = 3;
    public const PRICE_SCALE = 4;
    public const AMOUNT_SCALE = 2;

    /**
     * @return array{quantity: string, unit_price: string, total: string}
     */
    public static function resolve(?string $quantity, ?string $unitPrice, ?string $total): array
    {
        $q = $quantity === null ? null : Decimal::norm($quantity);
        $p = $unitPrice === null ? null : Decimal::norm($unitPrice);
        $t = $total === null ? null : Decimal::norm($total);

        foreach ([$q, $p, $t] as $v) {
            if ($v !== null && Decimal::isNegative($v)) {
                throw new InvalidArgumentException('Les montants et quantités ne peuvent pas être négatifs.');
            }
        }

        if ($q !== null && $p !== null) {
            $total = Decimal::mul($q, $p, self::AMOUNT_SCALE);

            return self::pack($q, $p, $total);
        }
        if ($q !== null && $t !== null) {
            if (Decimal::isZero($q)) {
                throw new InvalidArgumentException('La quantité doit être supérieure à zéro.');
            }

            return self::pack($q, Decimal::div($t, $q, self::PRICE_SCALE), Decimal::round($t, self::AMOUNT_SCALE));
        }
        if ($p !== null && $t !== null) {
            if (Decimal::isZero($p)) {
                throw new InvalidArgumentException('Impossible de calculer une quantité avec un prix unitaire nul.');
            }

            return self::pack(Decimal::div($t, $p, self::QTY_SCALE), $p, Decimal::round($t, self::AMOUNT_SCALE));
        }

        throw new InvalidArgumentException('Deux valeurs parmi quantité, prix unitaire et total sont nécessaires.');
    }

    /** @return array{quantity: string, unit_price: string, total: string} */
    private static function pack(string $q, string $p, string $t): array
    {
        return [
            'quantity' => Decimal::round($q, self::QTY_SCALE),
            'unit_price' => Decimal::round($p, self::PRICE_SCALE),
            'total' => Decimal::round($t, self::AMOUNT_SCALE),
        ];
    }
}
