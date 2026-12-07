<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Markdown;
use Proofhound\Risk;
use Proofhound\Solana;

// Portfolio coach: a daily brief for one portfolio. A Solana wallet is read from CoinGecko's
// wallet balances and PnL; a practice account arrives as a holdings list from the caller and is
// priced with CoinGecko onchain prices. The notes say what to consider, never what to trade.
//
// Demo mode: $opt['holdings'] = [['mint' => mint, 'symbol' => 'SOL', 'amount' => 1.5, 'cost_usd' => 210.0 or null], ...]
// where cost_usd is the total USD paid for the whole position. Optional $opt['label'] names the
// account and $opt['realized_usd'] adds a realized result.
class Coach
{
    const DUST_USD = 1.0;
    const CONC_WARN = 40.0;
    const CONC_FAIL = 70.0;
    const STABLE_MIN = 10.0;
    const DOWN_WARN = 30.0;
    const DUST_WARN = 5;
    const VERDICT_DAYS = 30;
    const NEWS_DAYS = 7;
    const MAX_HEADLINES = 3;
    const NEWS_TOP = 8;
    const TOPICS = ['coach_concentration' => 'too much money in one token', 'coach_stables' => 'a small cash buffer (stablecoins)', 'coach_verdicts' => 'a risky Proofhound rating', 'coach_drawdown' => 'tokens worth less than you paid', 'coach_dust' => 'tiny leftover balances'];
    const MAX_DEMO = 30;
    const WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];

    public static function meta(): array
    {
        return [
            'kind' => 'coach',
            'label' => 'Portfolio coach',
            'cmd' => 'coach',
            'emoji' => "\u{1F9ED}",
            'mcp' => 'portfolio_coach',
            'needs' => 'wallet',
            'optional' => false,
            'match' => '/\bcoach\b|\bmy portfolio\b|\bportfolio (?:brief|review|check)\b/',
            'plan' => 'Plan: value every holding, measure the day, concentration and the stablecoin buffer, look up recent Proofhound verdicts and headlines, then write the coach notes.',
            'blurb' => 'A check-up of one wallet: what it is worth, how it did today, profit and loss, and what to think about.',
            'every' => null,
            'example' => '5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1',
        ];
    }

    public static function title(array $T): string
    {
        return 'Portfolio coach, ' . $T['subject']['name'] . ', ' . gmdate('M j, H:i') . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        if (!empty($opt['holdings']) && is_array($opt['holdings'])) {
            $label = isset($opt['label']) && trim((string) $opt['label']) !== '' ? self::clean((string) $opt['label']) : 'Practice account';
            $P = self::fromDemo($ctx, $opt['holdings'], $label, isset($opt['realized_usd']) ? num($opt['realized_usd']) : null);
        } else {
            $arg = trim(isset($opt['arg']) ? (string) $opt['arg'] : '');
            $addr = !empty($opt['address']) && is_sol_address($opt['address']) ? $opt['address'] : (is_sol_address($arg) ? $arg : null);
            if (!$addr) {
                return ['ok' => false, 'error' => 'Give the coach a Solana wallet address to brief.'];
            }
            $P = self::fromWallet($ctx, $addr);
        }
        if (!$P['ok']) {
            return $P;
        }
        $mode = $P['mode'];
        $H = $P['holdings'];
        $f = $P['f'];
        if (!$H) {
            return ['ok' => false, 'error' => $mode === 'wallet' ? 'This wallet holds no priced position worth at least 1 USD on Solana, so there is nothing to brief.' : 'None of the demo holdings could be priced on CoinGecko at 1 USD or more, so there is nothing to brief.'];
        }

        // Value, shares and the day.
        $s = $ctx->begin('score', 'Measuring value, the day\'s move, concentration and the stablecoin buffer');
        usort($H, function ($a, $b) {
            return $b['value'] <=> $a['value'];
        });
        $covered = 0.0;
        $stable = 0.0;
        $prev = 0.0;
        foreach ($H as $h) {
            $covered += $h['value'];
            $stable += $h['stable'] ? $h['value'] : 0.0;
            $prev += $h['chg24'] !== null && $h['chg24'] > -99.99 ? $h['value'] / (1 + $h['chg24'] / 100) : $h['value'];
        }
        // A wallet with more balances than one page: CoinGecko's own total is the value, the page is what was read.
        $partial = !empty($P['partial']) && isset($f['api_total']) && $L->v($f['api_total']) > $covered;
        if ($partial) {
            $total = (float) $L->v($f['api_total']);
            $f['total'] = $f['api_total'];
            $f['covered'] = $L->derive('Value of the balances read', round($covered, 2), 'usd_c', 'Sum of position values worth at least 1 USD among the balances CoinGecko returned', array_column($H, 'e_value'));
        } else {
            $total = $covered;
            $f['total'] = $L->derive('Portfolio value', round($covered, 2), 'usd_c', 'Sum of position values worth at least 1 USD', array_column($H, 'e_value'));
        }
        $base = $partial ? $f['covered'] : $f['total'];
        $f['positions'] = $L->derive('Positions worth at least 1 USD', count($H), 'count', 'Count of priced positions worth 1 USD or more', []);
        $f['dust'] = $L->derive('Dust or unpriced balances', $P['dust'], 'count', 'Balances worth under 1 USD or without a price', [], $P['dust_src']);
        foreach ($H as $k => $h) {
            $H[$k]['share'] = $total > 0 ? $h['value'] / $total * 100 : 0.0;
            $H[$k]['e_share'] = $L->derive('Share of the portfolio in ' . $h['symbol'], round($H[$k]['share'], 2), 'pct_abs', 'Position value divided by portfolio value', [$h['e_value'], $f['total']]);
        }
        if ($prev > 0) {
            $f['prev'] = $L->derive('Value 24h ago at current balances', round($prev, 2), 'usd_c', 'Each position value divided by one plus its 24h price change, summed; positions without a 24h change count as unchanged', array_merge([$base], array_slice(array_filter(array_column($H, 'e_chg')), 0, 12)));
            $f['chg_usd'] = $L->derive('Change over 24h in USD', round($covered - $prev, 2), 'usd_c', 'Value now minus the value 24h ago at current balances', [$base, $f['prev']]);
            $f['chg'] = $L->derive('Change over 24h', round(($covered / $prev - 1) * 100, 2), 'pct', 'Value now divided by the value 24h ago at current balances, minus 1', [$base, $f['prev']]);
        }
        $f['stable_share'] = $L->derive('Stablecoin share', round($total > 0 ? $stable / $total * 100 : 0, 2), 'pct_abs', 'Stablecoin value divided by portfolio value', [$f['total']]);
        $largestNs = null;
        $movers = [];
        foreach ($H as $k => $h) {
            if ($h['stable']) {
                continue;
            }
            if ($largestNs === null) {
                $largestNs = $k;
            }
            if ($h['chg24'] !== null && $h['e_chg']) {
                $movers[] = $k;
            }
        }
        $best = null;
        $worst = null;
        foreach ($movers as $k) {
            if ($best === null || $H[$k]['chg24'] > $H[$best]['chg24']) {
                $best = $k;
            }
            if ($worst === null || $H[$k]['chg24'] < $H[$worst]['chg24']) {
                $worst = $k;
            }
        }
        $ctx->end($s, 'ok', count($H) . ' position(s) valued');

        // Recent Proofhound verdicts and headlines on the largest holdings.
        $s = $ctx->begin('context', 'Looking up recent Proofhound verdicts and CoinGecko headlines for the holdings');
        $since = time() - self::VERDICT_DAYS * 86400;
        $reports = [];
        foreach ($H as $k => $h) {
            if ($h['stable'] || $h['native'] || $h['mint'] === Solana::WSOL) {
                continue;
            }
            try {
                $row = Db::one("SELECT id, risk_level, created_at FROM runs WHERE mint = ? AND kind = 'token' ORDER BY created_at DESC LIMIT 1", [$h['mint']]);
            } catch (\Throwable $e) {
                $row = null;
            }
            if ($row && (int) $row['created_at'] >= $since) {
                $reports[] = ['k' => $k, 'symbol' => $h['symbol'], 'mint' => $h['mint'], 'id' => $row['id'], 'risk_level' => $row['risk_level'], 'created_at' => (int) $row['created_at']];
            }
        }
        $flagged = [];
        if ($reports) {
            $vs = $L->addSource('Proofhound token reports for these holdings', '/r', $reports);
            foreach ($reports as $j => $x) {
                if (in_array($x['risk_level'], ['High', 'Critical'], true)) {
                    $x['e_at'] = $L->add($vs, $x['symbol'] . ' report date', $x['created_at'], 'time', $j . '.created_at', ['display' => gmdate('M j, Y', $x['created_at'])]);
                    $x['q'] = $H[$x['k']]['q'];
                    $flagged[] = $x;
                }
            }
        }
        $newsFor = [];
        foreach (array_slice($H, 0, self::NEWS_TOP) as $h) {
            if ($h['stable']) {
                continue;
            }
            $cid = $h['native'] ? 'solana' : CoinIndex::coin($h['mint'], $ctx);
            $cid = $cid ?: $h['coin_id'];
            if ($cid === 'wrapped-solana') {
                $cid = 'solana';
            }
            if (!$cid || isset($newsFor[$cid])) {
                continue;
            }
            $newsFor[$cid] = $h;
            if (count($newsFor) >= 3) {
                break;
            }
        }
        $headlines = [];
        if ($newsFor) {
            $specs = [];
            $ids = array_keys($newsFor);
            foreach ($ids as $j => $cid) {
                $specs['n' . $j] = ['path' => '/news', 'params' => ['coin_id' => $cid, 'per_page' => 5, 'page' => 1], 'ttl' => 300, 'label' => 'CoinGecko news for ' . $newsFor[$cid]['symbol'], 'docs' => 'news'];
            }
            $nr = $ctx->cg->batch($specs);
            $lists = [];
            foreach ($ids as $j => $cid) {
                $x = $nr['n' . $j];
                $lists[$j] = [];
                if ($x['ok']) {
                    foreach ((array) $x['json'] as $i => $n) {
                        if (!is_array($n) || empty($n['title']) || empty($n['posted_at'])) {
                            continue;
                        }
                        $ts = strtotime((string) $n['posted_at']);
                        if (!$ts || $ts < time() - self::NEWS_DAYS * 86400) {
                            continue;
                        }
                        $lists[$j][] = ['n' => $n, 'i' => $i, 'ts' => $ts, 'call' => $x['call'], 'h' => $newsFor[$cid]];
                    }
                }
            }
            // One headline per holding first, then the next freshest, at most three.
            $seen = [];
            for ($round = 0; $round < 5 && count($headlines) < self::MAX_HEADLINES; $round++) {
                foreach ($lists as $j => $list) {
                    if (!isset($list[$round]) || count($headlines) >= self::MAX_HEADLINES) {
                        continue;
                    }
                    $it = $list[$round];
                    $key = isset($it['n']['url']) ? (string) $it['n']['url'] : (string) $it['n']['title'];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $sym = $it['h']['symbol'];
                    $title = self::clean((string) $it['n']['title']);
                    $eT = $L->add($it['call'], $sym . ' headline', $title, 'text', $it['i'] . '.title', ['display' => $title]);
                    $headlines[] = [
                        'q' => $it['h']['q'], 'title' => $title, 'source' => self::clean(isset($it['n']['source_name']) ? (string) $it['n']['source_name'] : 'a news source'), 'e_title' => $eT,
                        'e_age' => $L->derive($sym . ' headline age', round((time() - $it['ts']) / 3600, 1), 'hours', 'Now minus the headline\'s posted_at', [$eT], ['call' => $it['call'], 'path' => $it['i'] . '.posted_at']),
                    ];
                }
            }
        }
        $ctx->end($s, 'ok', count($reports) . ' recent report(s), ' . count($headlines) . ' headline(s)');

        // Coach notes.
        $checks = [];
        if ($largestNs === null) {
            $checks[] = Risk::check('coach_concentration', 'Biggest token\'s share', 'pass', 'Everything here is a stablecoin (a coin built to hold a steady price), so no single token can swing the account up or down.', [$f['stable_share']]);
        } else {
            $h = $H[$largestNs];
            $st = $h['share'] > self::CONC_FAIL ? 'fail' : ($h['share'] > self::CONC_WARN ? 'warn' : 'pass');
            $checks[] = Risk::check('coach_concentration', 'Biggest token\'s share', $st, $st === 'pass'
                ? 'Your biggest holding that is not a stablecoin, **' . $h['q'] . '**, is ' . $L->t($h['e_share']) . ' of the portfolio, under the ⟦' . self::pf(self::CONC_WARN) . '%⟧ line.'
                : '**' . $h['q'] . '** is ' . $L->t($h['e_share']) . ' of your portfolio, more than ⟦' . self::pf(self::CONC_WARN) . '%⟧. If this one token drops hard, the whole account drops with it. Consider whether your plan should limit how much goes into any one token.', [$h['e_share']]);
        }
        $ss = (float) $L->v($f['stable_share']);
        if ($ss >= self::STABLE_MIN) {
            $checks[] = Risk::check('coach_stables', 'Cash buffer (stablecoins)', 'pass', 'Stablecoins (coins built to hold a steady price) are ' . $L->t($f['stable_share']) . ' of your portfolio, above the ⟦' . self::pf(self::STABLE_MIN) . '%⟧ cash buffer.', [$f['stable_share']]);
        } else {
            $checks[] = Risk::check('coach_stables', 'Cash buffer (stablecoins)', 'warn', ($stable > 0
                ? 'Stablecoins (coins built to hold a steady price) are only ' . $L->t($f['stable_share']) . ' of your portfolio, under a ⟦' . self::pf(self::STABLE_MIN) . '%⟧ cash buffer.'
                : 'This portfolio holds no stablecoins (coins built to hold a steady price), while the guide is a cash buffer of at least ⟦' . self::pf(self::STABLE_MIN) . '%⟧.')
                . ' Consider whether you want some cash on hand for fees and for price drops, so a bad day never forces you to sell.', [$f['stable_share']]);
        }
        if ($flagged) {
            $crit = false;
            $parts = [];
            $ev = [];
            foreach ($flagged as $x) {
                $crit = $crit || $x['risk_level'] === 'Critical';
                $parts[] = '**' . $x['q'] . '** ' . $x['risk_level'] . ' risk on ' . $L->t($x['e_at']) . ' ([report](/r/' . $x['id'] . '))';
                $ev[] = $x['e_at'];
            }
            $checks[] = Risk::check('coach_verdicts', 'Recent Proofhound ratings', $crit ? 'fail' : 'warn', 'A recent Proofhound check rated ' . Token::listJoin($parts) . '. Consider reading the failed checks in ' . (count($flagged) === 1 ? 'the report' : 'each report') . ' again, and whether the amount you hold still fits that risk.', $ev);
        } elseif ($reports) {
            $checks[] = Risk::check('coach_verdicts', 'Recent Proofhound ratings', 'pass', 'Proofhound checked ' . self::word(count($reports)) . ' of these tokens in the last ⟦' . self::VERDICT_DAYS . ' days⟧, and none was rated High or Critical risk.', []);
        } else {
            $checks[] = Risk::check('coach_verdicts', 'Recent Proofhound ratings', 'unknown', 'Proofhound has not checked any of these tokens in the last ⟦' . self::VERDICT_DAYS . ' days⟧. Consider running a token check on your biggest ones.', []);
        }
        $down = [];
        $withCost = 0;
        foreach ($H as $h) {
            if ($h['vs_cost'] === null || $h['stable']) {
                continue;
            }
            $withCost++;
            if ($h['vs_cost'] < -self::DOWN_WARN) {
                $down[] = $h;
            }
        }
        usort($down, function ($a, $b) {
            return $a['vs_cost'] <=> $b['vs_cost'];
        });
        $against = $mode === 'wallet' ? 'its average buy price' : 'what you paid for it';
        if ($down) {
            $parts = [];
            foreach (array_slice($down, 0, 3) as $h) {
                $parts[] = '**' . $h['q'] . '** ' . $L->t($h['e_vs_cost']);
            }
            $list = count($down) > 3 ? implode(', ', $parts) . ' and ' . self::word(count($down) - 3) . ' more' : Token::listJoin($parts);
            $checks[] = Risk::check('coach_drawdown', 'Value against what you paid', 'warn', 'These are down more than ⟦' . self::pf(self::DOWN_WARN) . '%⟧ from ' . ($mode === 'wallet' ? 'your average buy price' : 'what you paid') . ': ' . $list . '. Consider whether your reason for buying still holds, and what would change your mind.', array_column(array_slice($down, 0, 3), 'e_vs_cost'));
        } elseif ($withCost) {
            $checks[] = Risk::check('coach_drawdown', 'Value against what you paid', 'pass', 'None of the tokens with a known purchase price is down more than ⟦' . self::pf(self::DOWN_WARN) . '%⟧ from ' . $against . '.', []);
        } else {
            $checks[] = Risk::check('coach_drawdown', 'Value against what you paid', 'unknown', $mode === 'wallet' ? 'CoinGecko does not know what this wallet paid for these tokens, so gains or losses against the buy price cannot be measured.' : 'The demo holdings have no purchase price recorded, so gains or losses against it cannot be measured.', []);
        }
        $dust = (int) $P['dust'];
        if ($dust >= self::DUST_WARN) {
            $checks[] = Risk::check('coach_dust', 'Tiny leftover balances', 'warn', $L->t($f['dust']) . ($mode === 'wallet'
                ? ' token balances are worth under ⟦$1⟧ or have no price. Consider closing the worthless token accounts: closing one gives back the small deposit (rent) it holds, and the wallet gets easier to read. Never open links promoted by tokens you did not get yourself.'
                : ' demo holdings are worth under ⟦$1⟧ or have no price. Consider clearing them out so the account shows only real holdings.'), [$f['dust']]);
        } else {
            $checks[] = Risk::check('coach_dust', 'Tiny leftover balances', 'pass', $dust ? 'Only ' . $L->t($f['dust']) . ' balance' . ($dust === 1 ? ' is' : 's are') . ' worth under ⟦$1⟧ or not priced.' : 'No tiny balances under ⟦$1⟧, and every balance has a price.', [$f['dust']]);
        }

        // Holdings table.
        $rows = [];
        foreach (array_slice($H, 0, 12) as $h) {
            $rows[] = [
                ['tok' => ['symbol' => $h['symbol'], 'name' => $h['name'], 'image' => $h['image']]],
                $h['e_amount'] ? ['e' => $h['e_amount']] : 'n/a',
                ['e' => $h['e_value']],
                ['e' => $h['e_share']],
                $h['e_chg'] ? ['chg' => $h['chg24'], 'e' => $h['e_chg']] : 'n/a',
                $h['e_res'] ? ['e' => $h['e_res']] : 'n/a',
            ];
        }
        $resultNote = $mode === 'wallet' ? 'Result is the unrealized PnL CoinGecko computes for the token.' : 'Result is value minus the recorded cost.';
        $data = [
            'mode' => $mode,
            'partial' => $partial,
            'name' => $P['name'],
            'holdings' => array_slice($H, 0, 12),
            'largest' => $H[0],
            'largest_ns' => $largestNs !== null ? $H[$largestNs] : null,
            'best' => $best !== null ? $H[$best] : null,
            'worst' => $worst !== null && $worst !== $best ? $H[$worst] : null,
            'headlines' => $headlines,
            'flagged' => $flagged,
            'news_for' => array_values(array_map(function ($h) {
                return $h['q'];
            }, $newsFor)),
            'alert' => ['name' => $P['name'], 'total' => $L->d($f['total']), 'chg' => isset($f['chg']) ? $L->d($f['chg']) : null],
            'tables' => [['title' => 'Holdings', 'sub' => 'Positions worth at least 1 USD, largest first. ' . $resultNote, 'call' => $P['call'], 'cols' => ['Token', ['t' => 'Amount', 'num' => true], ['t' => 'Value', 'num' => true], ['t' => 'Share', 'num' => true], ['t' => '24h', 'num' => true], ['t' => 'Result', 'num' => true]], 'rows' => $rows]],
            'charts' => [],
        ];
        $subject = $mode === 'wallet'
            ? ['name' => 'Wallet ' . short_addr($P['address']), 'symbol' => 'COACH', 'image' => null, 'mint' => null, 'address' => $P['address']]
            : ['name' => $P['name'], 'symbol' => 'COACH', 'image' => null, 'mint' => null];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    // A Solana wallet from CoinGecko's wallet balances and PnL.
    private static function fromWallet(Ctx $ctx, string $addr): array
    {
        $L = $ctx->L;
        $s = $ctx->begin('fetch', 'Reading the wallet\'s balances and profit and loss from CoinGecko');
        $r = $ctx->cg->batch(['bal' => CoinGecko::sWalletBalances($addr), 'pnl' => CoinGecko::sWalletPnl($addr)]);
        if (!$r['bal']['ok']) {
            $ctx->end($s, 'error', 'Balances unavailable: ' . $r['bal']['error']);
            return ['ok' => false, 'error' => 'CoinGecko did not return balances for this wallet: ' . $r['bal']['error']];
        }
        $bc = $r['bal']['call'];
        $pc = $r['pnl']['call'];
        // A wallet with no swap history comes back with zero totals and no tokens: that is "unknown", not a zero result.
        $pnlOk = $r['pnl']['ok'] && (int) dig($r['pnl']['json'], 'data.attributes.total_tokens', 0) > 0;
        $stats = [];
        if ($pnlOk) {
            foreach ((array) dig($r['pnl']['json'], 'data.attributes.token_stats', []) as $k => $t) {
                if (is_array($t) && !empty($t['address']) && !isset($stats[$t['address']])) {
                    $stats[$t['address']] = ['k' => $k, 't' => $t];
                }
            }
        }
        $H = [];
        $dust = 0;
        foreach ((array) dig($r['bal']['json'], 'data.attributes.balances', []) as $i => $b) {
            if (!is_array($b)) {
                continue;
            }
            $value = num(isset($b['value_usd']) ? $b['value_usd'] : null);
            if ($value === null || $value < self::DUST_USD) {
                $dust++;
                continue;
            }
            $mint = (string) $b['address'];
            $native = (isset($b['token_type']) && $b['token_type'] === 'native') || $mint === Solana::SYSTEM;
            $sym = strtoupper(self::clean((string) $b['symbol']));
            $sym = $sym !== '' ? $sym : short_addr($mint);
            $p = 'data.attributes.balances.' . $i;
            $cid = !empty($b['coingecko_coin_id']) ? (string) $b['coingecko_coin_id'] : null;
            $h = [
                'mint' => $mint, 'native' => $native, 'symbol' => $sym, 'q' => Token::stripNums($sym), 'name' => self::clean((string) $b['name']), 'image' => null, 'coin_id' => $cid,
                'amount' => num($b['balance']), 'price' => num($b['price_usd']), 'value' => (float) $value, 'chg24' => num(isset($b['h24_price_change_percentage']) ? $b['h24_price_change_percentage'] : null),
                'stable' => in_array($cid, Wallet::STABLE_IDS, true) || in_array($sym, Wallet::STABLE_SYMS, true),
                'e_amount' => $L->add($bc, $sym . ' amount held', num($b['balance']), 'amount', $p . '.balance'),
                'e_price' => $L->add($bc, $sym . ' price', num($b['price_usd']), 'usd', $p . '.price_usd'),
                'e_value' => $L->add($bc, 'Value of ' . $sym, round((float) $value, 2), 'usd_c', $p . '.value_usd'),
                'e_chg' => $L->add($bc, $sym . ' 24h change', num(isset($b['h24_price_change_percentage']) ? $b['h24_price_change_percentage'] : null), 'pct', $p . '.h24_price_change_percentage'),
                'res' => null, 'e_res' => null, 'vs_cost' => null, 'e_vs_cost' => null,
            ];
            if (isset($stats[$mint])) {
                $t = $stats[$mint]['t'];
                $sp = 'data.attributes.token_stats.' . $stats[$mint]['k'];
                $u = num(isset($t['unrealized_pnl_usd']) ? $t['unrealized_pnl_usd'] : null);
                if ($u !== null) {
                    $h['res'] = $u;
                    $h['e_res'] = $L->add($pc, $sym . ' unrealized result', round($u, 2), 'usd_c', $sp . '.unrealized_pnl_usd');
                }
                $avg = num(isset($t['average_buy_price_usd']) ? $t['average_buy_price_usd'] : null);
                if ($avg !== null && $avg > 0 && (int) (isset($t['total_buy_count']) ? $t['total_buy_count'] : 0) > 0 && $h['price'] !== null && $h['e_price']) {
                    $eAvg = $L->add($pc, $sym . ' average entry price', $avg, 'usd', $sp . '.average_buy_price_usd');
                    $h['vs_cost'] = round(($h['price'] / $avg - 1) * 100, 2);
                    $h['e_vs_cost'] = $L->derive($sym . ' price against its average entry', $h['vs_cost'], 'pct', 'Current price divided by the average entry price, minus 1', [$h['e_price'], $eAvg]);
                }
            }
            $H[] = $h;
        }
        $f = [];
        $attrs = (array) dig($r['bal']['json'], 'data.attributes', []);
        $nRead = count((array) (isset($attrs['balances']) ? $attrs['balances'] : []));
        $nAll = (int) num(isset($attrs['total_holdings']) ? $attrs['total_holdings'] : 0);
        $partial = $nAll > $nRead;
        if ($partial) {
            $f['api_total'] = $L->add($bc, 'Wallet value reported by CoinGecko', num(isset($attrs['total_value_usd']) ? $attrs['total_value_usd'] : null), 'usd_c', 'data.attributes.total_value_usd');
            $f['n_all'] = $L->add($bc, 'Token balances in the wallet', $nAll, 'count', 'data.attributes.total_holdings');
            $f['n_read'] = $L->derive('Token balances read', $nRead, 'count', 'Balances CoinGecko returned on the first page, largest first', [], ['call' => $bc, 'path' => 'data.attributes.balances']);
        }
        if ($pnlOk) {
            $a = dig($r['pnl']['json'], 'data.attributes', []);
            $f['realized'] = $L->add($pc, 'Realized result, all time', num(isset($a['total_realized_pnl_usd']) ? $a['total_realized_pnl_usd'] : null), 'usd_c', 'data.attributes.total_realized_pnl_usd');
            $f['unrealized'] = $L->add($pc, 'Unrealized result on current holdings', num(isset($a['total_unrealized_pnl_usd']) ? $a['total_unrealized_pnl_usd'] : null), 'usd_c', 'data.attributes.total_unrealized_pnl_usd');
        }
        $ctx->end($s, 'ok', count($H) . ' priced position(s), ' . $dust . ' dust or unpriced, PnL ' . ($pnlOk ? 'read' : ($r['pnl']['ok'] ? 'empty' : 'unavailable')));
        return ['ok' => true, 'mode' => 'wallet', 'name' => 'Wallet ' . short_addr($addr), 'address' => $addr, 'holdings' => $H, 'dust' => $dust, 'partial' => $partial, 'dust_src' => ['call' => $bc, 'path' => 'data.attributes.balances[*].value_usd'], 'call' => $bc, 'f' => $f];
    }

    // A practice account: the caller's holdings list, priced with CoinGecko onchain prices.
    private static function fromDemo(Ctx $ctx, array $holdings, string $label, $realized): array
    {
        $L = $ctx->L;
        $list = array_values($holdings);
        $src = $L->addSource('Practice account holdings', '/account', $list);
        $rows = [];
        $dust = 0;
        foreach ($list as $i => $x) {
            if (!is_array($x)) {
                continue;
            }
            $mint = trim(isset($x['mint']) ? (string) $x['mint'] : '');
            if (in_array(strtolower($mint), ['native', 'sol'], true) || $mint === Solana::SYSTEM) {
                $mint = Solana::WSOL;
            }
            $amt = num(isset($x['amount']) ? $x['amount'] : null);
            if (!is_sol_address($mint) || $amt === null || $amt <= 0 || isset($rows[$mint])) {
                continue;
            }
            if (count($rows) >= self::MAX_DEMO) {
                $dust++;
                continue;
            }
            $rows[$mint] = ['i' => $i, 'mint' => $mint, 'amount' => (float) $amt, 'symbol' => strtoupper(self::clean(isset($x['symbol']) ? (string) $x['symbol'] : '')), 'cost' => num(isset($x['cost_usd']) ? $x['cost_usd'] : null)];
        }
        if (!$rows) {
            return ['ok' => false, 'error' => 'The practice account has no holdings with a Solana mint and a positive amount.'];
        }
        $mints = array_keys($rows);
        $s = $ctx->begin('fetch', 'Pricing the ' . strtolower($label) . ' holdings with CoinGecko onchain prices');
        $ps = CoinGecko::sOnchainPrice($mints);
        $ps['params']['include_24hr_price_change'] = 'true';
        $ps['label'] = 'Onchain prices of the ' . strtolower($label) . ' holdings';
        $ms = CoinGecko::sTokensMulti($mints);
        $ms['params'] = [];
        $ms['ttl'] = 600;
        $ms['label'] = 'Token names and images';
        $r = $ctx->cg->batch(['px' => $ps, 'meta' => $ms]);
        if (!$r['px']['ok']) {
            $ctx->end($s, 'error', 'Prices unavailable: ' . $r['px']['error']);
            return ['ok' => false, 'error' => 'CoinGecko did not return prices for the demo holdings: ' . $r['px']['error']];
        }
        $pc = $r['px']['call'];
        $meta = [];
        if ($r['meta']['ok']) {
            foreach ((array) dig($r['meta']['json'], 'data', []) as $t) {
                $a = isset($t['attributes']) ? $t['attributes'] : [];
                if (!empty($a['address'])) {
                    $meta[$a['address']] = $a;
                }
            }
        }
        $H = [];
        $unrealized = 0.0;
        $resEv = [];
        foreach ($rows as $mint => $x) {
            $m = isset($meta[$mint]) ? $meta[$mint] : [];
            $sym = $x['symbol'] !== '' ? $x['symbol'] : (isset($m['symbol']) ? strtoupper(self::clean((string) $m['symbol'])) : short_addr($mint));
            if ($mint === Solana::WSOL) {
                $sym = 'SOL';
            }
            $price = num(dig($r['px']['json'], 'data.attributes.token_prices.' . $mint));
            $value = $price !== null ? $x['amount'] * $price : null;
            if ($value === null || $value < self::DUST_USD) {
                $dust++;
                continue;
            }
            $chg = num(dig($r['px']['json'], 'data.attributes.h24_price_change_percentage.' . $mint));
            $cid = $mint === Solana::WSOL ? 'solana' : (CoinIndex::coin($mint, $ctx) ?: (!empty($m['coingecko_coin_id']) ? $m['coingecko_coin_id'] : null));
            $eAmt = $L->add($src, $sym . ' amount held', $x['amount'], 'amount', $x['i'] . '.amount');
            $ePx = $L->add($pc, $sym . ' price', $price, 'usd', 'data.attributes.token_prices.' . $mint);
            $h = [
                'mint' => $mint, 'native' => false, 'symbol' => $sym, 'q' => Token::stripNums($sym),
                'name' => $mint === Solana::WSOL ? 'Solana' : self::clean(isset($m['name']) ? (string) $m['name'] : $sym),
                'image' => isset($m['image_url']) && strpos((string) $m['image_url'], 'missing') === false ? $m['image_url'] : null, 'coin_id' => $cid,
                'amount' => $x['amount'], 'price' => $price, 'value' => $value, 'chg24' => $chg,
                'stable' => in_array($cid, Wallet::STABLE_IDS, true) || in_array($sym, Wallet::STABLE_SYMS, true),
                'e_amount' => $eAmt, 'e_price' => $ePx,
                'e_value' => $L->derive('Value of ' . $sym, round($value, 2), 'usd_c', 'Amount held times the CoinGecko onchain price', [$eAmt, $ePx]),
                'e_chg' => $L->add($pc, $sym . ' 24h change', $chg, 'pct', 'data.attributes.h24_price_change_percentage.' . $mint),
                'res' => null, 'e_res' => null, 'vs_cost' => null, 'e_vs_cost' => null,
            ];
            if ($x['cost'] !== null && $x['cost'] >= 0) {
                $eCost = $L->add($src, $sym . ' cost basis', round($x['cost'], 2), 'usd_c', $x['i'] . '.cost_usd');
                $h['res'] = $value - $x['cost'];
                $h['e_res'] = $L->derive($sym . ' unrealized result', round($h['res'], 2), 'usd_c', 'Position value minus its cost basis', [$h['e_value'], $eCost]);
                $unrealized += $h['res'];
                $resEv[] = $h['e_res'];
                if ($x['cost'] > 0) {
                    $h['vs_cost'] = round(($value / $x['cost'] - 1) * 100, 2);
                    $h['e_vs_cost'] = $L->derive($sym . ' value against its cost', $h['vs_cost'], 'pct', 'Position value divided by its cost basis, minus 1', [$h['e_value'], $eCost]);
                }
            }
            $H[] = $h;
        }
        $f = [];
        if ($resEv) {
            $f['unrealized'] = $L->derive('Unrealized result on current holdings', round($unrealized, 2), 'usd_c', 'Sum of position value minus cost basis over holdings with a recorded cost', $resEv);
        }
        if ($realized !== null) {
            $rs = $L->addSource('Practice account realized result', '/account', ['realized_usd' => $realized]);
            $f['realized'] = $L->add($rs, 'Realized result', round($realized, 2), 'usd_c', 'realized_usd');
        }
        $ctx->end($s, 'ok', count($H) . ' priced holding(s), ' . $dust . ' under 1 USD or unpriced');
        return ['ok' => true, 'mode' => 'demo', 'name' => $label, 'address' => null, 'holdings' => $H, 'dust' => $dust, 'dust_src' => ['call' => $src, 'path' => '[*].amount'], 'call' => $pc, 'f' => $f];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $wallet = $d['mode'] === 'wallet';
        $who = $wallet ? 'This wallet' : 'The ' . strtolower($d['name']);
        $notes = [];
        foreach (['fail', 'warn'] as $st) {
            foreach ($T['checks'] as $c) {
                if ($c['status'] === $st) {
                    $notes[] = $c;
                }
            }
        }
        $n = count($notes);
        $p = [];
        $topics = [];
        foreach ($notes as $c) {
            $topics[] = isset(self::TOPICS[$c['key']]) ? self::TOPICS[$c['key']] : label_lc($c['label']);
        }
        $p[] = $n ? '**' . ucfirst(self::word($n)) . ' coach note' . ($n === 1 ? '' : 's') . ' to look at today:** ' . Token::listJoin($topics) . '.' : '**Nothing needs attention today.**';
        $move = isset($f['chg']) ? ' moved ' . $L->t($f['chg']) . ' (' . $L->t($f['chg_usd']) . ') over 24h at current balances' : '';
        if (!empty($d['partial'])) {
            $p[] = 'CoinGecko values this wallet at ' . $L->t($f['total']) . '; the ' . $L->t($f['n_read']) . ' largest balances read here hold ' . $L->t($f['covered']) . ($move ? ' and' . $move : '') . '.';
        } else {
            $p[] = $who . ' is worth ' . $L->t($f['total']) . ($move ? ' and' . $move : '') . '.';
        }
        $lg = $d['largest'];
        $big = $d['largest_ns'] ?: $lg;
        $p[] = 'The largest ' . ($d['largest_ns'] && $lg['stable'] ? 'non-stable ' : '') . 'position is **' . $big['q'] . '** at ' . $L->t($big['e_share']) . ' of value, and ' . ((float) $L->v($f['stable_share']) > 0 ? 'stablecoins are ' . $L->t($f['stable_share']) . '.' : 'there is no stablecoin.');
        $res = [];
        if (isset($f['unrealized']) && $L->has($f['unrealized'])) {
            $res[] = 'unrealized result ' . $L->t($f['unrealized']);
        }
        if (isset($f['realized']) && $L->has($f['realized'])) {
            $res[] = 'realized result ' . $L->t($f['realized']);
        }
        if ($res) {
            $p[] = ucfirst(implode(', ', $res)) . '.';
        }

        $sections = [];
        $b = [];
        if (!empty($d['partial'])) {
            $b[] = '- Value: ' . $L->t($f['total']) . ' for the whole wallet, by CoinGecko\'s count.';
            $b[] = '- Coverage: the wallet has ' . $L->t($f['n_all']) . ' token balances; this brief reads the ' . $L->t($f['n_read']) . ' largest, with ' . $L->t($f['positions']) . ' worth at least ⟦$1⟧ for ' . $L->t($f['covered']) . (isset($f['chg']) ? '; those moved ' . $L->t($f['chg']) . ' over 24h, or ' . $L->t($f['chg_usd']) . ', from ' . $L->t($f['prev']) . '.' : '.') . ' Shares are of the whole wallet; the stablecoin share counts only the balances read.';
        } else {
            $b[] = '- Value: ' . $L->t($f['total']) . ' across ' . $L->t($f['positions']) . ' position' . ((int) $L->v($f['positions']) === 1 ? '' : 's') . ' worth at least ⟦$1⟧' . (isset($f['chg']) ? '; ' . $L->t($f['chg']) . ' over 24h, or ' . $L->t($f['chg_usd']) . ', from ' . $L->t($f['prev']) . '.' : '.');
        }
        $b[] = '- Largest position: **' . $lg['q'] . '**, ' . $L->t($lg['e_value']) . ' or ' . $L->t($lg['e_share']) . ' of value' . ($lg['stable'] ? ' (a stablecoin)' : '') . '.';
        if ($lg['stable'] && $d['largest_ns']) {
            $b[] = '- Largest non-stable position: **' . $d['largest_ns']['q'] . '**, ' . $L->t($d['largest_ns']['e_value']) . ' or ' . $L->t($d['largest_ns']['e_share']) . '.';
        }
        $b[] = (float) $L->v($f['stable_share']) > 0 ? '- Stablecoins: ' . $L->t($f['stable_share']) . ' of value.' : '- Stablecoins: none.';
        if ($d['best']) {
            $b[] = '- Best over 24h: **' . $d['best']['q'] . '** ' . $L->t($d['best']['e_chg']) . ($d['worst'] ? '; worst: **' . $d['worst']['q'] . '** ' . $L->t($d['worst']['e_chg']) . '.' : '.');
        }
        if (isset($f['unrealized']) && $L->has($f['unrealized'])) {
            $b[] = '- Unrealized result on what is held now: ' . $L->t($f['unrealized']) . ($wallet ? ', from CoinGecko\'s wallet PnL.' : ', value minus recorded cost.');
        }
        if (isset($f['realized']) && $L->has($f['realized'])) {
            $b[] = '- Realized result to date: ' . $L->t($f['realized']) . '.';
        }
        if (!isset($f['unrealized']) && !isset($f['realized'])) {
            $b[] = '- Results: ' . ($wallet ? 'CoinGecko has no trade history for this wallet, so results are not known.' : 'no cost is recorded, so results are not known.');
        }
        if ((int) $L->v($f['dust'])) {
            $b[] = '- Left out: ' . $L->t($f['dust']) . ' balance' . ((int) $L->v($f['dust']) === 1 ? '' : 's') . ' under ⟦$1⟧ or without a price.';
        }
        $sections[] = ['title' => 'Today\'s brief', 'md' => implode("\n", $b)];

        $hl = [];
        foreach ($d['headlines'] as $h) {
            $hl[] = '- **' . $h['q'] . '**: ⟪' . str_replace(['⟪', '⟫'], '', $h['title']) . '⟫ (' . Token::stripNums($h['source']) . ', ' . $L->t($h['e_age']) . ' ago).';
        }
        if ($hl) {
            $hl[] = '- Headlines are quoted as published; they are context, not evidence.';
        } elseif ($d['news_for']) {
            $hl[] = '- No CoinGecko headline from the last week mentions ' . Token::listJoin(array_map(function ($q) {
                return '**' . $q . '**';
            }, $d['news_for'])) . '.';
        } else {
            $hl[] = '- None of the largest holdings has a CoinGecko coin page, so there is no news feed to read.';
        }
        $sections[] = ['title' => 'Headlines on your largest holdings', 'md' => implode("\n", $hl)];

        $sections[] = ['title' => 'How to read this brief', 'md' => implode("\n", [
            $wallet
                ? '- Balances, prices, 24h changes and results come from CoinGecko\'s wallet balances and wallet PnL for Solana.'
                : '- Amounts and costs come from the ' . strtolower($d['name']) . '; prices and 24h changes come from CoinGecko onchain prices.',
            '- The 24h change values today\'s balances at yesterday\'s prices, so deposits and withdrawals do not count as gains or losses.',
            '- The notes below are prompts to think about, not trade instructions. Proofhound never moves funds.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $d = isset($rep['data']) ? $rep['data'] : [];
        if (empty($d['alert'])) {
            return null;
        }
        $a = $d['alert'];
        $line = 'Portfolio coach, ' . $a['name'] . ': ' . $a['total'] . (!empty($a['chg']) ? ', ' . $a['chg'] . ' over 24h' : '') . '.';
        $note = null;
        foreach (['fail', 'warn'] as $st) {
            foreach (isset($rep['checks']) ? (array) $rep['checks'] : [] as $c) {
                if (isset($c['status']) && $c['status'] === $st) {
                    $note = $c;
                    break 2;
                }
            }
        }
        if (!$note) {
            return $line . ' No coach note needs attention.';
        }
        $txt = Markdown::plain((string) $note['detail']);
        if (preg_match('/^(.+?[.!?])(?:\s|$)/u', $txt, $m)) {
            $txt = $m[1];
        }
        if (preg_match('/^[A-Z][a-z]/', $txt)) {
            $txt = lcfirst($txt);
        }
        return $line . ' Top note, ' . (isset(self::TOPICS[$note['key']]) ? self::TOPICS[$note['key']] : strtolower($note['label'])) . ': ' . $txt;
    }

    private static function word(int $n): string
    {
        return isset(self::WORDS[$n]) ? self::WORDS[$n] : 'several';
    }

    private static function pf(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1), '0'), '.');
    }

    // Third-party text: no control or bidi characters, no em or en dashes, no quote brackets.
    private static function clean(string $s): string
    {
        $s = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $s);
        $s = str_replace(["\u{2014}", "\u{2013}", '⟪', '⟫', '⟦', '⟧'], [', ', '-', '', '', '', ''], (string) $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }
}
