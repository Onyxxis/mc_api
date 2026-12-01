<?php

declare(strict_types=1);

namespace App\Domain;

/** Normalise les numéros de téléphone au format E.164 (+<indicatif><numéro>). */
final class PhoneNormalizer
{
    public static function normalize(string $raw, string $defaultCountryCode = '228'): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $hasPlus = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }
        if ($digits === '') {
            return null;
        }
        if (! $hasPlus) {
            $digits = $defaultCountryCode.ltrim($digits, '0');
        }
        $len = strlen($digits);
        if ($len < 8 || $len > 15) {
            return null;
        }

        return '+'.$digits;
    }

    public static function looksLikeEmail(string $identifier): bool
    {
        return str_contains($identifier, '@');
    }
}
