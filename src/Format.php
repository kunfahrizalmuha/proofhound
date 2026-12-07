<?php
namespace Proofhound;

// One number format for the whole product. The Verifier parses exactly what
// this class prints, so keep both in step.
class Format
{
    const MINUS = "\u{2212}";

    public static function sig(float $a, int $digits = 4): string
    {
        if ($a == 0.0) {
            return '0';
        }
        $dec = $digits - 1 - (int) floor(log10($a));
        $dec = (int) clamp($dec, 0, 14);
        $s = number_format($a, $dec, '.', ',');
        if (strpos($s, '.') !== false) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s;
    }

    public static function compactNum(float $a): string
    {
        $units = [[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']];
        foreach ($units as $u) {
            // 0.9995 of a unit already rounds to 1000 of the unit below, so it is shown as "1B", not "1000M".
            if ($a >= $u[0] * 0.9995) {
                $x = $a / $u[0];
                $dec = $x >= 100 ? 0 : ($x >= 10 ? 1 : 2);
                $s = number_format($x, $dec, '.', '');
                if (strpos($s, '.') !== false) {
                    $s = rtrim(rtrim($s, '0'), '.');
                }
                return $s . $u[1];
            }
        }
        return self::sig($a, 3);
    }

    public static function usd($v, bool $compact = false): string
    {
        $v = num($v);
        if ($v === null) {
            return 'n/a';
        }
        $neg = $v < 0;
        $a = abs($v);
        if ($compact && $a >= 10000) {
            $s = '$' . self::compactNum($a);
        } elseif ($a >= 1000) {
            $s = '$' . number_format($a, 0);
        } elseif ($a >= 1) {
            $s = '$' . number_format($a, 2);
        } elseif ($a == 0.0) {
            $s = '$0';
        } else {
            $s = '$' . self::sig($a, 4);
        }
        return ($neg ? self::MINUS : '') . $s;
    }

    public static function pct($v, bool $signed = true): string
    {
        $v = num($v);
        if ($v === null) {
            return 'n/a';
        }
        $a = abs($v);
        $dec = $a >= 100 ? 0 : ($a >= 10 ? 1 : 2);
        $s = number_format($a, $dec) . '%';
        if (!$signed) {
            return ($v < 0 ? self::MINUS : '') . $s;
        }
        if (round($a, $dec) == 0.0) {
            return number_format(0, $dec) . '%';
        }
        return ($v < 0 ? self::MINUS : '+') . $s;
    }

    public static function count($v): string
    {
        $v = num($v);
        return $v === null ? 'n/a' : number_format((float) round($v), 0);
    }

    public static function amount($v): string
    {
        $v = num($v);
        if ($v === null) {
            return 'n/a';
        }
        $a = abs($v);
        if ($a >= 1e6) {
            return self::compactNum($a);
        }
        if ($a >= 1) {
            return rtrim(rtrim(number_format($a, 2), '0'), '.');
        }
        return self::sig($a, 4);
    }

    public static function hours($v): string
    {
        $v = num($v);
        if ($v === null) {
            return 'n/a';
        }
        if ($v < 1) {
            $m = (int) round($v * 60);
            return $m . ($m === 1 ? ' minute' : ' minutes');
        }
        if ($v < 48) {
            return number_format($v, 1) . ' hours';
        }
        return number_format($v / 24, 1) . ' days';
    }

    public static function display($value, string $unit): string
    {
        switch ($unit) {
            case 'usd':
                return self::usd($value);
            case 'usd_c':
                return self::usd($value, true);
            case 'pct':
                return self::pct($value);
            case 'pct_abs':
                return self::pct($value, false);
            case 'count':
                return self::count($value);
            case 'amount':
                return self::amount($value);
            case 'ratio':
                $v = num($value);
                return $v === null ? 'n/a' : self::sig(abs($v), 3) . 'x';
            case 'score':
                $v = num($value);
                return $v === null ? 'n/a' : number_format($v, 1) . '/100';
            case 'bps':
                return self::count($value) . ' bps';
            case 'sol':
                return self::amount($value) . ' SOL';
            case 'hours':
                return self::hours($value);
            case 'bool':
                return $value ? 'Yes' : 'No';
            case 'address':
                return short_addr((string) $value, 4, 4);
            case 'time':
                return is_numeric($value) ? gmdate('M j, H:i', (int) $value) . ' UTC' : (string) $value;
            default:
                return is_scalar($value) ? (string) $value : json_enc($value);
        }
    }
}
