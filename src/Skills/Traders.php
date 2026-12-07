<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;

// Top traders: who made money trading a Solana token, and are they still in?
// Reads CoinGecko's top traders of the token twice: ranked by profit taken, and ranked by
// money spent buying. For the most profitable ones it measures how much they made, whether
// they already sold most of what they bought, and what they paid against today's price.
// For the biggest buyers it counts how many are in profit. CoinGecko's top trader data is
// in Beta and covers only some tokens; a token it does not cover gets a plain answer.
class Traders
{
    const LIST = 50;        // traders read, ranked by profit taken (the endpoint maximum)
    const BUYERS = 20;      // traders read, ranked by money spent buying
    const WIN = 10;         // the most profitable traders studied closely
    const SOLD_MOST = 80;   // percent of what a trader bought that counts as selling most of it
    const EXTRA = 105;      // sold more than this percent of what they bought: the rest came another way
    const LATE = 200;       // price now this far above the winners' cost (percent) is flagged
    const ROWS = 15;

    public static function meta(): array
    {
        return [
            'kind' => 'traders',
            'label' => 'Top traders',
            'cmd' => 'traders',
            'emoji' => "\u{1F3C6}",
            'mcp' => 'top_traders',
            'needs' => 'token',
            'optional' => false,
            'match' => '/\b(?:top traders?|best traders?|who (?:made|makes|is making) (?:the most )?(?:money|profit)|most profitable (?:traders?|wallets?)|biggest winners?|who(?:\'s| is) winning)\b/',
            'plan' => 'Plan: read the token\'s top traders on CoinGecko, ranked by profit and by money spent, and measure how much the winners made, whether they already sold, and what they paid against today\'s price.',
            'blurb' => 'Who made the most money trading a token, whether those winners already sold or still hold, and how the biggest buyers are doing.',
            'every' => null,
            'example' => 'JUP',
        ];
    }

