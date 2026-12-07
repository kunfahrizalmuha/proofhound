<?php
namespace Proofhound;

// Program Derived Addresses. Ports Solana's find_program_address: sha256 over
// seeds, bump, program ID and "ProgramDerivedAddress", keeping the first result
// that is NOT a valid ed25519 point. The on-curve test mirrors curve25519-dalek's
// decompress (y is reduced mod p, then u/v must have a square root).
class Pda
{
    private static $p;
    private static $d;
    private static $sqrtM1;

    private static function init(): void
    {
        if (self::$p !== null) {
            return;
        }
        if (!function_exists('gmp_init')) {
            throw new \RuntimeException('The PHP gmp extension is required to derive Solana PDAs.');
        }
        self::$p = gmp_sub(gmp_pow(2, 255), 19);
        // d = -121665 / 121666 mod p
        self::$d = gmp_mod(gmp_mul(gmp_sub(self::$p, 121665), gmp_invert(121666, self::$p)), self::$p);
        self::$sqrtM1 = gmp_powm(2, gmp_div_q(gmp_sub(self::$p, 1), 4), self::$p);
    }

    public static function isOnCurve(string $bytes): bool
    {
        self::init();
        $p = self::$p;
        $b = $bytes;
        $b[31] = chr(ord($b[31]) & 0x7f);
        $y = gmp_mod(gmp_init(bin2hex(strrev($b)), 16), $p);
        $y2 = gmp_mod(gmp_mul($y, $y), $p);
        $u = gmp_mod(gmp_sub($y2, 1), $p);
        $v = gmp_mod(gmp_add(gmp_mul(self::$d, $y2), 1), $p);
        $v3 = gmp_mod(gmp_mul(gmp_mul($v, $v), $v), $p);
        $v7 = gmp_mod(gmp_mul(gmp_mul($v3, $v3), $v), $p);
        $x = gmp_mod(gmp_mul(gmp_mul($u, $v3), gmp_powm(gmp_mod(gmp_mul($u, $v7), $p), gmp_div_q(gmp_sub($p, 5), 8), $p)), $p);
        $vx2 = gmp_mod(gmp_mul($v, gmp_mul($x, $x)), $p);
        if (gmp_cmp($vx2, $u) === 0) {
            return true;
        }
        if (gmp_cmp($vx2, gmp_mod(gmp_neg($u), $p)) === 0) {
            return true;
        }
        return false;
    }

    // Returns [address base58, bump].
    public static function find(array $seeds, string $programId): array
    {
        $prog = b58_decode($programId);
        for ($bump = 255; $bump >= 0; $bump--) {
            $h = hash('sha256', implode('', $seeds) . chr($bump) . $prog . 'ProgramDerivedAddress', true);
            if (!self::isOnCurve($h)) {
                return [b58_encode($h), $bump];
            }
        }
        throw new \RuntimeException('No viable bump seed');
    }

    public static function u64le($n): string
    {
        $n = (int) $n;
        return pack('V', $n & 0xffffffff) . pack('V', ($n >> 32) & 0xffffffff);
    }
}
