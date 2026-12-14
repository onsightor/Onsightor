<?php
declare(strict_types=1);

/**
 * Amounts are stored as integers in minor units (cents), never floats, with their ISO 4217 currency code.
 * Each website has one reporting currency (websites.currency). Totals only ever add amounts in that currency;
 * amounts in other currencies are kept with their own code and shown on their own line. No exchange rates.
 */
final class Money
{
    /** Largest amount one conversion may carry, in major units. */
    public const MAX = 1000000;

    private const ZERO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Offered first in the currency lists. */
    public const COMMON = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'CHF', 'JPY', 'SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'INR', 'BRL', 'MXN', 'MAD', 'DZD', 'TND', 'AED', 'SAR', 'TRY', 'ZAR', 'NZD', 'SGD', 'HKD'];

    public static function decimals(string $cur): int
    {
        if (in_array($cur, self::ZERO_DECIMALS, true)) return 0;
        return in_array($cur, self::THREE_DECIMALS, true) ? 3 : 2;
    }

    public static function validCurrency(mixed $c): ?string
    {
        if (!is_string($c)) return null;
        $c = strtoupper(trim($c));
        return preg_match('~^[A-Z]{3}$~', $c) ? $c : null;
    }

    /**
     * A major-unit amount (49.90, "49.90" or "49,90") to minor units.
     * @return int|false|null  null = no amount given, false = not a valid amount (negative, too large, not a number)
     */
    public static function toMinor(mixed $v, string $cur): int|false|null
    {
        if ($v === null || $v === '') return null;
        if (is_string($v)) {
            $v = str_replace([' ', "\u{a0}"], '', trim($v));
            if (preg_match('~^\d+,\d{1,3}$~', $v)) $v = str_replace(',', '.', $v);
            if (!is_numeric($v)) return false;
            $v = (float)$v;
        }
        if (!is_int($v) && !is_float($v)) return false;
        if (!is_finite((float)$v) || $v < 0 || $v > self::MAX) return false;
        return (int)round($v * 10 ** self::decimals($cur));
    }

    public static function format(int $minor, string $cur): string
    {
        $d = self::decimals($cur);
        $sym = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'INR' => '₹'][$cur] ?? null;
        $n = number_format($minor / 10 ** $d, $d, '.', ',');
        return $sym !== null ? ($cur === 'EUR' ? $n . ' €' : $sym . $n) : $cur . ' ' . $n;
    }

    /** Short form for tiles and tables: whole units once the amount is large. */
    public static function short(int $minor, string $cur): string
    {
        $d = self::decimals($cur);
        if ($d === 0 || abs($minor) < 10000 * 10 ** $d) return self::format($minor, $cur);
        $whole = number_format(round($minor / 10 ** $d), 0, '.', ',');
        $sym = ['USD' => '$', 'GBP' => '£', 'INR' => '₹'][$cur] ?? null;
        return $cur === 'EUR' ? $whole . ' €' : ($sym !== null ? $sym . $whole : $cur . ' ' . $whole);
    }

    /** The website's reporting currency, or null before its first revenue goal. */
    public static function siteCurrency(array $site): ?string
    {
        return self::validCurrency($site['currency'] ?? null);
    }
}
