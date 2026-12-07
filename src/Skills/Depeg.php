<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Pyth;
use Proofhound\Risk;
use Proofhound\Solana;

// Peg check for Solana stablecoins and liquid staking tokens. Each asset is
// priced three ways (CoinGecko, Pyth read on Solana, and a real Jupiter sale)
// and compared with its fair value: one dollar, or the stake pool's own
// exchange rate read from its account on Solana.
class Depeg
{
    const STABLES = [
        'USDC' => ['mint' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v', 'id' => 'usd-coin', 'dec' => 6, 'pyth' => 'USDC'],
        'USDT' => ['mint' => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB', 'id' => 'tether', 'dec' => 6, 'pyth' => 'USDT'],
        'PYUSD' => ['mint' => '2b1kV6DkPAnxd5ixfnxCpjxmKwqjjaYmCZfHsFu24GXo', 'id' => 'paypal-usd', 'dec' => 6, 'pyth' => 'PYUSD'],
        'USDS' => ['mint' => 'USDSwr9ApdHk5bvJKMjzff41FfuX8bSxdKcR81vTwcA', 'id' => 'usds', 'dec' => 6, 'pyth' => 'USDS'],
    ];
    const LSTS = [
        'JitoSOL' => ['mint' => 'J1toso1uCk3RLmjorhTtrVwY9HJ7X8V9yYac6Y7kGCPn', 'id' => 'jito-staked-sol', 'pool' => 'Jito4APyf642JPZPx3hGc6WWJ8zPKtRbRs4P815Awbb', 'pyth' => 'JITOSOL'],
        'bSOL' => ['mint' => 'bSo13r4TkiE4KumL71LsHTPpL2euBYLFx6h9HP3piy1', 'id' => 'blazestake-staked-sol', 'pool' => 'stk9ApL5HeVAwPLr3TLhDXdZS8ptVu7zp6ov8HFDuMi', 'pyth' => null],
        'JupSOL' => ['mint' => 'jupSoLaHXQiZZTSfEWMTRRgpnyFm8f6sZdosWBjx93v', 'id' => 'jupiter-staked-sol', 'pool' => '8VpRhuxa7sUUepdY3kQiTmX9rS5vx4WgaXiAnXq4KCtr', 'pyth' => null],
        'mSOL' => ['mint' => 'mSoLzYCxHdYgdzU16g5QSh3i5K3z3KZK7ytfqcJm7So', 'id' => 'msol', 'pool' => null, 'pyth' => 'MSOL'],
    ];

    public static function rules(): array
    {
        return ['stable_warn' => 0.5, 'stable_fail' => 2.0, 'lst_warn' => 1.0, 'lst_fail' => 3.0, 'sale_usd' => 10000, 'sale_lst' => 100];
    }

    public static function collect(Ctx $ctx): array
    {
        $L = $ctx->L;
        $R = self::rules();
        $f = [];
        $s = $ctx->begin('fetch', 'Pricing every asset on CoinGecko and reading Pyth and the stake pools on Solana');
        $ids = ['solana'];
        foreach (array_merge(self::STABLES, self::LSTS) as $a) {
            $ids[] = $a['id'];
        }
        $cgp = $ctx->cg->get(CoinGecko::sSimplePrice($ids));
        $pools = [];
        foreach (self::LSTS as $k => $a) {
            if ($a['pool']) {
                $pools[$k] = $a['pool'];
            }
        }
        $pa = $ctx->sol->rpc('getMultipleAccounts', [array_values($pools), ['encoding' => 'base64', 'commitment' => 'confirmed']], 'Stake pool accounts');
        $py = Pyth::read($ctx->sol, ['SOL', 'USDC', 'USDT', 'PYUSD', 'USDS', 'JITOSOL', 'MSOL']);
        $ctx->end($s, $cgp['ok'] ? 'ok' : 'warn', count($py) . ' Pyth accounts read, ' . count($pools) . ' stake pools');
        $cc = $cgp['call'];
        $cgv = function ($id) use ($cgp) {
            return $cgp['ok'] ? num(dig($cgp['json'], $id . '.usd')) : null;
        };
        $f['sol'] = $L->add($cc, 'SOL price (CoinGecko)', $cgv('solana'), 'usd', 'solana.usd');
        $pyE = function ($sym, $label) use ($L, $py) {
            if (!isset($py[$sym]) || !$py[$sym]['fresh']) {
                return null;
            }
            return $L->add($py[$sym]['call'], $label, round($py[$sym]['price'], 8), 'usd', 'value.' . $py[$sym]['index'] . ' (PriceUpdateV2 price, exponent applied)');
        };
        $f['sol_pyth'] = $pyE('SOL', 'SOL price (Pyth on Solana)');

        // Jupiter sales: 10,000 of each stablecoin, 100 of each LST.
        $s = $ctx->begin('quote', 'Quoting real sales on Jupiter: 10,000 of each stablecoin, 100 of each LST');
        $specs = [];
        foreach (self::STABLES as $k => $a) {
            $specs['s' . $k] = ['in' => $a['mint'], 'out' => $k === 'USDC' ? Solana::USDT : Solana::USDC, 'amount' => (string) ($R['sale_usd'] * pow(10, $a['dec'])), 'slippage' => 50, 'label' => 'Jupiter quote: sell 10,000 ' . $k];
        }
        foreach (self::LSTS as $k => $a) {
            $specs['l' . $k] = ['in' => $a['mint'], 'out' => Solana::WSOL, 'amount' => (string) ($R['sale_lst'] * 1000000000), 'slippage' => 50, 'label' => 'Jupiter quote: sell 100 ' . $k];
        }
        $q = $ctx->jup->quotes($specs);
        $ctx->end($s, 'ok', count(array_filter($q, function ($x) {
            return $x['ok'];
        })) . ' of ' . count($q) . ' sales have a route');

        $s = $ctx->begin('score', 'Comparing every price with fair value');
        $c = [];
        $rows = [];
        $worst = 0;
        foreach (self::STABLES as $k => $a) {
            $e = ['cg' => $L->add($cc, $k . ' price (CoinGecko)', $cgv($a['id']), 'usd', $a['id'] . '.usd'), 'py' => $pyE($a['pyth'], $k . ' price (Pyth on Solana)')];
            $x = $q['s' . $k];
            if ($x['ok']) {
                $e['out'] = $L->add($x['call'], $k . ': stablecoin out for 10,000', round((float) $x['json']['outAmount'] / 1e6, 4), 'amount', 'outAmount');
                $e['sale'] = $L->derive($k . ' sale versus one dollar', round(((float) $x['json']['outAmount'] / 1e6 / $R['sale_usd'] - 1) * 100, 3), 'pct', 'Stablecoin received for 10,000 divided by 10,000, minus 1 (the other stablecoin counted at one dollar)', [$e['out']]);
            }
            $devs = [];
            foreach (['cg', 'py'] as $src) {
                if ($e[$src] && $L->has($e[$src])) {
                    $e[$src . '_dev'] = $L->derive($k . ' ' . ($src === 'cg' ? 'CoinGecko' : 'Pyth') . ' deviation from one dollar', round(($L->v($e[$src]) - 1) * 100, 3), 'pct', 'Price minus one dollar, as a percent', [$e[$src]]);
                    $devs[] = abs($L->v($e[$src . '_dev']));
                }
            }
            if (isset($e['sale'])) {
                $devs[] = abs($L->v($e['sale']));
            }
            $mx = $devs ? max($devs) : null;
            $st = $mx === null ? 'unknown' : ($mx >= $R['stable_fail'] ? 'fail' : ($mx >= $R['stable_warn'] ? 'warn' : 'pass'));
            $worst = max($worst, ['unknown' => 0, 'pass' => 0, 'warn' => 1, 'fail' => 2][$st]);
            $bits = [];
            if (isset($e['cg_dev'])) {
                $bits[] = 'CoinGecko ' . $L->t($e['cg']);
            }
            if (isset($e['py_dev'])) {
                $bits[] = 'Pyth ' . $L->t($e['py']);
            } elseif ($a['pyth'] && isset($py[$a['pyth']]) && !$py[$a['pyth']]['fresh']) {
                $bits[] = 'the Pyth price on Solana is out of date';
            }
            if (isset($e['sale'])) {
                $bits[] = 'selling ⟦10,000⟧ on Jupiter gives ' . $L->t($e['out']) . ' (' . $L->t($e['sale']) . ')';
            }
            $c[] = Risk::check('peg_' . strtolower($k), $k . ' holding its value', $st, $k . ' should be worth ⟦$1⟧: ' . implode('; ', $bits) . ($st === 'pass' ? '.' : ', more than ⟦' . ($st === 'fail' ? $R['stable_fail'] : $R['stable_warn']) . '%⟧ off.'), array_values(array_filter([$e['cg'], $e['py'], isset($e['out']) ? $e['out'] : null, isset($e['sale']) ? $e['sale'] : null])));
            $rows[] = [['tok' => ['symbol' => $k, 'name' => 'Stablecoin']], ['t' => '$1.00'], $e['cg'] ? ['e' => $e['cg']] : 'n/a', $e['py'] ? ['e' => $e['py']] : 'n/a', isset($e['sale']) ? ['chg' => $L->v($e['sale']), 'e' => $e['sale']] : 'No route', ['badge' => $st]];
        }
        $solUsd = $L->v($f['sol']);
        $i = 0;
        foreach (self::LSTS as $k => $a) {
            $e = ['cg' => $L->add($cc, $k . ' price (CoinGecko)', $cgv($a['id']), 'usd', $a['id'] . '.usd')];
            if ($a['pool']) {
                $idx = array_search($k, array_keys($pools), true);
                $v = dig($pa, 'result.value.' . $idx);
                if ($pa['ok'] && $v) {
                    $b = base64_decode($v['data'][0]);
                    if (b58_encode(substr($b, 162, 32)) === $a['mint']) {
                        $tl = unpack('P', substr($b, 258, 8))[1];
                        $ps = unpack('P', substr($b, 266, 8))[1];
                        if ($ps > 0) {
                            $e['rate'] = $L->add($pa['call'], $k . ' stake pool rate (SOL per token)', round($tl / $ps, 6), 'ratio', 'value.' . $idx . ' total_lamports / pool_token_supply', ['display' => number_format($tl / $ps, 4) . ' SOL']);
                        }
                    }
                }
            }
            if ($a['pyth']) {
                $e['py'] = $pyE($a['pyth'], $k . ' price (Pyth on Solana)');
            }
            $x = $q['l' . $k];
            if ($x['ok']) {
                $e['out'] = $L->add($x['call'], $k . ': SOL out for 100', round((float) $x['json']['outAmount'] / 1e9, 4), 'sol', 'outAmount');
            }
            // Fair rate: the stake pool's own rate, else CoinGecko's implied rate.
            $fair = null;
            $fairE = null;
            if (isset($e['rate'])) {
                $fair = $L->v($e['rate']);
                $fairE = $e['rate'];
            } elseif ($e['cg'] && $solUsd) {
                $fair = $L->v($e['cg']) / $solUsd;
                $fairE = $L->derive($k . ' rate implied by CoinGecko', round($fair, 6), 'ratio', 'Token price divided by the SOL price, both CoinGecko', [$e['cg'], $f['sol']], ['display' => number_format($fair, 4) . ' SOL']);
            }
            $devs = [];
            if ($fair && isset($e['out'])) {
                $e['sale'] = $L->derive($k . ' sale versus fair rate', round(($L->v($e['out']) / ($R['sale_lst'] * $fair) - 1) * 100, 3), 'pct', 'SOL received for 100 divided by 100 times the fair rate, minus 1', [$e['out'], $fairE]);
                $devs[] = -$L->v($e['sale']);
            }
            if ($fair && isset($e['rate']) && $e['cg'] && $solUsd) {
                $e['cg_dev'] = $L->derive($k . ' CoinGecko versus stake pool rate', round(($L->v($e['cg']) / $solUsd / $fair - 1) * 100, 3), 'pct', 'CoinGecko price over SOL price, divided by the pool rate, minus 1', [$e['cg'], $f['sol'], $fairE]);
            }
            if ($fair && isset($e['py']) && $e['py'] && isset($f['sol_pyth']) && $L->has($f['sol_pyth'])) {
                $e['py_dev'] = $L->derive($k . ' Pyth versus fair rate', round(($L->v($e['py']) / $L->v($f['sol_pyth']) / $fair - 1) * 100, 3), 'pct', 'Pyth price over Pyth SOL price, divided by the fair rate, minus 1', [$e['py'], $f['sol_pyth'], $fairE]);
            }
            $mx = $devs ? max($devs) : null;
            $st = $mx === null ? 'unknown' : ($mx >= $R['lst_fail'] ? 'fail' : ($mx >= $R['lst_warn'] ? 'warn' : 'pass'));
            $worst = max($worst, ['unknown' => 0, 'pass' => 0, 'warn' => 1, 'fail' => 2][$st]);
            $txt = $k . ': ' . ($fairE ? 'it should be worth ' . $L->t($fairE) . (isset($e['rate']) ? ', the rate of its staking pool on Solana' : ', the rate CoinGecko prices imply') : 'no fair rate found');
            if (isset($e['sale'])) {
                $txt .= '; selling ⟦100⟧ on Jupiter gives ' . $L->t($e['out']) . ', ' . $L->t($e['sale']) . ' against that';
            }
            if (isset($e['py_dev'])) {
                $txt .= '; the Pyth price on Solana is ' . $L->t($e['py_dev']) . ' from it';
            }
            $txt .= $st === 'pass' ? '.' : ($st === 'unknown' ? '.' : ', a discount of more than ⟦' . ($st === 'fail' ? $R['lst_fail'] : $R['lst_warn']) . '%⟧.');
            $c[] = Risk::check('peg_' . strtolower($k), $k . ' holding its value', $st, $txt, array_values(array_filter([$fairE, isset($e['out']) ? $e['out'] : null, isset($e['sale']) ? $e['sale'] : null, isset($e['py_dev']) ? $e['py_dev'] : null])));
            $rows[] = [['tok' => ['symbol' => $k, 'name' => 'Liquid staking']], $fairE ? ['e' => $fairE] : 'n/a', isset($e['cg_dev']) ? ['chg' => $L->v($e['cg_dev']), 'e' => $e['cg_dev']] : ($e['cg'] ? ['e' => $e['cg']] : 'n/a'), isset($e['py_dev']) ? ['chg' => $L->v($e['py_dev']), 'e' => $e['py_dev']] : 'n/a', isset($e['sale']) ? ['chg' => $L->v($e['sale']), 'e' => $e['sale']] : 'No route', ['badge' => $st]];
            $i++;
        }
        $fails = 0;
        $warns = 0;
        foreach ($c as $x) {
            $fails += $x['status'] === 'fail' ? 1 : 0;
            $warns += $x['status'] === 'warn' ? 1 : 0;
        }
        $f['fails'] = $L->derive('Assets off their peg', $fails, 'count', 'Stablecoin checks with status Fail', []);
        $f['warns'] = $L->derive('Assets drifting', $warns, 'count', 'Stablecoin checks with status Caution', []);
        $f['assets'] = $L->derive('Assets checked', count($c), 'count', 'Stablecoins and liquid staking tokens checked', []);
        $ctx->end($s, $worst ? 'warn' : 'ok', $fails . ' off peg, ' . $warns . ' drifting');
        $data = [
            'worst' => ['pass', 'warn', 'fail'][$worst],
            'tables' => [[
                'title' => 'Every asset, three ways',
                'sub' => 'Stablecoins against one dollar; liquid staking tokens in SOL against their fair rate. Pyth is read from its price accounts on Solana.',
                'cols' => ['Asset', ['t' => 'Fair', 'num' => true], ['t' => 'CoinGecko', 'num' => true], ['t' => 'Pyth', 'num' => true, 'hide' => true], ['t' => 'Jupiter sale', 'num' => true], 'Status'],
                'rows' => $rows,
            ]],
        ];
        return ['ok' => true, 'subject' => ['name' => 'Solana stablecoins and LSTs', 'symbol' => 'PEG', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $c, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $off = [];
        $drift = [];
        foreach ($T['checks'] as $c) {
            if ($c['status'] === 'fail') {
                $off[] = str_replace(' peg', '', $c['label']);
            } elseif ($c['status'] === 'warn') {
                $drift[] = str_replace(' peg', '', $c['label']);
            }
        }
        $sum = 'Proofhound checked ' . $L->t($f['assets']) . ' Solana stablecoins and liquid staking tokens against CoinGecko, Pyth on Solana and real Jupiter sales. ';
        if ($off) {
            $sum .= '**' . $L->t($f['fails']) . ' off peg: ' . Token::listJoin($off) . '.** ';
        } elseif ($drift) {
            $sum .= '**' . $L->t($f['warns']) . ' drifting: ' . Token::listJoin($drift) . '.** Nothing is off its peg. ';
        } else {
            $sum .= '**Every peg holds.** ';
        }
        $sum .= 'A sale of ⟦10,000⟧ stablecoins or ⟦100⟧ staked SOL is the practical test: it is what you would actually get.';
        $lines = [];
        foreach ($T['checks'] as $c) {
            $lines[] = '- ' . $c['detail'];
        }
        return ['summary' => $sum, 'sections' => [['title' => 'Asset by asset', 'md' => implode("\n", $lines)]]];
    }
}
