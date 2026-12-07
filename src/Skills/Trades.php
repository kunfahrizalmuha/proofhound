<?php
namespace Proofhound\Skills;

use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Wallet trades: what a wallet has been buying and selling on Solana. Reads the wallet's DEX
// trades from CoinGecko (the last 30 days, newest first, one page; CoinGecko leaves out trades it
// flags as anomalous), adds them up by direction, by token and by DEX, names the tokens with
// CoinGecko's token data and runs a light token check on the tokens it bought most, so a reader
// thinking of copying the wallet sees what kind of tokens it buys.
class Trades
{
    const DAYS = 30;     // CoinGecko's longest window for wallet trades
    const PAGE = 300;    // CoinGecko's largest page
    const SCREEN = 3;    // tokens bought most that get a light token check
    const ROWS = 8;
    const LATEST = 10;
    const BUSY = 100;    // trades a day that read as automated trading
    // The money side of a trade: buying with these is buying, selling into them is selling.
    const CASH = [Solana::WSOL, Solana::USDC, Solana::USDT];

    public static function meta(): array
    {
        return [
            'kind' => 'trades',
            'label' => 'Wallet trades',
            'cmd' => 'trades',
            'emoji' => "\u{1F4D2}",
            'mcp' => 'wallet_trades',
            'needs' => 'wallet',
            'optional' => false,
            'match' => '/\b(?:wallet(?:\'s)? trades|trade history|what (?:is|has|did) (?:this|that|the) wallet (?:been )?(?:buying|selling|trading|buy|sell|trade)|copy[- ]?trad(?:e|ing) check|recent swaps)\b/',
            'plan' => 'Plan: read the wallet\'s trades on CoinGecko, add up what it bought and sold, where it trades and how often, and check the tokens it bought most.',
            'blurb' => 'What a wallet has been buying and selling: how often it trades, its buys against its sells, the tokens it bought most with a quick risk check, and the trading apps it uses.',
            'every' => null,
            'example' => '5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1',
        ];
    }

