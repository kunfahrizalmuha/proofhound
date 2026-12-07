<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Resolver;
use Proofhound\Risk;
use Proofhound\Solana;

// Supply check: how many of a coin's tokens are already in circulation, how many more could
// reach the market, whether the creator can still print new ones, and whether the supply
// CoinGecko reports matches the supply the token's mint account holds on Solana.
// CoinGecko's supply breakdown and coin page give the circulating, total and maximum supply
// and the market values; the mint account read on Solana gives the supply and the mint authority.
// A Solana token without a CoinGecko coin page still gets the onchain half and GeckoTerminal's figures.
class Supply
{
    // Percent of the total supply in circulation below which the check needs caution.
    const CIRC_LOW = 50.0;
    // Fully diluted value at or above this multiple of the market cap needs caution.
    const FDV_HIGH = 2.0;
    // Largest gap, in percent, between CoinGecko's total supply and the supply on Solana that still counts as a match.
    const MATCH_TOL = 1.0;
    // Below this multiple the fully diluted value reads as about the same as the market cap.
    const FDV_CLOSE = 1.05;
    const ROWS = 15;

    public static function meta(): array
    {
        return [
            'kind' => 'supply',
            'label' => 'Supply check',
            'cmd' => 'supply',
            'emoji' => "\u{1FA99}",
            'mcp' => 'supply_check',
            'needs' => 'coin',
            'optional' => false,
            'match' => '/\b(?:supply check|token supply|circulating supply|how many (?:tokens? )?(?:are|is) (?:left|unlocked|locked|in circulation)|dilution|token unlocks?)\b/',
            'plan' => 'Plan: read the coin\'s supply breakdown and market values on CoinGecko, read its mint account on Solana, and compare the two.',
            'blurb' => 'How many of a coin\'s tokens are already out, how many more could reach the market, whether its creator can still print new ones, and whether CoinGecko\'s count matches Solana.',
            'every' => null,
            'example' => 'JUP',
        ];
    }

