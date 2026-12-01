<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/**
 * Arithmétique décimale exacte (bcmath). Aucun calcul monétaire en virgule flottante.
 * Classe pure : aucune dépendance au framework.
 */
final class Decimal
{
    private const INTERNAL_SCALE = 12;

    /** Normalise une valeur numérique en chaîne décimale stricte. */
    public static function norm(string|int|float $value): string
    {
        if (is_float($value)) {
            $value = sprintf('%.'.self::INTERNAL_SCALE.'F', $value);
            $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
        }
        $value = trim((string) $value);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new InvalidArgumentException('Valeur décimale invalide.');
        }

        return $value === '-0' ? '0' : $value;
    }

    /** Arrondi « demi vers l'extérieur » à $scale décimales. */
    public static function round(string $value, int $scale): string
    {
        $value = self::norm($value);
        $half = '0.'.str_repeat('0', $scale).'5';
        if ($scale === 0) {
            $half = '0.5';
        }

        return str_starts_with($value, '-')
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }

    public static function add(string $a, string $b, int $scale = 2): string
    {
        return self::round(bcadd(self::norm($a), self::norm($b), self::INTERNAL_SCALE), $scale);
    }

    public static function sub(string $a, string $b, int $scale = 2): string
    {
        return self::round(bcsub(self::norm($a), self::norm($b), self::INTERNAL_SCALE), $scale);
    }

    public static function mul(string $a, string $b, int $scale = 2): string
    {
        return self::round(bcmul(self::norm($a), self::norm($b), self::INTERNAL_SCALE), $scale);
    }

    public static function div(string $a, string $b, int $scale = 2): string
    {
        if (self::cmp($b, '0') === 0) {
            throw new InvalidArgumentException('Division par zéro.');
        }

        return self::round(bcdiv(self::norm($a), self::norm($b), self::INTERNAL_SCALE), $scale);
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp(self::norm($a), self::norm($b), self::INTERNAL_SCALE);
    }

    public static function isNegative(string $a): bool
    {
        return self::cmp($a, '0') < 0;
    }

    public static function isZero(string $a): bool
    {
        return self::cmp($a, '0') === 0;
    }
}