    public static function title(array $T): string
    {
        $a = isset($T['subject']['address']) ? (string) $T['subject']['address'] : '';
        return 'Wallet trades, ' . ($a !== '' ? short_addr($a) . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();
        $addr = Trail::address($opt);
        if ($addr === null) {
            return ['ok' => false, 'error' => 'Wallet trades needs a Solana wallet address, for example ' . self::meta()['example'] . '.'];
        }
        $subject = ['address' => $addr, 'name' => 'Wallet ' . short_addr($addr), 'symbol' => 'WALLET', 'image' => null, 'mint' => null];

        $s = $ctx->begin('fetch', 'Checking that the address is a wallet');
        $bad = Trail::notWallet($ctx, $addr);
        if ($bad !== null) {
            $ctx->end($s, 'error', 'Not a wallet');
            return ['ok' => false, 'error' => $bad];
        }
        $ctx->end($s, 'ok', 'Wallet ' . short_addr($addr));

        $s = $ctx->begin('fetch', 'Reading the wallet\'s trades and the names of Solana DEXes from CoinGecko');
        $r = $ctx->cg->batch([
            'trades' => ['path' => '/onchain/networks/solana/wallets/' . $addr . '/trades', 'params' => ['per_page' => self::PAGE, 'from' => gmdate('Y-m-d\TH:i', $now - self::DAYS * 86400 + 3600), 'to' => gmdate('Y-m-d\TH:i', $now)], 'ttl' => 120, 'label' => 'Wallet trades, last 30 days', 'docs' => 'wallet-trades'],
            'dexes' => ['path' => '/onchain/networks/solana/dexes', 'ttl' => 86400, 'label' => 'Solana DEX names', 'docs' => 'dexes-list'],
        ]);
        if (!$r['trades']['ok']) {
            $ctx->end($s, 'error', 'No answer: ' . $r['trades']['error']);
            return ['ok' => false, 'error' => in_array($r['trades']['status'], [400, 404], true) ? 'CoinGecko has no trade history for this address.' : 'CoinGecko did not return the wallet\'s trades: ' . $r['trades']['error']];
        }
        $tc = $r['trades']['call'];
        $more = (bool) dig($r['trades']['json'], 'meta.next_cursor');
        $dexName = [];
        if ($r['dexes']['ok']) {
            foreach ((array) dig($r['dexes']['json'], 'data', []) as $x) {
                if (!empty($x['id'])) {
                    $dexName[(string) $x['id']] = trim((string) dig($x, 'attributes.name', $x['id']));
                }
            }
        }
        $rows = [];
        foreach ((array) dig($r['trades']['json'], 'data', []) as $i => $d) {
            $a = isset($d['attributes']) && is_array($d['attributes']) ? $d['attributes'] : null;
            if (!$a || !empty($a['is_anomalous'])) {
                continue;
            }
            $usd = num(isset($a['volume_in_usd']) ? $a['volume_in_usd'] : null);
            $ts = isset($a['block_timestamp']) ? strtotime((string) $a['block_timestamp']) : false;
            $kind = isset($a['kind']) ? (string) $a['kind'] : '';
            $gave = isset($a['from_token_address']) ? (string) $a['from_token_address'] : '';
            $got = isset($a['to_token_address']) ? (string) $a['to_token_address'] : '';
            if ($usd === null || $usd < 0 || !$ts || !in_array($kind, ['buy', 'sell'], true) || $gave === '' || $got === '') {
                continue;
            }
            $dex = isset($a['pool_dex']) ? (string) $a['pool_dex'] : '';
            $rows[] = [
                'i' => $i, 'kind' => $kind, 'usd' => (float) $usd, 'ts' => (int) $ts, 'tx' => (string) (isset($a['tx_hash']) ? $a['tx_hash'] : ''),
                'gave' => $gave, 'got' => $got, 'gave_amt' => num(isset($a['from_token_amount']) ? $a['from_token_amount'] : null), 'got_amt' => num(isset($a['to_token_amount']) ? $a['to_token_amount'] : null),
                'dex' => $dex, 'dex_name' => isset($dexName[$dex]) ? $dexName[$dex] : ucwords(str_replace(['-', '_'], ' ', $dex)),
            ];
        }
        $ctx->end($s, 'ok', count($rows) . ' trades read' . ($more ? ', more exist' : ''));
        $data = ['at' => $now, 'address' => $addr, 'empty' => false, 'capped' => $more, 'tables' => [], 'charts' => []];
        if (!$rows) {
            $data['empty'] = true;
            return ['ok' => true, 'empty' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
        }
        $last = count($rows) - 1;

        // By token: a token is bought when the wallet receives it and sold when the wallet gives it.
        $toks = [];
        $touch = function ($m, $ts) use (&$toks) {
            if (!isset($toks[$m])) {
                $toks[$m] = ['mint' => $m, 'buy' => 0.0, 'sell' => 0.0, 'nb' => 0, 'ns' => 0, 'last' => $ts, 'symbol' => short_addr($m), 'name' => '', 'image' => null];
            }
            $toks[$m]['last'] = max($toks[$m]['last'], $ts);
        };
        $nBuy = 0;
        $nSell = 0;
        $usdBuy = 0.0;
        $usdSell = 0.0;
        $dexes = [];
        foreach ($rows as $x) {
            if ($x['kind'] === 'buy') {
                $nBuy++;
                $usdBuy += $x['usd'];
            } else {
                $nSell++;
                $usdSell += $x['usd'];
            }
            if (!in_array($x['got'], self::CASH, true)) {
                $touch($x['got'], $x['ts']);
                $toks[$x['got']]['buy'] += $x['usd'];
                $toks[$x['got']]['nb']++;
            }
            if (!in_array($x['gave'], self::CASH, true)) {
                $touch($x['gave'], $x['ts']);
                $toks[$x['gave']]['sell'] += $x['usd'];
                $toks[$x['gave']]['ns']++;
            }
            $k = $x['dex'] !== '' ? $x['dex'] : 'unknown';
            if (!isset($dexes[$k])) {
                $dexes[$k] = ['id' => $k, 'name' => $x['dex'] !== '' ? $x['dex_name'] : 'Unknown', 'n' => 0, 'usd' => 0.0];
            }
            $dexes[$k]['n']++;
            $dexes[$k]['usd'] += $x['usd'];
        }

        // Names and logos of the tokens traded most, from CoinGecko's token data.
        uasort($toks, function ($a, $b) {
            return ($b['buy'] + $b['sell']) <=> ($a['buy'] + $a['sell']);
        });
        $named = array_slice(array_keys($toks), 0, 30);
        foreach ($rows as $x) {
            foreach (['gave', 'got'] as $side) {
                if (count($named) < 30 && !in_array($x[$side], $named, true) && is_sol_address($x[$side])) {
                    $named[] = $x[$side];
                }
            }
        }
        $named = array_values(array_filter($named, 'is_sol_address'));
        $info = [];
        if ($named) {
            $s = $ctx->begin('fetch', 'Naming the tokens with CoinGecko token data');
            $ti = $ctx->cg->get(['path' => '/onchain/networks/solana/tokens/multi/' . implode(',', $named), 'ttl' => 600, 'label' => 'Names and logos of the tokens traded', 'docs' => 'tokens-data-contract-addresses']);
            if ($ti['ok']) {
                foreach ((array) dig($ti['json'], 'data', []) as $t) {
                    $m = (string) dig($t, 'attributes.address', '');
                    if ($m !== '') {
                        $img = dig($t, 'attributes.image_url');
                        $info[$m] = ['symbol' => mb_substr(trim((string) dig($t, 'attributes.symbol', '')), 0, 16), 'name' => trim((string) dig($t, 'attributes.name', '')), 'image' => is_string($img) && strpos($img, 'missing') === false ? $img : null];
                    }
                }
            }
            $ctx->end($s, $ti['ok'] ? 'ok' : 'warn', $ti['ok'] ? count($info) . ' tokens named' : 'No names: ' . $ti['error']);
        }
        $symOf = function ($m) use ($info) {
            if ($m === Solana::WSOL) {
                return 'SOL';
            }
            return isset($info[$m]) && $info[$m]['symbol'] !== '' ? $info[$m]['symbol'] : short_addr($m);
        };
        foreach ($toks as $m => $t) {
            $toks[$m]['symbol'] = $symOf($m);
            $toks[$m]['name'] = isset($info[$m]) ? $info[$m]['name'] : '';
            $toks[$m]['image'] = isset($info[$m]) ? $info[$m]['image'] : null;
        }

        // Totals.
        $s = $ctx->begin('score', 'Adding up buys, sells, tokens and DEXes');
        $n = count($rows);
        $vol = ['call' => $tc, 'path' => 'data[*].attributes.volume_in_usd'];
        $f['n'] = $L->derive('Trades read', $n, 'count', 'Trades in CoinGecko\'s answer, newest first, without the ones it flags as anomalous', [], ['call' => $tc, 'path' => 'data[*]']);
        $f['n_buy'] = $L->derive('Buys', $nBuy, 'count', 'Trades CoinGecko labels buy', [], ['call' => $tc, 'path' => 'data[*].attributes.kind']);
        $f['n_sell'] = $L->derive('Sells', $nSell, 'count', 'Trades CoinGecko labels sell', [], ['call' => $tc, 'path' => 'data[*].attributes.kind']);
        $f['usd_buy'] = $L->derive('Value of the buys', round($usdBuy, 2), 'usd_c', 'Sum of volume_in_usd over the buys', [], $vol);
        $f['usd_sell'] = $L->derive('Value of the sells', round($usdSell, 2), 'usd_c', 'Sum of volume_in_usd over the sells', [], $vol);
        $f['usd'] = $L->derive('Value of all trades', round($usdBuy + $usdSell, 2), 'usd_c', 'Value of the buys plus value of the sells', [$f['usd_buy'], $f['usd_sell']]);
        $f['avg'] = $L->derive('Average trade', round(($usdBuy + $usdSell) / $n, 2), 'usd', 'Value of all trades divided by trades read', [$f['usd'], $f['n']]);
        $f['newest'] = $L->add($tc, 'Newest trade read', $rows[0]['ts'], 'time', 'data[' . $rows[0]['i'] . '].attributes.block_timestamp');
        $f['oldest'] = $L->add($tc, 'Oldest trade read', $rows[$last]['ts'], 'time', 'data[' . $rows[$last]['i'] . '].attributes.block_timestamp');
        $spanH = ($rows[0]['ts'] - $rows[$last]['ts']) / 3600;
        $f['span'] = $L->derive('Time covered by the trades read', round($spanH, 2), 'hours', 'Newest trade time minus oldest trade time', [$f['newest'], $f['oldest']]);
        // A full window spreads the trades over thirty days; a capped one over the time it covers.
        $days = $more ? max($spanH / 24, 1 / 24) : self::DAYS;
        $perDay = round($n / $days, 1);
        $f['per_day'] = $L->derive('Trades a day', $perDay, 'amount', $more ? 'Trades read divided by the days they cover' : 'Trades read divided by the thirty days CoinGecko covers', $more ? [$f['n'], $f['span']] : [$f['n']]);
        $f['tokens'] = $L->derive('Different tokens traded', count($toks), 'count', 'Distinct tokens bought or sold, not counting SOL, USDC and USDT', [], ['call' => $tc, 'path' => 'data[*].attributes.from_token_address, to_token_address']);

        // Tokens: evidence for the ones shown.
        $tokTop = [];
        $k = 0;
        foreach (array_slice($toks, 0, self::ROWS, true) as $m => $t) {
            $k++;
            $L->prefix = Token::stripNums($t['symbol']) . ': ';
            $t['rank'] = $k;
            $t['e_buy'] = $t['nb'] ? $L->derive('value bought', round($t['buy'], 2), 'usd_c', 'Sum of volume_in_usd over trades that gave the wallet this token', [], $vol) : null;
            $t['e_nb'] = $t['nb'] ? $L->derive('trades buying it', $t['nb'], 'count', 'Trades that gave the wallet this token', [], ['call' => $tc, 'path' => 'data[*].attributes.to_token_address']) : null;
            $t['e_sell'] = $t['ns'] ? $L->derive('value sold', round($t['sell'], 2), 'usd_c', 'Sum of volume_in_usd over trades where the wallet gave this token', [], $vol) : null;
            $t['e_ns'] = $t['ns'] ? $L->derive('trades selling it', $t['ns'], 'count', 'Trades where the wallet gave this token', [], ['call' => $tc, 'path' => 'data[*].attributes.from_token_address']) : null;
            $t['e_n'] = $L->derive('trades', $t['nb'] + $t['ns'], 'count', 'Trades buying it plus trades selling it', array_filter([$t['e_nb'], $t['e_ns']]));
            $L->prefix = '';
            $t += ['screen' => null];
            $tokTop[$m] = $t;
        }

        // DEXes.
        uasort($dexes, function ($a, $b) {
            return $b['n'] <=> $a['n'];
        });
        $dexTop = [];
        foreach (array_slice($dexes, 0, 5, true) as $id => $x) {
            $L->prefix = Token::stripNums($x['name']) . ': ';
            $x['e_n'] = $L->derive('trades on this DEX', $x['n'], 'count', 'Trades whose pool_dex is ' . $id, [], ['call' => $tc, 'path' => 'data[*].attributes.pool_dex']);
            $x['e_usd'] = $L->derive('value traded on this DEX', round($x['usd'], 2), 'usd_c', 'Sum of volume_in_usd over trades on this DEX', [], $vol);
            $x['e_share'] = $L->derive('share of the trades', round($x['n'] / $n * 100, 2), 'pct_abs', 'Trades on this DEX divided by trades read', [$x['e_n'], $f['n']]);
            $L->prefix = '';
            $dexTop[] = $x;
        }
        $ctx->end($s, 'ok', $n . ' trades, ' . count($toks) . ' tokens, ' . count($dexes) . ' DEXes');

        // A light token check on the tokens it bought most.
        $buys = array_values(array_filter($toks, function ($t) {
            return $t['nb'] > 0;
        }));
        usort($buys, function ($a, $b) {
            return $b['buy'] <=> $a['buy'];
        });
        $screened = [];
        foreach (array_slice($buys, 0, self::SCREEN) as $t) {
            $m = $t['mint'];
            $sym = Token::stripNums($t['symbol']);
            $L->prefix = $sym . ': ';
            $ctx->tag = $t['symbol'];
            try {
                $T = Token::collect($ctx, $m, ['light' => true]);
            } catch (\Throwable $e) {
                $T = ['ok' => false, 'error' => 'The check failed: ' . $e->getMessage()];
            }
            $x = ['mint' => $m, 'symbol' => $t['symbol'], 'name' => $t['name'], 'ok' => false, 'error' => null, 'level' => null, 'e_score' => null, 'e_liq' => null, 'failed' => [], 'warned' => []];
            if (!empty($T['ok'])) {
                $x['ok'] = true;
                $x['level'] = $T['risk']['level'];
                $x['e_score'] = $T['risk']['e']['score'];
                $x['e_liq'] = isset($T['f']['liq']) ? $T['f']['liq'] : null;
                foreach ($T['checks'] as $ck) {
                    if ($ck['status'] === 'fail') {
                        $x['failed'][] = label_lc($ck['label']);
                    } elseif ($ck['status'] === 'warn') {
                        $x['warned'][] = label_lc($ck['label']);
                    }
                }
            } else {
                $x['error'] = isset($T['error']) ? (string) $T['error'] : 'No data.';
            }
            $L->prefix = '';
            $ctx->tag = '';
            $screened[] = $x;
            if (isset($tokTop[$m])) {
                $tokTop[$m]['screen'] = $x;
            }
        }

        // Checks: how often it trades, then one per token checked.
        $checks = [];
        $checks[] = $perDay >= self::BUSY
            ? Risk::check('pace', 'How often it trades', 'warn', 'About ' . $L->t($f['per_day']) . ' trades a day, the pace of a trading bot. By the time you see one of its trades, the price has usually moved, so copying it by hand rarely works.', [$f['per_day'], $f['n']])
            : Risk::check('pace', 'How often it trades', 'pass', 'About ' . $L->t($f['per_day']) . ' trades a day, a pace a person can follow.', [$f['per_day'], $f['n']]);
        foreach ($screened as $k => $x) {
            $tt = isset($tokTop[$x['mint']]) ? $tokTop[$x['mint']] : null;
            $label = Token::stripNums($x['symbol']) . (self::named($x) ? ' (' . Token::stripNums($x['name']) . ')' : '');
            $bought = $tt && $tt['e_buy'] ? 'It bought ' . $L->t($tt['e_buy']) . ' of this token. ' : '';
            if (!$x['ok']) {
                $checks[] = Risk::check('bought_' . $k, $label, 'unknown', $bought . 'No token check: ' . rtrim(Token::stripNums($x['error']), '.') . '.', $tt ? [$tt['e_buy']] : []);
                continue;
            }
            $st = in_array($x['level'], ['Low', 'Moderate'], true) ? 'pass' : ($x['level'] === 'High' ? 'warn' : 'fail');
            $checks[] = Risk::check('bought_' . $k, $label, $st, $bought . self::line($x, $L), array_merge($tt ? [$tt['e_buy']] : [], [$x['e_score'], $x['e_liq']]));
        }

        // Tables.
        $rowsT = [];
        foreach ($tokTop as $m => $t) {
            $sc = $t['screen'];
            $rowsT[] = [
                ['tok' => ['symbol' => $t['symbol'], 'name' => $t['name'], 'image' => $t['image']]],
                $t['e_buy'] ? ['e' => $t['e_buy']] : '',
                $t['e_sell'] ? ['e' => $t['e_sell']] : '',
                ['e' => $t['e_n']],
                $sc && $sc['ok'] ? ['badge' => in_array($sc['level'], ['Low', 'Moderate'], true) ? 'pass' : ($sc['level'] === 'High' ? 'warn' : 'fail'), 't' => $sc['level'] . ' risk', 'e' => $sc['e_score']] : '',
                ['run' => $m, 't' => 'Check'],
            ];
        }
        if ($rowsT) {
            $data['tables'][] = [
                'title' => 'Tokens it trades most',
                'sub' => 'By value bought and sold, not counting SOL, USDC and USDT. Risk is a light token check of the tokens it bought most.',
                'call' => $tc,
                'cols' => ['Token', ['t' => 'Bought', 'num' => true], ['t' => 'Sold', 'num' => true], ['t' => 'Trades', 'num' => true], ['t' => 'Risk', 'hide' => true], ['t' => 'Action']],
                'rows' => $rowsT,
            ];
        }
        $rowsL = [];
        foreach (array_slice($rows, 0, self::LATEST) as $k => $x) {
            $gs = $symOf($x['gave']);
            $rs = $symOf($x['got']);
            $eg = $x['gave_amt'] !== null ? $L->add($tc, 'Latest trade ' . ($k + 1) . ': amount given', $x['gave_amt'], 'amount', 'data[' . $x['i'] . '].attributes.from_token_amount', ['display' => Format::amount($x['gave_amt']) . ' ' . $gs]) : null;
            $er = $x['got_amt'] !== null ? $L->add($tc, 'Latest trade ' . ($k + 1) . ': amount received', $x['got_amt'], 'amount', 'data[' . $x['i'] . '].attributes.to_token_amount', ['display' => Format::amount($x['got_amt']) . ' ' . $rs]) : null;
            $ev = $L->add($tc, 'Latest trade ' . ($k + 1) . ': value', $x['usd'], 'usd', 'data[' . $x['i'] . '].attributes.volume_in_usd');
            $rowsL[] = [
                ['href' => Solana::explorerTx($x['tx'], 'mainnet-beta'), 't' => ago($x['ts']), 'sub' => gmdate('M j, H:i', $x['ts']) . ' UTC'],
                ['t' => $x['kind'] === 'buy' ? 'Buy' : 'Sell', 'sub' => $x['dex_name']],
                $eg ? ['e' => $eg] : 'n/a',
                $er ? ['e' => $er] : 'n/a',
                ['e' => $ev],
            ];
        }
        $data['tables'][] = [
            'title' => 'Latest trades',
            'sub' => 'Newest first. Value is CoinGecko\'s value of the trade when it happened. Tap the time to open the transaction.',
            'call' => $tc,
            'cols' => ['When', 'Trade', ['t' => 'Gave', 'num' => true], ['t' => 'Got', 'num' => true], ['t' => 'Value', 'num' => true]],
            'rows' => $rowsL,
        ];

        $data['tokens'] = array_values($tokTop);
        $data['dexes'] = $dexTop;
        $data['screened'] = $screened;
        $data['bought'] = array_map(function ($t) {
            return $t['mint'];
        }, array_slice($buys, 0, 5));
        $data['sold'] = array_map(function ($t) {
            return $t['mint'];
        }, array_slice(self::sortBy(array_values(array_filter($toks, function ($t) {
            return $t['ns'] > 0;
        })), 'sell'), 0, 5));
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        if (!empty($d['empty'])) {
            return ['summary' => 'CoinGecko shows **no trades** for this wallet on Solana DEXes in the last ⟦30 days⟧. It may hold its tokens without trading, trade on an exchange instead, or be new.', 'sections' => [self::howTo()]];
        }
        $byMint = [];
        foreach ($d['tokens'] as $tk) {
            $byMint[$tk['mint']] = $tk;
        }
        $name = function ($tk) {
            return '**' . Token::stripNums($tk['symbol']) . '**';
        };
        $p = [];
        if (!empty($d['capped'])) {
            $p[] = 'In its latest ' . $t('n') . ' trades, from ' . $t('oldest') . ' to ' . $t('newest') . ', this wallet made **' . $t('n_buy') . ' buys** worth ' . $t('usd_buy') . ' and **' . $t('n_sell') . ' sells** worth ' . $t('usd_sell') . '.';
            $p[] = 'It trades a lot, so these cover only the last ' . $t('span') . '.';
        } else {
            $p[] = 'Over the last ⟦30 days⟧ CoinGecko shows ' . $t('n') . ' trades for this wallet, from ' . $t('oldest') . ' to ' . $t('newest') . ': **' . $t('n_buy') . ' buys** worth ' . $t('usd_buy') . ' and **' . $t('n_sell') . ' sells** worth ' . $t('usd_sell') . '.';
        }
        $p[] = 'The average trade is ' . $t('avg') . ', about ' . $t('per_day') . ' trades a day' . ($L->v($f['per_day']) >= self::BUSY ? ', the pace of a trading bot.' : '.');
        $bought = [];
        foreach (array_slice($d['bought'], 0, 3) as $m) {
            if (isset($byMint[$m]) && $byMint[$m]['e_buy']) {
                $bought[] = $name($byMint[$m]) . ' (' . $L->t($byMint[$m]['e_buy']) . ')';
            }
        }
        if ($bought) {
            $p[] = 'It bought ' . Token::listJoin($bought) . ' the most.';
        }
        if (!empty($d['dexes'])) {
            $x = $d['dexes'][0];
            $p[] = 'Most of its trades go through ' . Token::stripNums($x['name']) . ', ' . $L->t($x['e_share']) . ' of them.';
        }
        $sc = array_values(array_filter($d['screened'], function ($x) {
            return $x['ok'];
        }));
        if ($sc) {
            $bits = [];
            foreach ($sc as $x) {
                $bits[] = '**' . Token::stripNums($x['symbol']) . '** ' . $x['level'];
            }
            $risky = array_filter($sc, function ($x) {
                return in_array($x['level'], ['High', 'Critical'], true);
            });
            $p[] = 'Token check of what it bought most: ' . Token::listJoin($bits) . ' risk.' . ($risky ? ' Some of what it buys fails basic safety checks, so copying it carries extra risk.' : '');
        }

        $sections = [];
        $lines = [];
        foreach ($d['bought'] as $m) {
            if (!isset($byMint[$m]) || !$byMint[$m]['e_buy']) {
                continue;
            }
            $tk = $byMint[$m];
            $lines[] = '- ' . $name($tk) . (self::named($tk) ? ' (' . Token::stripNums($tk['name']) . ')' : '') . ': bought ' . $L->t($tk['e_buy']) . ' in ' . $L->t($tk['e_nb']) . ($tk['nb'] === 1 ? ' trade' : ' trades') . ($tk['e_sell'] ? ', sold ' . $L->t($tk['e_sell']) . ' in ' . $L->t($tk['e_ns']) . ($tk['ns'] === 1 ? ' trade' : ' trades') : ', sold none') . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Tokens it bought most', 'md' => 'Across ' . $t('tokens') . ' different tokens, not counting SOL, USDC and USDT.' . "\n\n" . implode("\n", $lines)];
        }
        $lines = [];
        foreach ($d['sold'] as $m) {
            if (!isset($byMint[$m]) || !$byMint[$m]['e_sell']) {
                continue;
            }
            $tk = $byMint[$m];
            $lines[] = '- ' . $name($tk) . ': sold ' . $L->t($tk['e_sell']) . ' in ' . $L->t($tk['e_ns']) . ($tk['ns'] === 1 ? ' trade' : ' trades') . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Tokens it sold most', 'md' => implode("\n", $lines)];
        }
        if (!empty($d['dexes'])) {
            $lines = [];
            foreach ($d['dexes'] as $x) {
                $lines[] = '- ' . Token::stripNums($x['name']) . ': ' . $L->t($x['e_n']) . ($x['n'] === 1 ? ' trade' : ' trades') . ' (' . $L->t($x['e_share']) . '), worth ' . $L->t($x['e_usd']) . '.';
            }
            $sections[] = ['title' => 'Where it trades', 'md' => 'A DEX is a trading app on Solana where people swap tokens from their own wallets.' . "\n\n" . implode("\n", $lines)];
        }
        if ($d['screened']) {
            $lines = [];
            foreach ($d['screened'] as $x) {
                $lines[] = '- **' . Token::stripNums($x['symbol']) . '**' . (self::named($x) ? ' (' . Token::stripNums($x['name']) . ')' : '') . ': ' . ($x['ok'] ? self::line($x, $L) : 'no token check. ' . rtrim(Token::stripNums($x['error']), '.') . '.');
            }
            $sections[] = ['title' => 'Its biggest buys, checked', 'md' => 'A light token check: printing and freezing powers, the honeypot test, the money in trading pools, trading and big holders.' . "\n\n" . implode("\n", $lines)];
        }
        $sections[] = self::howTo();
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    private static function howTo(): array
    {
        return ['title' => 'How to read wallet trades', 'md' => implode("\n", [
            '- A trade\'s value is CoinGecko\'s value of it at the moment it happened. Trades CoinGecko flags as anomalous are left out.',
            '- CoinGecko labels each trade a buy or a sell of the pool\'s main token. A token counts as bought when the wallet received it and as sold when it gave it away.',
            '- CoinGecko returns up to ⟦300⟧ trades from the last ⟦30 days⟧, newest first. For a busy wallet that covers a shorter time.',
            '- Copying a wallet is risky: you see its trades only after it makes them, it may sell into your buy, and a good run in the past says little about the next trade.',
            '- Run a full token check before you buy anything you see here.',
        ])];
    }

    // One checked token in prose: risk, score, money in its pools and what failed.
    private static function line(array $x, Ledger $L): string
    {
        $s = '**' . $x['level'] . ' risk**, with a risk score of ' . $L->t($x['e_score']);
        $s .= $L->has($x['e_liq']) ? ' and ' . $L->t($x['e_liq']) . ' in its trading pools.' : '.';
        if ($x['failed']) {
            $s .= ' Failed checks: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['failed'])) . '.';
        }
        if ($x['warned']) {
            $s .= ' Needs caution: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['warned'])) . '.';
        }
        return $s;
    }

    // True when the token's name adds something to its symbol.
    private static function named(array $t): bool
    {
        return $t['name'] !== '' && strcasecmp(trim($t['name']), trim($t['symbol'])) !== 0;
    }

    private static function sortBy(array $list, string $key): array
    {
        usort($list, function ($a, $b) use ($key) {
            return $b[$key] <=> $a[$key];
        });
        return $list;
    }
}