    public static function title(array $T): string
    {
        $sym = isset($T['subject']['symbol']) ? (string) $T['subject']['symbol'] : '';
        return 'Top traders, ' . ($sym !== '' ? $sym . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        $res = Liquidity::resolveToken($ctx, $opt, 'look at', 'looks at');
        if (isset($res['error'])) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $mint = $res['mint'];
        $path = '/onchain/networks/solana/tokens/' . $mint . '/top_traders';

        $s = $ctx->begin('fetch', 'Reading the top traders of the token from CoinGecko');
        $r = $ctx->cg->batch([
            'top' => ['path' => $path, 'params' => ['traders' => self::LIST, 'include_address_label' => 'true'], 'ttl' => 600, 'label' => 'Top traders, ranked by profit taken', 'docs' => 'top-token-traders-token-address'],
            'buyers' => ['path' => $path, 'params' => ['traders' => self::BUYERS, 'sort' => 'total_buy_usd_desc'], 'ttl' => 600, 'label' => 'Top traders, ranked by money spent buying', 'docs' => 'top-token-traders-token-address'],
            'token' => CoinGecko::sToken($mint),
        ]);
        if (!$r['top']['ok']) {
            $ctx->end($s, 'error', 'No trader list: ' . $r['top']['error']);
            if ($r['top']['status'] === 404) {
                return ['ok' => false, 'error' => $r['token']['ok'] ? 'CoinGecko has no top trader data for this token yet. This data is in Beta and covers only some tokens; Whale watch shows its biggest holders instead.' : 'CoinGecko has no trading data for this address. It may be a wallet rather than a token mint, or a token that does not trade on a Solana DEX.'];
            }
            return ['ok' => false, 'error' => 'CoinGecko did not return the top traders: ' . $r['top']['error']];
        }
        $tc = $r['top']['call'];
        $top = self::parse($r['top']['json']);
        $buyers = $r['buyers']['ok'] ? self::parse($r['buyers']['json']) : [];
        if (!$top) {
            $ctx->end($s, 'error', 'Empty trader list');
            return ['ok' => false, 'error' => 'CoinGecko returned an empty list of traders for this token. This data is in Beta and covers only some tokens.'];
        }
        $ctx->end($s, 'ok', count($top) . ' traders by profit, ' . count($buyers) . ' by money spent');

        $ta = $r['token']['ok'] ? (array) dig($r['token']['json'], 'data.attributes', []) : [];
        $symbol = ltrim(strtoupper(trim((string) (!empty($ta['symbol']) ? $ta['symbol'] : $res['symbol']))), '$');
        $symbol = $symbol !== '' ? mb_substr($symbol, 0, 20) : short_addr($mint);
        $name = !empty($ta['name']) ? (string) $ta['name'] : $symbol;
        $image = isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null;
        $price = num(isset($ta['price_usd']) ? $ta['price_usd'] : null);
        $f['price'] = $L->add($r['token']['call'], 'Price now', $price, 'usd', 'data.attributes.price_usd');

        $s = $ctx->begin('score', 'Measuring the winners and the biggest buyers');
        $f['read'] = $L->derive('Traders read, ranked by profit taken', count($top), 'count', 'Traders in the response', [], ['call' => $tc, 'path' => 'data.attributes.traders']);
        $profit = 0;
        $loss = 0;
        foreach ($top as $t) {
            $tot = $t['real'] + (float) $t['unreal'];
            $profit += $tot > 0 ? 1 : 0;
            $loss += $tot < 0 ? 1 : 0;
        }
        $f['profit'] = $L->derive('Traders in the list who are in profit', $profit, 'count', 'Traders whose profit taken plus paper profit (where CoinGecko has it) is above zero', [$f['read']], ['call' => $tc, 'path' => 'data.attributes.traders[*].realized_pnl_usd']);

        // The most profitable traders.
        $win = array_slice($top, 0, self::WIN);
        $nw = count($win);
        $sumReal = 0.0;
        $sold = 0;
        $extra = 0;
        $buyUsd = 0.0;
        $buyAmt = 0.0;
        $paper = 0.0;
        $paperN = 0;
        foreach ($win as $t) {
            $sumReal += $t['real'];
            if ($t['buy_amt'] > 0 ? $t['sell_amt'] >= $t['buy_amt'] * self::SOLD_MOST / 100 : $t['sell_amt'] > 0) {
                $sold++;
            }
            if ($t['sell_amt'] > ($t['buy_amt'] * self::EXTRA / 100)) {
                $extra++;
            }
            if ($t['buy_amt'] > 0 && $t['buy_usd'] > 0) {
                $buyUsd += $t['buy_usd'];
                $buyAmt += $t['buy_amt'];
            }
            if ($t['unreal'] !== null) {
                $paper += $t['unreal'];
                $paperN++;
            }
        }
        $o = ['call' => $tc, 'path' => 'data.attributes.traders[0..' . ($nw - 1) . ']'];
        $f['win_n'] = $L->derive('Most profitable traders studied', $nw, 'count', 'The first traders of the list ranked by profit taken', [$f['read']], $o);
        $f['win_sum'] = $L->derive('Profit taken by the most profitable traders', round($sumReal, 2), 'usd_c', 'Sum of realized_pnl_usd over the most profitable traders', [$f['win_n']], ['call' => $tc, 'path' => 'data.attributes.traders[0..' . ($nw - 1) . '].realized_pnl_usd']);
        $f['win1'] = $L->add($tc, 'Profit taken by the most profitable trader', round($win[0]['real'], 2), 'usd_c', 'data.attributes.traders.0.realized_pnl_usd');
        $f['win_sold'] = $L->derive('Most profitable traders who sold most of what they bought', $sold, 'count', 'Traders whose tokens sold are at least ' . self::SOLD_MOST . '% of the tokens they bought', [$f['win_n']], ['call' => $tc, 'path' => 'data.attributes.traders[0..' . ($nw - 1) . '].total_sell_token_amount']);
        if ($extra) {
            $f['win_extra'] = $L->derive('Most profitable traders who sold more than they bought', $extra, 'count', 'Traders whose tokens sold are more than ' . self::EXTRA . '% of the tokens they bought', [$f['win_n']], ['call' => $tc, 'path' => 'data.attributes.traders[0..' . ($nw - 1) . '].total_buy_token_amount']);
        }
        if ($paperN) {
            $f['win_paper'] = $L->derive('Paper ' . ($paper >= 0 ? 'profit' : 'loss') . ' of the most profitable traders on tokens they still hold', round(abs($paper), 2), 'usd_c', 'Sum of unrealized_pnl_usd where CoinGecko has it, as a size', [$f['win_n']], ['call' => $tc, 'path' => 'data.attributes.traders[0..' . ($nw - 1) . '].unrealized_pnl_usd']);
            $f['paper_dir'] = $paper >= 0 ? 'profit' : 'loss';
            $f['win_paper_n'] = $L->derive('Most profitable traders with a paper profit figure', $paperN, 'count', 'Traders whose unrealized_pnl_usd is not empty', [$f['win_n']]);
        }
        if ($buyAmt > 0) {
            $f['win_cost'] = $L->derive('Average price the most profitable traders paid', $buyUsd / $buyAmt, 'usd', 'Money they spent buying divided by the tokens they bought', [$f['win_n']], ['call' => $tc, 'path' => 'data.attributes.traders[0..' . ($nw - 1) . '].total_buy_usd']);
            if ($price !== null && $buyUsd > 0) {
                $gap = ($price / ($buyUsd / $buyAmt) - 1) * 100;
                $f['vs_cost'] = $L->derive('How far the price now is ' . ($gap >= 0 ? 'above' : 'below') . ' what the most profitable traders paid', round(abs($gap), 2), 'pct_abs', 'Price now divided by their average buy price, minus 1, as a size', [$f['price'], $f['win_cost']]);
                $f['vs_dir'] = $gap >= 0 ? 'above' : 'below';
            }
        }

        // The biggest buyers.
        $bp = 0;
        $bl = 0;
        $bu = 0;
        $bc = $r['buyers']['ok'] ? $r['buyers']['call'] : null;
        foreach ($buyers as $t) {
            $tot = $t['real'] + (float) $t['unreal'];
            if ($tot > 0) {
                $bp++;
            } elseif ($tot < 0) {
                $bl++;
            } else {
                $bu++;
            }
        }
        if ($buyers) {
            $ob = ['call' => $bc, 'path' => 'data.attributes.traders[*].realized_pnl_usd'];
            $f['b_n'] = $L->derive('Biggest buyers read', count($buyers), 'count', 'Traders in the response ranked by money spent buying', [], ['call' => $bc, 'path' => 'data.attributes.traders']);
            $f['b_profit'] = $L->derive('Biggest buyers in profit', $bp, 'count', 'Buyers whose profit taken plus paper profit is above zero', [$f['b_n']], $ob);
            $f['b_loss'] = $L->derive('Biggest buyers losing money', $bl, 'count', 'Buyers whose profit taken plus paper profit is below zero', [$f['b_n']], $ob);
            if ($bu) {
                $f['b_unknown'] = $L->derive('Biggest buyers with no profit figure yet', $bu, 'count', 'Buyers with no profit taken and no paper profit figure', [$f['b_n']], $ob);
            }
            $f['b_spent'] = $L->derive('Money the biggest buyers spent', round(array_sum(array_column($buyers, 'buy_usd')), 2), 'usd_c', 'Sum of total_buy_usd over the biggest buyers', [$f['b_n']], ['call' => $bc, 'path' => 'data.attributes.traders[*].total_buy_usd']);
        }

        // Checks.
        $checks = [];
        $half = $nw / 2;
        $checks[] = Risk::check('tr_cashout', 'Winners cashing out', $sold > $half ? 'warn' : 'pass', $L->t($f['win_sold']) . ' of the ' . $L->t($f['win_n']) . ' most profitable traders have sold at least ⟦' . self::SOLD_MOST . '%⟧ of the tokens they bought' . ($sold > $half ? '. Most of the winners have taken their money out, so they are no longer betting on this token.' : '. Most of the winners still hold a good part of what they bought, so they could still sell it later.'), [$f['win_sold'], $f['win_n']]);
        $vc = $L->v(isset($f['vs_cost']) ? $f['vs_cost'] : null);
        if ($vc !== null && $f['vs_dir'] === 'below') {
            $vc = -$vc;
        }
        if ($vc !== null) {
            $st = $vc >= self::LATE ? 'warn' : 'pass';
            $checks[] = Risk::check('tr_cost', 'Price against what the winners paid', $st, 'The most profitable traders paid ' . $L->t($f['win_cost']) . ' a token on average. The price now is ' . $L->t($f['price']) . ', ' . $L->t($f['vs_cost']) . ($vc >= 0 ? ' above that' : ' below that') . '.' . ($st === 'warn' ? ' That is more than ⟦' . self::LATE . '%⟧ above their cost: they have a lot of profit they could take by selling, and buyers now pay far more than they did.' : ($vc < 0 ? ' Buyers today pay less than the winners did.' : '')), [$f['win_cost'], $f['price'], $f['vs_cost']]);
        } else {
            $checks[] = Risk::check('tr_cost', 'Price against what the winners paid', 'unknown', 'There is not enough buy data, or no current price, to compare what the winners paid with the price now.', []);
        }
        if ($buyers) {
            $known = $bp + $bl;
            $st = $known === 0 ? 'unknown' : ($bp >= $known / 2 ? 'pass' : 'warn');
            $d = 'Of the ' . $L->t($f['b_n']) . ' traders who spent the most buying this token (' . $L->t($f['b_spent']) . ' together), ' . self::split($L, $f['b_profit'], $f['b_loss']);
            $d .= $bu ? '; ' . $L->t($f['b_unknown']) . ' have neither sold nor have a paper profit figure yet.' : '.';
            if ($st === 'warn') {
                $d .= ' Most of the big buyers are down on this token.';
            }
            $checks[] = Risk::check('tr_buyers', 'Biggest buyers in profit', $st, $d, [$f['b_n'], $f['b_spent'], $f['b_profit'], $f['b_loss'], isset($f['b_unknown']) ? $f['b_unknown'] : null]);
        } else {
            $checks[] = Risk::check('tr_buyers', 'Biggest buyers in profit', 'unknown', 'CoinGecko did not return the list of biggest buyers for this token.', []);
        }
        $ctx->end($s, 'ok', count($checks) . ' checks');

        // Tables.
        $data = ['at' => $now, 'mint' => $mint, 'note' => $res['note'], 'tables' => [], 'charts' => [], 'winners' => []];
        $rows = [];
        foreach (array_slice($top, 0, self::ROWS) as $k => $t) {
            $row = self::row($L, $tc, $t, 'Trader ' . short_addr($t['address']), $k + 1);
            $rows[] = $row['cells'];
            if ($k < 3) {
                $data['winners'][] = ['address' => $t['address'], 'e_real' => $row['e_real'], 'e_buy' => $row['e_buy'], 'e_sell' => $row['e_sell'], 'sold_most' => $t['buy_amt'] > 0 ? $t['sell_amt'] >= $t['buy_amt'] * self::SOLD_MOST / 100 : $t['sell_amt'] > 0];
            }
        }
        $cols = [['t' => 'Rank', 'num' => true], 'Wallet', ['t' => 'Profit taken', 'num' => true], ['t' => 'Paper profit', 'num' => true, 'hide' => true], ['t' => 'Bought', 'num' => true], ['t' => 'Sold', 'num' => true, 'hide' => true], ['t' => 'Action']];
        $data['tables'][] = [
            'title' => 'Most profitable traders of ' . $symbol,
            'sub' => 'Ranked by profit already taken. Paper profit is what they would make selling what they still hold now, where CoinGecko has it.',
            'call' => $tc,
            'cols' => $cols,
            'rows' => $rows,
        ];
        $rowsB = [];
        foreach (array_slice($buyers, 0, 10) as $k => $t) {
            $row = self::row($L, $bc, $t, 'Buyer ' . short_addr($t['address']), $k + 1);
            $rowsB[] = $row['cells'];
        }
        if ($rowsB) {
            $data['tables'][] = [
                'title' => 'Biggest buyers of ' . $symbol,
                'sub' => 'Ranked by money spent buying the token.',
                'call' => $bc,
                'cols' => $cols,
                'rows' => $rowsB,
            ];
        }
        return ['ok' => true, 'subject' => ['name' => $name, 'symbol' => $symbol, 'image' => $image, 'mint' => $mint], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $sym = '**' . Token::stripNums((string) $T['subject']['symbol']) . '**';
        $chk = [];
        foreach ($T['checks'] as $c) {
            $chk[$c['key']] = $c;
        }
        $p = [];
        $cash = isset($chk['tr_cashout']) && $chk['tr_cashout']['status'] === 'warn';
        $p[] = ($cash ? '**The winners are cashing out.**' : '**The winners are mostly still in.**') . ' The ' . $L->t($f['win_n']) . ' most profitable traders of ' . $sym . ' took ' . $L->t($f['win_sum']) . ' in profit between them; the top one alone took ' . $L->t($f['win1']) . '. ' . $L->t($f['win_sold']) . ' of them have sold at least ⟦' . self::SOLD_MOST . '%⟧ of what they bought.';
        if ($L->has(isset($f['vs_cost']) ? $f['vs_cost'] : null)) {
            $p[] = 'They paid ' . $L->t($f['win_cost']) . ' a token on average; the price now is ' . $L->t($f['price']) . ', ' . $L->t($f['vs_cost']) . ' ' . $f['vs_dir'] . ' that.';
        }
        if ($L->has(isset($f['b_n']) ? $f['b_n'] : null)) {
            $p[] = 'Of the ' . $L->t($f['b_n']) . ' biggest buyers, ' . self::split($L, $f['b_profit'], $f['b_loss']) . '.';
        }
        if (!empty($d['note'])) {
            $p[] = $d['note'];
        }
        $sections = [];
        if ($d['winners']) {
            $lines = [];
            foreach ($d['winners'] as $i => $w) {
                $lines[] = '- `' . short_addr($w['address']) . '` took ' . $L->t($w['e_real']) . ' in profit. It spent ' . $L->t($w['e_buy']) . ' buying and got ' . $L->t($w['e_sell']) . ' selling, and ' . ($w['sold_most'] ? 'has sold most of what it bought.' : 'still holds a good part of what it bought.') . ' [Scan this wallet](/?kind=wallet&address=' . $w['address'] . ')';
            }
            $sections[] = ['title' => 'The three biggest winners', 'md' => implode("\n", $lines)];
        }
        $more = [];
        if ($L->has(isset($f['win_paper']) ? $f['win_paper'] : null)) {
            $more[] = '- For ' . $L->t($f['win_paper_n']) . ' of the most profitable traders, CoinGecko also has a paper result on the tokens they still hold: a ' . $f['paper_dir'] . ' of ' . $L->t($f['win_paper']) . ($L->v($f['win_paper_n']) > 1 ? ' together.' : '.') . ($f['paper_dir'] === 'profit' ? ' Selling those tokens would turn it into real money and push the price down.' : ' They are down on what they still hold.');
        }
        if ($L->has(isset($f['win_extra']) ? $f['win_extra'] : null)) {
            $more[] = '- ' . $L->t($f['win_extra']) . ' of the most profitable traders sold more tokens than they bought. They got the rest another way, for example an airdrop, a transfer or a launch allocation, so their profit can look larger than their trading alone.';
        }
        $more[] = '- ' . $L->t($f['profit']) . ' of the ' . $L->t($f['read']) . ' traders on CoinGecko\'s list are in profit. The list is ranked by profit, so it shows the winners first; it is not a sample of everyone who traded.';
        $sections[] = ['title' => 'What the numbers say', 'md' => implode("\n", $more)];
        $sections[] = ['title' => 'How to read top traders', 'md' => implode("\n", [
            '- Profit taken is money a trader already made by selling. Paper profit is what they would make if they sold what they still hold at today\'s price.',
            '- When the winners have sold most of what they bought, the people who made money are gone and the price depends on new buyers. When they still hold a lot, they could sell later, which can push the price down.',
            '- What the winners paid shows how early they were. A price far above it means late buyers pay much more than the people now sitting on profit.',
            '- A wallet can be a person, a trading bot or an exchange. Tap Scan wallet to see what else it holds.',
            '- CoinGecko\'s top trader data is in Beta: it covers only some tokens and can change as CoinGecko improves it.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    // "N are in profit and M are losing money", with none for a zero.
    private static function split(Ledger $L, $eP, $eL): string
    {
        $a = $L->v($eP) > 0 ? $L->t($eP) . ' are in profit' : 'none is in profit';
        $b = $L->v($eL) > 0 ? $L->t($eL) . ' are losing money' : 'none is losing money';
        return $a . ' and ' . $b;
    }

    // The trader list from a top_traders response, numbers parsed.
    private static function parse($json): array
    {
        $out = [];
        foreach ((array) dig($json, 'data.attributes.traders', []) as $i => $t) {
            if (!is_array($t) || empty($t['address'])) {
                continue;
            }
            $label = trim((string) (!empty($t['label']) ? $t['label'] : (!empty($t['name']) ? $t['name'] : '')));
            $out[] = [
                'i' => $i, 'address' => (string) $t['address'], 'label' => $label,
                'real' => (float) num(isset($t['realized_pnl_usd']) ? $t['realized_pnl_usd'] : 0),
                'unreal' => num(isset($t['unrealized_pnl_usd']) ? $t['unrealized_pnl_usd'] : null),
                'buys' => (int) (isset($t['total_buy_count']) ? $t['total_buy_count'] : 0), 'sells' => (int) (isset($t['total_sell_count']) ? $t['total_sell_count'] : 0),
                'buy_amt' => (float) num(isset($t['total_buy_token_amount']) ? $t['total_buy_token_amount'] : 0), 'sell_amt' => (float) num(isset($t['total_sell_token_amount']) ? $t['total_sell_token_amount'] : 0),
                'buy_usd' => (float) num(isset($t['total_buy_usd']) ? $t['total_buy_usd'] : 0), 'sell_usd' => (float) num(isset($t['total_sell_usd']) ? $t['total_sell_usd'] : 0),
            ];
        }
        return $out;
    }

    // One table row with its evidence.
    private static function row(Ledger $L, $call, array $t, string $who, int $rank): array
    {
        $base = 'data.attributes.traders.' . $t['i'] . '.';
        $eReal = $L->add($call, $who . ': profit taken', round($t['real'], 2), 'usd_c', $base . 'realized_pnl_usd');
        $eUn = $t['unreal'] !== null ? $L->add($call, $who . ': paper profit', round($t['unreal'], 2), 'usd_c', $base . 'unrealized_pnl_usd') : null;
        $eBuy = $L->add($call, $who . ': money spent buying', round($t['buy_usd'], 2), 'usd_c', $base . 'total_buy_usd');
        $eSell = $L->add($call, $who . ': money got selling', round($t['sell_usd'], 2), 'usd_c', $base . 'total_sell_usd');
        $sub = $t['label'] !== '' ? $t['label'] : number_format($t['buys']) . ' buys, ' . number_format($t['sells']) . ' sells';
        return [
            'e_real' => $eReal, 'e_buy' => $eBuy, 'e_sell' => $eSell,
            'cells' => [
                (string) $rank,
                ['addr' => $t['address'], 'sub' => $sub],
                ['e' => $eReal],
                $eUn ? ['e' => $eUn] : '',
                ['e' => $eBuy],
                ['e' => $eSell],
                ['href' => '/?kind=wallet&address=' . rawurlencode($t['address']), 't' => 'Scan wallet'],
            ],
        ];
    }
}
