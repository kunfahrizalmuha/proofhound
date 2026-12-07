<?php
namespace Proofhound;

// Pyth prices read straight from Pyth's push-oracle accounts on Solana
// (PriceUpdateV2, shard 0). The feed ID stored in each account is checked
// against the expected one, and stale prices are reported as stale.
class Pyth
{
    const PROGRAM = 'pythWSnswVUd12oZpeFP8e9CVaEqJg25g1Vtc2biRsT';
    const FEEDS = [
        'SOL' => 'ef0d8b6fda2ceba41da15d4095d1da392a0d2f8ed0c6c7bc0f4cfac8c280b56d',
        'USDC' => 'eaa020c61cc479712813461ce153894a96a6c00b21ed0cfc2798d1f9a9e9c94a',
        'USDT' => '2b89b9dc8fdf9f34709a5b106b472f0f39bb6ca9ce04b0fd7f2e971688e2e53b',
        'PYUSD' => 'c1da1b73d7f01e7ddd54b3766cf7fcd644395ad14f70aa706ec5384c59e76692',
        'USDS' => '77f0971af11cc8bac224917275c1bf55f2319ed5c654a1ca955c82fa2d297ea1',
        'JITOSOL' => '67be9f519b95cf24338801051f9a808eff0a578ccb388db73b7f6fe1de019ffb',
        'MSOL' => 'c2289a6a43d2ce91c6f55caec370f4acc38a2ed477f58813334c6d03749ff2a4',
    ];
    const MAX_AGE = 3600;

    public static function account(string $sym): string
    {
        return Pda::find([pack('v', 0), hex2bin(self::FEEDS[$sym])], self::PROGRAM)[0];
    }

    // Returns sym => ['price', 'conf', 'age', 'fresh', 'account', 'call', 'index'] for the symbols that have an account.
    public static function read(Solana $sol, array $syms): array
    {
        if (!function_exists('gmp_init')) {
            return [];
        }
        $syms = array_values(array_filter($syms, function ($s) {
            return isset(self::FEEDS[$s]);
        }));
        $addrs = [];
        foreach ($syms as $s) {
            $addrs[$s] = self::account($s);
        }
        if (!$addrs) {
            return [];
        }
        $r = $sol->rpc('getMultipleAccounts', [array_values($addrs), ['encoding' => 'base64', 'commitment' => 'confirmed']], 'Pyth price accounts on Solana');
        if (!$r['ok']) {
            return [];
        }
        $out = [];
        $i = 0;
        foreach ($addrs as $s => $a) {
            $idx = $i;
            $v = dig($r['result'], 'value.' . $i++);
            if (!$v || $v['owner'] !== 'rec5EKMGg6MxZYaMdyBfgwp4d5rB9T1VQH5pJv5LtFJ') {
                continue;
            }
            $b = base64_decode($v['data'][0]);
            $o = 40;
            $o += ord($b[$o]) === 0 ? 2 : 1;
            if (bin2hex(substr($b, $o, 32)) !== self::FEEDS[$s]) {
                continue;
            }
            $o += 32;
            $price = unpack('q', substr($b, $o, 8))[1];
            $conf = unpack('P', substr($b, $o + 8, 8))[1];
            $exp = unpack('l', substr($b, $o + 16, 4))[1];
            $pt = unpack('q', substr($b, $o + 20, 8))[1];
            $age = time() - $pt;
            $out[$s] = ['price' => $price * pow(10, $exp), 'conf' => $conf * pow(10, $exp), 'age' => $age, 'fresh' => $age <= self::MAX_AGE, 'account' => $a, 'call' => $r['call'], 'index' => $idx];
        }
        return $out;
    }
}