    public static function title(array $T): string
    {
        $sym = isset($T['subject']['symbol']) ? (string) $T['subject']['symbol'] : '';
        return 'Supply check, ' . ($sym !== '' ? $sym . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();
        $arg = trim(preg_replace('/^\$/', '', trim((string) (isset($opt['arg']) ? $opt['arg'] : ''))));
        if ($arg === '' && !empty($opt['mint'])) {
            $arg = (string) $opt['mint'];
        }
        if ($arg === '') {
            return ['ok' => false, 'error' => 'Name a coin to check, by ticker, CoinGecko id or Solana token address, for example JUP.'];
        }

        // The coin: CoinGecko id and Solana mint, either of which may be missing.
        $s = $ctx->begin('fetch', 'Finding the coin on CoinGecko and on Solana');
        $c = self::resolve($ctx, $arg);
        if (isset($c['error'])) {
            $ctx->end($s, 'error', 'No match');
            return ['ok' => false, 'error' => $c['error']];
        }
        $ctx->end($s, 'ok', ($c['id'] ? 'CoinGecko id ' . $c['id'] : 'Not listed on CoinGecko') . ($c['mint'] ? ', mint ' . short_addr($c['mint']) : ', no Solana mint'));
        $id = $c['id'];
        $mint = $c['mint'];

        // CoinGecko: the supply breakdown, the coin page and, on Solana, GeckoTerminal's token data.
        $s = $ctx->begin('fetch', 'Reading the supply breakdown and market values from CoinGecko');
        $specs = [];
        if ($id) {
            $specs['bd'] = ['path' => '/coins/' . rawurlencode($id) . '/supply_breakdown', 'ttl' => 600, 'label' => 'Supply breakdown', 'docs' => 'coins-id-supply-breakdown'];
            $specs['coin'] = ['label' => 'Coin page (market data)'] + CoinGecko::sCoin($id);
        }
        if ($mint) {
            $specs['token'] = ['label' => 'Solana token data'] + CoinGecko::sToken($mint);
        }
        $r = $ctx->cg->batch($specs);
        $answered = 0;
        foreach ($r as $x) {
            $answered += $x['ok'] ? 1 : 0;
        }
        $ctx->end($s, $answered ? 'ok' : 'error', $answered . ' of ' . count($r) . ' CoinGecko endpoints answered');

        $bd = isset($r['bd']) && $r['bd']['ok'] ? $r['bd'] : null;
        $coin = isset($r['coin']) && $r['coin']['ok'] ? $r['coin'] : null;
        $tok = isset($r['token']) && $r['token']['ok'] ? $r['token'] : null;
        if (!$bd && !$coin && !$tok && !$mint) {
            return ['ok' => false, 'error' => 'CoinGecko returned no supply data for ' . $arg . '.'];
        }

        // Names and picture.
        $ta = $tok ? (array) dig($tok['json'], 'data.attributes', []) : [];
        $cj = $coin ? $coin['json'] : [];
        $symbol = strtoupper(trim((string) ($c['symbol'] !== '' ? $c['symbol'] : (isset($cj['symbol']) ? $cj['symbol'] : (isset($ta['symbol']) ? $ta['symbol'] : '')))));
        $symbol = $symbol !== '' ? mb_substr($symbol, 0, 20) : ($mint ? short_addr($mint) : strtoupper($arg));
        $name = $c['name'] !== '' ? $c['name'] : (!empty($cj['name']) ? (string) $cj['name'] : (!empty($ta['name']) ? (string) $ta['name'] : $symbol));
        $image = $c['image'] ?: (dig($cj, 'image.large') ?: (isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null));

        // Supply from CoinGecko: the breakdown first, the coin page's market data where the breakdown is empty.
        $md = $coin ? (array) dig($cj, 'market_data', []) : [];
        $pick = function ($bdKey, $mdKey, $label) use ($L, $bd, $coin, $md) {
            $v = $bd ? num(dig($bd['json'], 'supply_data.' . $bdKey)) : null;
            if ($v !== null && $v > 0) {
                return $L->add($bd['call'], $label, $v, 'amount', 'supply_data.' . $bdKey);
            }
            $v = $coin && $mdKey ? num(isset($md[$mdKey]) ? $md[$mdKey] : null) : null;
            if ($v !== null && $v > 0) {
                return $L->add($coin['call'], $label, $v, 'amount', 'market_data.' . $mdKey);
            }
            return null;
        };
        $f['circ'] = $pick('circulating_supply', 'circulating_supply', 'Circulating supply (CoinGecko)');
        $f['total'] = $pick('total_supply', 'total_supply', 'Total supply (CoinGecko)');
        $f['outstanding'] = $pick('outstanding_supply', null, 'Outstanding supply (CoinGecko)');
        $f['noncirc'] = $pick('non_circulating_supply', null, 'Supply outside circulation (CoinGecko)');
        if ($coin) {
            $f['max'] = $L->add($coin['call'], 'Maximum supply (CoinGecko)', num(isset($md['max_supply']) ? $md['max_supply'] : null), 'amount', 'market_data.max_supply');
            $f['mcap'] = $L->add($coin['call'], 'Market cap', num(dig($md, 'market_cap.usd')), 'usd_c', 'market_data.market_cap.usd');
            $f['fdv'] = $L->add($coin['call'], 'Fully diluted value', num(dig($md, 'fully_diluted_valuation.usd')), 'usd_c', 'market_data.fully_diluted_valuation.usd');
            $f['price'] = $L->add($coin['call'], 'Price', num(dig($md, 'current_price.usd')), 'usd', 'market_data.current_price.usd');
        }
        // A coin on several chains: CoinGecko's total supply covers all of them.
        $multi = false;
        $f['chains'] = null;
        if ($coin) {
            $plat = 0;
            foreach ((array) dig($cj, 'detail_platforms', []) as $pk => $pv) {
                if ($pk !== '' && is_array($pv) && trim((string) (isset($pv['contract_address']) ? $pv['contract_address'] : '')) !== '') {
                    $plat++;
                }
            }
            if ($plat > 1) {
                $multi = true;
                $f['chains'] = $L->add($coin['call'], 'Chains the coin lives on', $plat, 'count', 'detail_platforms');
            }
        }
        if ($bd && is_string(dig($bd['json'], 'supply_data.last_updated'))) {
            $tsu = strtotime((string) dig($bd['json'], 'supply_data.last_updated'));
            $f['updated'] = $tsu ? $L->add($bd['call'], 'Supply breakdown last updated', $tsu, 'time', 'supply_data.last_updated') : null;
        }
        // GeckoTerminal's figures stand in when CoinGecko has no coin page.
        $gt = false;
        if (!$coin && $tok) {
            $gt = true;
            $f['total'] = $L->add($tok['call'], 'Total supply (GeckoTerminal)', num(isset($ta['normalized_total_supply']) ? $ta['normalized_total_supply'] : null), 'amount', 'data.attributes.normalized_total_supply');
            $f['mcap'] = $L->add($tok['call'], 'Market cap (GeckoTerminal)', num(isset($ta['market_cap_usd']) ? $ta['market_cap_usd'] : null), 'usd_c', 'data.attributes.market_cap_usd');
            $f['fdv'] = $L->add($tok['call'], 'Fully diluted value (GeckoTerminal)', num(isset($ta['fdv_usd']) ? $ta['fdv_usd'] : null), 'usd_c', 'data.attributes.fdv_usd');
            $f['price'] = $L->add($tok['call'], 'Price', num(isset($ta['price_usd']) ? $ta['price_usd'] : null), 'usd', 'data.attributes.price_usd');
        }

        // Shares and multiples.
        if ($L->has($f['circ']) && $L->has($f['total']) && $L->v($f['total']) > 0) {
            $f['circ_pct'] = $L->derive('Share of the total supply in circulation', round($L->v($f['circ']) / $L->v($f['total']) * 100, 2), 'pct_abs', 'Circulating supply divided by total supply', [$f['circ'], $f['total']]);
        }
        if ($L->has($f['circ']) && !empty($f['max']) && $L->v($f['max']) > 0) {
            $f['circ_max_pct'] = $L->derive('Share of the maximum supply in circulation', round($L->v($f['circ']) / $L->v($f['max']) * 100, 2), 'pct_abs', 'Circulating supply divided by maximum supply', [$f['circ'], $f['max']]);
        }
        if ($L->has($f['circ']) && $L->has($f['total']) && $L->v($f['total']) > $L->v($f['circ'])) {
            $f['locked'] = $L->derive('Tokens not yet in circulation', $L->v($f['total']) - $L->v($f['circ']), 'amount', 'Total supply minus circulating supply', [$f['total'], $f['circ']]);
        }
        if ($L->has($f['mcap']) && $L->has($f['fdv']) && $L->v($f['mcap']) > 0) {
            $f['fdv_x'] = $L->derive('Fully diluted value against market cap', round($L->v($f['fdv']) / $L->v($f['mcap']), 3), 'ratio', 'Fully diluted value divided by market cap', [$f['fdv'], $f['mcap']]);
            if ($L->v($f['fdv']) > $L->v($f['mcap'])) {
                $f['fdv_gap'] = $L->derive('Value of the tokens not yet in circulation, at today\'s price', $L->v($f['fdv']) - $L->v($f['mcap']), 'usd_c', 'Fully diluted value minus market cap', [$f['fdv'], $f['mcap']]);
            }
        }

        // Solana: the mint account (supply and authorities).
        $chain = null;
        if ($mint) {
            $s = $ctx->begin('fetch', 'Reading the token\'s mint account on Solana');
            $rr = $ctx->sol->batch([
                'acct' => ['method' => 'getAccountInfo', 'params' => [$mint, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'label' => 'Mint account (jsonParsed)', 'ttl' => 120],
                'supply' => ['method' => 'getTokenSupply', 'params' => [$mint, ['commitment' => 'confirmed']], 'label' => 'Token supply on Solana', 'ttl' => 120],
            ]);
            $a = $rr['acct']['ok'] ? Solana::analyzeMint(dig($rr['acct']['result'], 'value')) : null;
            if ($a && !empty($a['is_mint'])) {
                $chain = $a + ['call' => $rr['acct']['call']];
                $f['mint_auth'] = $L->add($rr['acct']['call'], 'Mint authority set (can print new tokens)', $a['mint_authority'] !== null, 'bool', 'value.data.parsed.info.mintAuthority');
                $f['freeze_auth'] = $L->add($rr['acct']['call'], 'Freeze authority set (can freeze holders)', $a['freeze_authority'] !== null, 'bool', 'value.data.parsed.info.freezeAuthority');
                if ($a['mint_authority'] !== null) {
                    $f['mint_addr'] = $L->add($rr['acct']['call'], 'Mint authority address', $a['mint_authority'], 'address', 'value.data.parsed.info.mintAuthority');
                }
                $ui = $rr['supply']['ok'] ? num(dig($rr['supply']['result'], 'value.uiAmountString')) : null;
                if ($ui !== null) {
                    $f['chain'] = $L->add($rr['supply']['call'], 'Supply on Solana (mint account)', $ui, 'amount', 'value.uiAmountString');
                } elseif ($a['supply'] !== null) {
                    $f['chain'] = $L->add($rr['acct']['call'], 'Supply on Solana (mint account)', $a['supply'], 'amount', 'value.data.parsed.info.supply');
                }
                $ctx->end($s, 'ok', $a['program'] . ', printing ' . ($a['mint_authority'] !== null ? 'still possible' : 'switched off'));
            } else {
                $ctx->end($s, 'error', $rr['acct']['ok'] ? 'The address is not a token mint' : 'No answer: ' . $rr['acct']['error']);
                if (!$bd && !$coin) {
                    return ['ok' => false, 'error' => 'The address ' . short_addr($mint) . ' is not a Solana token mint, and CoinGecko has no coin for it.'];
                }
            }
        }
        if ($L->has(isset($f['chain']) ? $f['chain'] : null) && $L->has($f['total']) && $L->v($f['chain']) > 0) {
            $f['gap'] = $L->derive('Gap between CoinGecko\'s total supply and the supply on Solana', round(abs($L->v($f['total']) - $L->v($f['chain'])) / $L->v($f['chain']) * 100, 3), 'pct_abs', 'Absolute difference of the two supplies divided by the supply on Solana', [$f['total'], $f['chain']]);
        }

        // Wallets CoinGecko counts outside circulation.
        $wallets = [];
        $rows = [];
        if ($bd) {
            foreach ((array) dig($bd['json'], 'non_circulating_wallets', []) as $i => $w) {
                if (!is_array($w) || empty($w['address'])) {
                    continue;
                }
                $L->prefix = 'Wallet ' . ($i + 1) . ': ';
                $x = [
                    'address' => (string) $w['address'],
                    'label' => trim((string) (isset($w['label']) ? $w['label'] : '')),
                    'anomaly' => !empty($w['anomaly']),
                    'e_bal' => $L->add($bd['call'], 'balance outside circulation', num(isset($w['balance']) ? $w['balance'] : null), 'amount', 'non_circulating_wallets[' . $i . '].balance'),
                    'e_pct' => $L->add($bd['call'], 'share of the total supply', num(isset($w['percentage_of_total_supply']) ? $w['percentage_of_total_supply'] : null), 'pct_abs', 'non_circulating_wallets[' . $i . '].percentage_of_total_supply'),
                ];
                $L->prefix = '';
                $wallets[] = $x;
            }
            usort($wallets, function ($a, $b) use ($L) {
                return (float) $L->v($b['e_pct']) <=> (float) $L->v($a['e_pct']);
            });
            foreach (array_slice($wallets, 0, self::ROWS) as $w) {
                $onSol = is_sol_address($w['address']);
                $rows[] = [
                    ['t' => $w['label'] !== '' ? $w['label'] : 'No label', 'sub' => $w['anomaly'] ? 'Balance update looked wrong; CoinGecko kept the last good one' : ''],
                    $onSol ? ['addr' => $w['address']] : ['t' => short_addr($w['address'], 6, 4)],
                    $w['e_bal'] ? ['e' => $w['e_bal']] : 'n/a',
                    $w['e_pct'] ? ['e' => $w['e_pct']] : 'n/a',
                ];
            }
        }

        // Checks.
        $checks = [];
        if ($chain) {
            if ($chain['mint_authority'] !== null) {
                $listed = (bool) $id;
                $checks[] = Risk::check('supply_print', 'Printing new tokens', $listed ? 'warn' : 'fail', 'Someone still holds the mint authority (' . short_addr($chain['mint_authority']) . '), so new tokens can be printed at any time and the supply above can grow.' . ($listed ? ' Coins run by a team or a program, such as stablecoins and staking tokens, often keep it on purpose.' : ' The coin has no CoinGecko page that explains who holds it.'), [$f['mint_auth'], isset($f['mint_addr']) ? $f['mint_addr'] : null]);
            } else {
                $checks[] = Risk::check('supply_print', 'Printing new tokens', 'pass', 'Nobody holds the mint authority any more, so no new tokens can ever be printed.', [$f['mint_auth']]);
            }
        } else {
            $checks[] = Risk::check('supply_print', 'Printing new tokens', 'unknown', $mint ? 'The mint account on Solana could not be read.' : 'This coin has no Solana token, so its mint account was not read.', []);
        }
        if (isset($f['circ_pct'])) {
            $low = $L->v($f['circ_pct']) < self::CIRC_LOW;
            $checks[] = Risk::check('supply_circulating', 'Tokens already in circulation', $low ? 'warn' : 'pass', $L->t($f['circ_pct']) . ' of the total supply is in circulation.' . ($low ? ' More than half is still held back, so large amounts can reach the market later. The line is ⟦' . self::CIRC_LOW . '%⟧.' : ' The line for caution is below ⟦' . self::CIRC_LOW . '%⟧.'), [$f['circ_pct'], $f['circ'], $f['total']]);
        } else {
            $checks[] = Risk::check('supply_circulating', 'Tokens already in circulation', 'unknown', ($id ? 'CoinGecko gives no circulating supply for this coin.' : 'CoinGecko does not list this token, so nobody reports which of its tokens are in circulation.'), []);
        }
        if (isset($f['fdv_x'])) {
            $high = $L->v($f['fdv_x']) >= self::FDV_HIGH;
            $close = $L->v($f['fdv_x']) < self::FDV_CLOSE;
            $detail = $close
                ? 'The fully diluted value of ' . $L->t($f['fdv']) . ' is close to the market cap of ' . $L->t($f['mcap']) . ', so almost every token is already out.'
                : 'The fully diluted value is ' . $L->t($f['fdv_x']) . ' the market cap' . (isset($f['fdv_gap']) ? ', so the tokens not yet out are worth ' . $L->t($f['fdv_gap']) . ' at today\'s price' : '') . '.' . ($high ? ' The line is ⟦' . self::FDV_HIGH . 'x⟧.' : '');
            $checks[] = Risk::check('supply_fdv', 'Value still to come to market', $high ? 'warn' : 'pass', $detail, [$f['fdv_x'], $f['fdv'], $f['mcap'], isset($f['fdv_gap']) ? $f['fdv_gap'] : null]);
        }
        $src = $gt ? 'GeckoTerminal' : 'CoinGecko';
        if (isset($f['gap']) && $multi && $L->v($f['gap']) > self::MATCH_TOL) {
            // CoinGecko's total covers every chain; the mint account on Solana holds only the Solana part.
            $checks[] = Risk::check('supply_match', $src . ' supply matches Solana', 'unknown', 'The coin lives on ' . $L->t($f['chains']) . ' chains and CoinGecko\'s total supply of ' . $L->t($f['total']) . ' covers all of them, while the mint account on Solana holds ' . $L->t($f['chain']) . '. The two counts cannot be compared.', [$f['chains'], $f['total'], $f['chain']]);
        } elseif (isset($f['gap'])) {
            $bad = $L->v($f['gap']) > self::MATCH_TOL;
            $checks[] = Risk::check('supply_match', $src . ' supply matches Solana', $bad ? 'warn' : 'pass', $src . ' reports a total supply of ' . $L->t($f['total']) . ' and the mint account on Solana holds ' . $L->t($f['chain']) . ', a gap of ' . $L->t($f['gap']) . '.' . ($bad ? ' That is more than ⟦' . self::MATCH_TOL . '%⟧, so one of the two counts excludes something, such as burned tokens.' : ' That is within ⟦' . self::MATCH_TOL . '%⟧.'), [$f['gap'], $f['total'], $f['chain']]);
        } elseif ($mint && $chain) {
            $checks[] = Risk::check('supply_match', 'CoinGecko supply matches Solana', 'unknown', 'There is no total supply from CoinGecko to compare with the supply on Solana.', [isset($f['chain']) ? $f['chain'] : null]);
        }

        // Table of the supply figures.
        $figs = [
            ['Circulating supply', 'circ', 'Tokens CoinGecko counts as available to trade'],
            ['Total supply', 'total', $gt ? 'From GeckoTerminal' : 'Tokens that exist now, minus burned ones'],
            ['Maximum supply', 'max', 'The most that can ever exist'],
            ['Outstanding supply', 'outstanding', 'CoinGecko\'s outstanding count'],
            ['Outside circulation', 'noncirc', 'Held back in wallets CoinGecko tracks'],
            ['Supply on Solana', 'chain', 'Read from the mint account'],
            ['Market cap', 'mcap', 'Price times circulating supply'],
            ['Fully diluted value', 'fdv', 'Price times maximum or total supply'],
        ];
        $frow = [];
        foreach ($figs as $g) {
            if (!empty($f[$g[1]]) && $L->has($f[$g[1]])) {
                $frow[] = [['t' => $g[0], 'sub' => $g[2]], ['e' => $f[$g[1]]]];
            }
        }
        $tables = [];
        if ($frow) {
            $tables[] = ['title' => 'Supply figures', 'sub' => 'CoinGecko\'s figures next to the supply read on Solana.', 'call' => $bd ? $bd['call'] : ($coin ? $coin['call'] : ($tok ? $tok['call'] : null)), 'cols' => ['Figure', ['t' => 'Value', 'num' => true]], 'rows' => $frow];
        }
        if ($rows) {
            $tables[] = ['title' => 'Wallets holding supply outside circulation', 'sub' => 'Wallets CoinGecko leaves out of the circulating supply, largest first.', 'call' => $bd['call'], 'cols' => ['Wallet', 'Address', ['t' => 'Balance', 'num' => true], ['t' => 'Share of supply', 'num' => true]], 'rows' => $rows];
        }

        $data = [
            'at' => $now,
            'id' => $id,
            'mint' => $mint,
            'listed' => (bool) $id,
            'gt' => $gt,
            'has_breakdown' => (bool) $bd,
            'program' => $chain ? $chain['program'] : null,
            'printing' => $chain ? $chain['mint_authority'] !== null : null,
            'freeze' => $chain ? $chain['freeze_authority'] !== null : null,
            'wallets' => count($wallets),
            'tables' => $tables,
            'charts' => [],
        ];
        return ['ok' => true, 'subject' => ['name' => $name, 'symbol' => $symbol, 'image' => $image, 'mint' => $mint], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $sym = Token::stripNums((string) $T['subject']['symbol']);
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $p = [];
        if ($L->has($g('circ_pct'))) {
            $p[] = '**' . $L->t($g('circ_pct')) . ' of the ' . $sym . ' supply is already in circulation**: ' . $L->t($g('circ')) . ' out of a total of ' . $L->t($g('total')) . '.';
        } elseif ($L->has($g('total'))) {
            $p[] = $sym . ' has a total supply of ' . $L->t($g('total')) . ($d['gt'] ? ' according to GeckoTerminal' : '') . '.';
        }
        if ($L->has($g('fdv_x'))) {
            if ($L->v($g('fdv_x')) < self::FDV_CLOSE) {
                $p[] = 'Its fully diluted value of ' . $L->t($g('fdv')) . ' is close to its market cap of ' . $L->t($g('mcap')) . ', so almost every token is already out.';
            } else {
                $p[] = 'Its fully diluted value is ' . $L->t($g('fdv_x')) . ' its market cap, so the tokens that are not out yet are worth ' . $L->t($g('fdv_gap')) . ' at today\'s price.';
            }
        }
        if ($d['printing'] === true) {
            $p[] = 'Someone can still print new ' . $sym . ' tokens.';
        } elseif ($d['printing'] === false) {
            $p[] = 'Nobody can print new ' . $sym . ' tokens any more.';
        }
        if ($L->has($g('gap')) && $L->has($g('chains')) && $L->v($g('gap')) > self::MATCH_TOL) {
            $p[] = 'The coin lives on ' . $L->t($g('chains')) . ' chains, so CoinGecko\'s total supply covers more than the ' . $L->t($g('chain')) . ' tokens on Solana.';
        } elseif ($L->has($g('gap'))) {
            $p[] = ($d['gt'] ? 'GeckoTerminal' : 'CoinGecko') . '\'s total supply ' . ($L->v($g('gap')) <= self::MATCH_TOL ? 'matches' : 'does not match') . ' the supply on Solana: the gap is ' . $L->t($g('gap')) . ', against a tolerance of ⟦' . self::MATCH_TOL . '%⟧.';
        }
        if (!$d['listed']) {
            $p[] = 'CoinGecko has no coin page for this token, so there is no supply breakdown; the figures come from GeckoTerminal and Solana.';
        }

        $sections = [];
        $lines = [];
        if ($L->has($g('circ'))) {
            $lines[] = '- Circulating supply: ' . $L->t($g('circ')) . ', the tokens CoinGecko counts as free to trade.';
        }
        if ($L->has($g('total'))) {
            $lines[] = '- Total supply: ' . $L->t($g('total')) . ', the tokens that exist now.';
        }
        if ($L->has($g('max'))) {
            $lines[] = '- Maximum supply: ' . $L->t($g('max')) . ($L->has($g('circ_max_pct')) ? ', of which ' . $L->t($g('circ_max_pct')) . ' is in circulation.' : '.');
        }
        if ($L->has($g('locked'))) {
            $lines[] = '- Not yet in circulation: ' . $L->t($g('locked')) . ' tokens that exist but CoinGecko does not count as circulating.';
        }
        if ($L->has($g('mcap'))) {
            $lines[] = '- Market cap: ' . $L->t($g('mcap')) . ($L->has($g('fdv')) ? '; fully diluted value: ' . $L->t($g('fdv')) . '.' : '.');
        }
        if ($L->has($g('updated'))) {
            $lines[] = '- CoinGecko last updated the breakdown at ' . $L->t($g('updated')) . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Where the supply stands', 'md' => implode("\n", $lines)];
        }
        $lines = [];
        if ($d['program']) {
            $lines[] = '- Token program: ' . $d['program'] . '.';
        }
        if ($d['printing'] !== null) {
            $lines[] = '- Printing new tokens (mint authority): ' . ($d['printing'] ? 'still possible. Whoever holds it can add tokens at any time.' : 'switched off for good.');
        }
        if ($d['freeze'] !== null) {
            $lines[] = '- Freezing holders\' tokens (freeze authority): ' . ($d['freeze'] ? 'still possible.' : 'switched off.');
        }
        if ($L->has($g('chain'))) {
            $lines[] = '- Supply held by the mint account: ' . $L->t($g('chain')) . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'What Solana says', 'md' => implode("\n", $lines)];
        }
        if ($d['wallets']) {
            $sections[] = ['title' => 'Supply held outside circulation', 'md' => 'CoinGecko leaves ' . ($d['wallets'] === 1 ? 'one wallet' : 'the wallets listed below') . ' out of the circulating supply. Tokens moving out of these wallets would add to the supply on the market.'];
        } elseif ($d['has_breakdown']) {
            $sections[] = ['title' => 'Supply held outside circulation', 'md' => 'CoinGecko lists no wallets that it leaves out of the circulating supply for this coin.'];
        }
        $sections[] = ['title' => 'How to read the supply check', 'md' => implode("\n", [
            '- Circulating supply is what can trade today. Tokens outside circulation can be released later, through vesting or unlocks, and more tokens on the market can push the price down.',
            '- Fully diluted value is the price times every token that will ever exist. When it is far above the market cap, much of the supply is still to come.',
            '- The mint authority is the right to print new tokens. When nobody holds it, the supply on Solana can only shrink, through burns.',
            '- A gap between CoinGecko and Solana usually has a plain reason, such as tokens burned or bridged to another chain, but it means one of the two counts should be read with care.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    // ---------- Helpers ----------

    // The coin's CoinGecko id and Solana mint, from a ticker, a CoinGecko id or a mint address.
    private static function resolve(Ctx $ctx, string $arg): array
    {
        $out = ['id' => null, 'mint' => null, 'name' => '', 'symbol' => '', 'image' => null];
        if (is_sol_address($arg)) {
            $out['mint'] = $arg;
            $out['id'] = CoinIndex::coin($arg, $ctx) ?: null;
            return $out;
        }
        $r = $ctx->cg->get(CoinGecko::sSearch($arg));
        $coins = $r['ok'] ? array_values(array_filter((array) dig($r['json'], 'coins', []), function ($c) {
            return isset($c['id'], $c['symbol']);
        })) : [];
        $q = strtolower($arg);
        $pick = null;
        foreach ($coins as $c) {
            if (strtolower((string) $c['id']) === $q) {
                $pick = $c;
                break;
            }
        }
        if (!$pick && strpos($q, '-') !== false && preg_match('/^[a-z0-9][a-z0-9.-]*$/', $q)) {
            $p = $ctx->cg->get(CoinGecko::sSimplePrice([$q]));
            if ($p['ok'] && isset($p['json'][$q])) {
                return ['id' => $q, 'mint' => CoinIndex::mint($q, $ctx)] + $out;
            }
        }
        $rank = function ($c) {
            return $c && !empty($c['market_cap_rank']) ? (int) $c['market_cap_rank'] : PHP_INT_MAX;
        };
        $best = function (array $list) use ($rank) {
            usort($list, function ($a, $b) use ($rank) {
                return $rank($a) <=> $rank($b);
            });
            return $list ? $list[0] : null;
        };
        if (!$pick) {
            $sym = array_values(array_filter($coins, function ($c) use ($q) {
                return strtolower((string) $c['symbol']) === $q;
            }));
            $solSym = array_values(array_filter($sym, function ($c) use ($ctx) {
                return CoinIndex::mint((string) $c['id'], $ctx) !== null;
            }));
            // The Solana coin wins unless a same-ticker coin is far larger.
            $sp = $best($solSym);
            $any = $best($sym);
            if ($sp && $any && $rank($sp) !== $rank($any) && ($rank($sp) === PHP_INT_MAX || $rank($sp) > 10 * $rank($any))) {
                $sp = null;
            }
            $pick = $sp ?: ($any ?: $best($coins));
        }
        if ($pick) {
            return [
                'id' => (string) $pick['id'],
                'mint' => CoinIndex::mint((string) $pick['id'], $ctx),
                'name' => (string) (isset($pick['name']) ? $pick['name'] : ''),
                'symbol' => strtoupper((string) $pick['symbol']),
                'image' => isset($pick['large']) ? $pick['large'] : (isset($pick['thumb']) ? $pick['thumb'] : null),
            ];
        }
        // Not on CoinGecko: a Solana token found by its ticker in the trading pools.
        $t = Resolver::resolveTerm($arg, $ctx);
        if ($t['type'] === 'choose' && !empty($t['options'])) {
            return ['mint' => $t['options'][0]['mint'], 'symbol' => (string) $t['options'][0]['symbol']] + $out;
        }
        if ($t['type'] === 'token') {
            return ['mint' => $t['mint'], 'symbol' => isset($t['symbol']) ? (string) $t['symbol'] : ''] + $out;
        }
        return ['error' => 'No coin or Solana token matches "' . $arg . '". Try its ticker, its CoinGecko id or its Solana mint.'];
    }
}
