<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Resolver;
use Proofhound\Risk;

// Price swings: how far a Solana token's price moves from one day to the next, measured on
// CoinGecko's daily candles for the token, and how its moves line up with SOL and Bitcoin
// (CoinGecko's daily price history for both). Only complete UTC days are measured. The figures
// are history, not a forecast: they say how bumpy the ride has been, in dollars on a fixed position.
class Swings
{
    const DAYS = 120;
    // Daily volatility, in percent, at or above which the check needs caution, and fails.
    const VOL_WARN = 5.0;
    const VOL_FAIL = 10.0;
    // Deepest fall from a high, in percent, at or above which the check needs caution, and fails.
    const DD_WARN = 40.0;
    const DD_FAIL = 75.0;
    // A day that moved more than this, in percent, counts as a big day.
    const BIG = 10.0;
    // Days of history the measures need before they are judged.
    const MIN_DAYS = 30;
    // Daily returns the comparison with SOL and Bitcoin needs.
    const MIN_PAIRS = 20;
    // The example position, in US dollars.
    const POS = 1000;
    const ROWS = 6;

    public static function meta(): array
    {
        return [
            'kind' => 'swings',
            'label' => 'Price swings',
            'cmd' => 'swings',
            'emoji' => "\u{1F3A2}",
            'mcp' => 'price_swings',
            'needs' => 'token',
            'optional' => false,
            'match' => '/\b(?:price swings?|how volatile|volatility|how (?:risky|wild) is (?:the |its )?price|worst day|correlat\w*|moves? with sol|position siz\w*|how much (?:could|can|might) i lose)\b/',
            'plan' => 'Plan: read the token\'s daily candles on CoinGecko with the daily price history of SOL and Bitcoin, then measure its daily moves, its worst days and how closely it follows SOL and Bitcoin.',
            'blurb' => 'How much a token\'s price moves on a normal day and on a bad day, in dollars on a 1,000 dollar position, and how closely it follows SOL and Bitcoin.',
            'every' => null,
            'example' => 'WIF',
        ];
    }

    public static function title(array $T): string
    {
        $sym = isset($T['subject']['symbol']) ? (string) $T['subject']['symbol'] : '';
        return 'Price swings, ' . ($sym !== '' ? $sym . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();
        $today = $now - $now % 86400;

        // The token: a mint, or a ticker resolved the same way the rest of Proofhound does.
        $mint = !empty($opt['mint']) && is_sol_address((string) $opt['mint']) ? (string) $opt['mint'] : null;
        $sym = '';
        $note = null;
        if ($mint === null) {
            $q = trim(preg_replace('/^\$/', '', trim((string) (isset($opt['arg']) ? $opt['arg'] : ''))));
            if ($q === '') {
                return ['ok' => false, 'error' => 'Name a Solana token, by ticker or mint address, for example WIF.'];
            }
            if (is_sol_address($q)) {
                $mint = $q;
            } else {
                $s = $ctx->begin('fetch', 'Finding the Solana mint for ' . strtoupper(mb_substr($q, 0, 30)));
                $t = Resolver::resolveTerm($q, $ctx);
                if ($t['type'] === 'choose' && !empty($t['options'])) {
                    $mint = $t['options'][0]['mint'];
                    $sym = (string) $t['options'][0]['symbol'];
                    $note = 'Several Solana tokens use the ticker ' . strtoupper($q) . '. This measures the first match, ranked by CoinGecko listing and liquidity; give the mint to pick another.';
                } elseif ($t['type'] === 'token') {
                    $mint = $t['mint'];
                    $sym = isset($t['symbol']) ? (string) $t['symbol'] : '';
                }
                if ($mint === null) {
                    $ctx->end($s, 'error', 'No Solana token matches');
                    return ['ok' => false, 'error' => isset($t['note']) ? $t['note'] : 'No Solana token matches ' . $q . '. Try the mint address.'];
                }
                $ctx->end($s, 'ok', ($sym !== '' ? strtoupper($sym) . ', ' : '') . 'mint ' . short_addr($mint));
            }
        }

        $s = $ctx->begin('fetch', 'Reading daily candles for the token and the price history of SOL and Bitcoin from CoinGecko');
        $mc = function ($id, $name) {
            return ['path' => '/coins/' . $id . '/market_chart', 'params' => ['vs_currency' => 'usd', 'days' => self::DAYS, 'interval' => 'daily'], 'ttl' => 1800, 'label' => $name . ' daily price history, ' . self::DAYS . ' days', 'docs' => 'coins-id-market-chart'];
        };
        $r = $ctx->cg->batch([
            'day' => ['label' => 'Token daily candles, ' . self::DAYS . ' days'] + CoinGecko::sOhlcv($mint, 'day', 1, self::DAYS + 1),
            'token' => CoinGecko::sToken($mint),
            'sol' => $mc('solana', 'SOL'),
            'btc' => $mc('bitcoin', 'Bitcoin'),
        ]);
        if (!$r['day']['ok']) {
            $ctx->end($s, 'error', 'No candles: ' . $r['day']['error']);
            return ['ok' => false, 'error' => $r['day']['status'] === 404 ? 'CoinGecko has no price history for this address. It may be a wallet rather than a token mint, or a token that does not trade on a Solana DEX.' : 'CoinGecko did not return the daily candles: ' . $r['day']['error']];
        }
        $dc = $r['day']['call'];
        $list = (array) dig($r['day']['json'], 'data.attributes.ohlcv_list', []);
        // Oldest first, complete UTC days only; the index into CoinGecko's list (newest first) is kept for citations.
        $days = [];
        foreach ($list as $i => $c) {
            if (!is_array($c) || count($c) < 5 || num($c[4]) === null || (float) $c[4] <= 0) {
                continue;
            }
            $days[] = ['ts' => (int) $c[0], 'close' => (float) $c[4], 'i' => $i, 'done' => (int) $c[0] < $today];
        }
        usort($days, function ($a, $b) {
            return $a['ts'] <=> $b['ts'];
        });
        $full = array_values(array_filter($days, function ($d) {
            return $d['done'];
        }));
        $answered = 0;
        foreach ($r as $x) {
            $answered += $x['ok'] ? 1 : 0;
        }
        $ctx->end($s, 'ok', count($full) . ' complete days of candles; ' . $answered . ' of ' . count($r) . ' CoinGecko endpoints answered');

        $ta = $r['token']['ok'] ? (array) dig($r['token']['json'], 'data.attributes', []) : [];
        $symbol = ltrim(strtoupper(trim((string) (!empty($ta['symbol']) ? $ta['symbol'] : $sym))), '$');
        $symbol = $symbol !== '' ? mb_substr($symbol, 0, 20) : short_addr($mint);
        $name = !empty($ta['name']) ? (string) $ta['name'] : $symbol;
        $image = isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null;
        $f['price'] = $L->add($r['token']['call'], 'Price', num(isset($ta['price_usd']) ? $ta['price_usd'] : null), 'usd', 'data.attributes.price_usd');

        $s = $ctx->begin('analyze', 'Measuring daily moves, the worst days and the link with SOL and Bitcoin');
        $opts = ['call' => $dc, 'path' => 'data.attributes.ohlcv_list'];
        $n = count($full);
        $f['days'] = $L->derive('Complete days of price history', $n, 'count', 'Daily candles from CoinGecko for days that have ended (UTC)', [], $opts);

        // Daily returns of the token.
        $rets = [];
        for ($k = 1; $k < $n; $k++) {
            $rets[] = ['ts' => $full[$k]['ts'], 'r' => $full[$k]['close'] / $full[$k - 1]['close'] - 1, 'i' => $full[$k]['i'], 'close' => $full[$k]['close']];
        }
        $m = count($rets);
        $rv = array_column($rets, 'r');
        $big = [];
        if ($m >= 2) {
            $f['vol'] = $L->derive('Daily volatility', round(self::sd($rv) * 100, 2), 'pct_abs', 'Sample standard deviation of daily returns (close divided by the previous close, minus 1) over complete days', [$f['days']], $opts);
            $abs = array_map('abs', $rv);
            $f['typical'] = $L->derive('Typical daily move, up or down', round(array_sum($abs) / $m * 100, 2), 'pct_abs', 'Average size of the daily return, ignoring its direction', [$f['days']], $opts);
            $lo = 0;
            $hi = 0;
            foreach ($rets as $k => $x) {
                if ($x['r'] < $rets[$lo]['r']) {
                    $lo = $k;
                }
                if ($x['r'] > $rets[$hi]['r']) {
                    $hi = $k;
                }
            }
            $dayOpt = function ($x) {
                return ['display' => gmdate('M j', $x['ts'])];
            };
            $f['worst'] = $L->derive('Worst day', round($rets[$lo]['r'] * 100, 2), 'pct', 'Lowest daily return in the window', [$f['days']], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[' . $rets[$lo]['i'] . '].4']);
            $f['worst_at'] = $L->add($dc, 'Day of the worst move', $rets[$lo]['ts'], 'time', 'data.attributes.ohlcv_list[' . $rets[$lo]['i'] . '].0', $dayOpt($rets[$lo]));
            $f['best'] = $L->derive('Best day', round($rets[$hi]['r'] * 100, 2), 'pct', 'Highest daily return in the window', [$f['days']], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[' . $rets[$hi]['i'] . '].4']);
            $f['best_at'] = $L->add($dc, 'Day of the best move', $rets[$hi]['ts'], 'time', 'data.attributes.ohlcv_list[' . $rets[$hi]['i'] . '].0', $dayOpt($rets[$hi]));
            $sorted = $rv;
            sort($sorted);
            $q = $sorted[(int) floor(0.05 * ($m - 1))];
            $f['var'] = $L->derive('Loss on a bad day (one day in twenty)', round($q * 100, 2), 'pct', 'Fifth percentile of daily returns, nearest rank on the lower side', [$f['days']], $opts);
            $f['typ_usd'] = $L->derive('Typical daily move of a ' . number_format(self::POS) . ' dollar position', round(self::POS * $L->v($f['typical']) / 100, 2), 'usd', 'Position size times the typical daily move', [$f['typical']]);
            if ($q < 0) {
                $f['var_usd'] = $L->derive('Loss of a ' . number_format(self::POS) . ' dollar position on a bad day', round(self::POS * -$q, 2), 'usd', 'Position size times the bad-day loss', [$f['var']]);
            }
            foreach ($rets as $x) {
                if (abs($x['r']) * 100 > self::BIG) {
                    $big[] = $x;
                }
            }
            $f['big'] = $L->derive('Days that moved more than ' . self::BIG . '%', count($big), 'count', 'Count of complete days whose return was above the line in either direction', [$f['days']], $opts);
        }
        // Deepest fall from a running high, on complete days.
        if ($n >= 2) {
            $peak = 0.0;
            $dd = 0.0;
            foreach ($full as $d) {
                $peak = max($peak, $d['close']);
                $dd = min($dd, $d['close'] / $peak - 1);
            }
            $f['dd'] = $L->derive('Deepest fall from a high', round(-$dd * 100, 2), 'pct_abs', 'Largest drop of a daily close below the highest close before it', [$f['days']], $opts);
        }

        // SOL and Bitcoin, day by day. A CoinGecko point at midnight UTC is the price at the end of the day before.
        $cmp = [];
        foreach (['sol' => 'SOL', 'btc' => 'Bitcoin'] as $k => $label) {
            if (!$r[$k]['ok']) {
                continue;
            }
            $map = [];
            foreach ((array) dig($r[$k]['json'], 'prices', []) as $pt) {
                if (!is_array($pt) || count($pt) < 2 || num($pt[1]) === null) {
                    continue;
                }
                $ts = (int) floor($pt[0] / 1000);
                if ($ts % 86400 < 3600) {
                    $map[($ts - $ts % 86400) - 86400] = (float) $pt[1];
                }
            }
            $a = [];
            $b = [];
            for ($j = 1; $j < $n; $j++) {
                $t0 = $full[$j - 1]['ts'];
                $t1 = $full[$j]['ts'];
                if ($t1 - $t0 === 86400 && isset($map[$t0], $map[$t1]) && $map[$t0] > 0) {
                    $a[] = $full[$j]['close'] / $full[$j - 1]['close'] - 1;
                    $b[] = $map[$t1] / $map[$t0] - 1;
                }
            }
            $pairs = count($a);
            $x = ['label' => $label, 'call' => $r[$k]['call'], 'pairs' => $pairs, 'e_corr' => null, 'e_beta' => null, 'e_vol' => null, 'e_ratio' => null, 'corr' => null, 'beta' => null];
            $o = ['call' => $r[$k]['call'], 'path' => 'prices'];
            $L->prefix = $label . ': ';
            $x['e_pairs'] = $L->derive('days compared with the token', $pairs, 'count', 'Complete days with a close for both the token and ' . $label, [$f['days']], $o);
            if ($pairs >= self::MIN_PAIRS) {
                $sa = self::sd($a);
                $sb = self::sd($b);
                $cov = self::cov($a, $b);
                if ($sa > 0 && $sb > 0) {
                    $x['corr'] = $cov / ($sa * $sb);
                    $x['beta'] = $cov / ($sb * $sb);
                    $x['e_vol'] = $L->derive('daily volatility', round($sb * 100, 2), 'pct_abs', 'Sample standard deviation of ' . $label . '\'s daily returns over the days compared', [$x['e_pairs']], $o);
                    $x['e_corr'] = $L->derive('correlation of daily moves with the token', round($x['corr'], 2), 'amount', 'Pearson correlation of the token\'s and ' . $label . '\'s daily returns over the days compared; 1 means they always move together, 0 means unrelated', [$x['e_pairs']], $o + ['display' => ($x['corr'] < 0 ? Format::MINUS : '') . number_format(abs($x['corr']), 2)]);
                    $x['e_beta'] = $L->derive('token\'s typical move when it moves 1%', round(abs($x['beta']), 2), 'pct_abs', 'Beta: covariance of the two daily returns divided by the variance of ' . $label . '\'s, read as percent per one percent', [$x['e_pairs']], $o);
                    $tv = $sa * 100;
                    $x['e_tvol'] = $L->derive('token\'s daily volatility over the same days', round($tv, 2), 'pct_abs', 'Sample standard deviation of the token\'s daily returns over the days compared', [$x['e_pairs']], $o);
                    $x['e_ratio'] = $L->derive('how many times the token swings as much', round($sa / $sb, 2), 'ratio', 'Token\'s daily volatility divided by ' . $label . '\'s, over the days compared', [$x['e_tvol'], $x['e_vol']]);
                }
            }
            $L->prefix = '';
            $cmp[$k] = $x;
        }
        $ctx->end($s, 'ok', $m . ' daily returns measured' . (isset($cmp['sol']) ? '; ' . $cmp['sol']['pairs'] . ' days compared with SOL' : ''));

        // Checks.
        $checks = [];
        $short = $n < self::MIN_DAYS;
        $shortNote = 'There are only ' . $L->t($f['days']) . ' complete days of price history, and these measures need ⟦' . self::MIN_DAYS . '⟧ days or more, so they are shown but not judged.';
        if (isset($f['vol'])) {
            $v = $L->v($f['vol']);
            $st = $short ? 'unknown' : ($v >= self::VOL_FAIL ? 'fail' : ($v >= self::VOL_WARN ? 'warn' : 'pass'));
            $checks[] = Risk::check('swings_vol', 'How much the price swings', $st, 'The daily volatility is ' . $L->t($f['vol']) . '. ' . ($short ? $shortNote : ($st === 'pass' ? 'That is below the caution line of ⟦' . self::VOL_WARN . '%⟧.' : 'Caution starts at ⟦' . self::VOL_WARN . '%⟧ and the check fails at ⟦' . self::VOL_FAIL . '%⟧.')), [$f['vol'], $f['days']]);
        } else {
            $checks[] = Risk::check('swings_vol', 'How much the price swings', 'unknown', 'There is not enough daily price history to measure the swings yet.', [$f['days']]);
        }
        if (isset($f['dd'])) {
            $v = $L->v($f['dd']);
            $st = $short ? 'unknown' : ($v >= self::DD_FAIL ? 'fail' : ($v >= self::DD_WARN ? 'warn' : 'pass'));
            $checks[] = Risk::check('swings_drop', 'Deepest fall from a high', $st, 'At its worst, the price stood ' . $L->t($f['dd']) . ' below an earlier high. ' . ($short ? $shortNote : ($st === 'pass' ? 'That is below the caution line of ⟦' . self::DD_WARN . '%⟧.' : 'Caution starts at ⟦' . self::DD_WARN . '%⟧ and the check fails at ⟦' . self::DD_FAIL . '%⟧.')), [$f['dd'], $f['days']]);
        }

        // Charts and tables.
        $closes = [];
        foreach ($days as $d) {
            $closes[] = [$d['ts'], $d['close']];
        }
        $retPts = [];
        foreach ($rets as $x) {
            $retPts[] = [$x['ts'], round($x['r'] * 100, 3)];
        }
        $charts = [
            ['title' => 'Daily close', 'sub' => 'CoinGecko daily candles for the token; the last point is today so far.', 'call' => $dc, 'points' => $closes, 'label' => 'Close', 'date' => 'M j'],
            ['title' => 'Daily moves', 'sub' => 'Each complete day\'s close against the day before.', 'call' => $dc, 'points' => $retPts, 'label' => 'Move', 'kind' => 'pct', 'date' => 'M j'],
        ];
        $tables = [];
        if ($rets) {
            $byAbs = $rets;
            usort($byAbs, function ($a, $b) {
                return abs($b['r']) <=> abs($a['r']);
            });
            $rows = [];
            foreach (array_slice($byAbs, 0, self::ROWS) as $x) {
                $L->prefix = $symbol . ': ';
                $eM = $L->derive('move on ' . gmdate('M j', $x['ts']), round($x['r'] * 100, 2), 'pct', 'Close divided by the previous close, minus 1', [], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[' . $x['i'] . '].4']);
                $eC = $L->add($dc, 'close on ' . gmdate('M j', $x['ts']), $x['close'], 'usd', 'data.attributes.ohlcv_list[' . $x['i'] . '].4');
                $L->prefix = '';
                $rows[] = [['t' => gmdate('M j, Y', $x['ts']), 'sub' => $x['r'] < 0 ? 'Down day' : 'Up day'], ['e' => $eC], ['chg' => $x['r'] * 100, 'e' => $eM]];
            }
            $tables[] = ['title' => 'Biggest daily moves', 'sub' => 'Complete UTC days, largest move first.', 'call' => $dc, 'cols' => ['Day', ['t' => 'Close', 'num' => true], ['t' => 'Move', 'num' => true]], 'rows' => $rows];
        }
        $crow = [];
        foreach ($cmp as $x) {
            if ($x['e_corr']) {
                $crow[] = [['t' => $x['label'], 'sub' => $x['label'] === 'SOL' ? 'Solana\'s own coin' : 'The largest coin'], ['e' => $x['e_corr']], ['e' => $x['e_beta']], ['e' => $x['e_vol']], ['e' => $x['e_ratio']]];
            }
        }
        if ($crow) {
            $tables[] = ['title' => 'Against SOL and Bitcoin', 'sub' => 'Daily moves over the same complete days. Correlation runs from minus one to one; one means they always move together.', 'cols' => ['Coin', ['t' => 'Correlation', 'num' => true], ['t' => 'Token move per 1% move', 'num' => true], ['t' => 'Its daily volatility', 'num' => true], ['t' => 'Token swings, times', 'num' => true]], 'rows' => $crow];
        }

        $data = [
            'at' => $now,
            'mint' => $mint,
            'note' => $note,
            'short' => $short,
            'returns' => $m,
            'big_days' => count($big),
            'cmp' => $cmp,
            'tables' => $tables,
            'charts' => $charts,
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
        $pos = '⟦$' . number_format(self::POS) . '⟧';
        $p = [];
        if (!$L->has($g('vol'))) {
            $nd = (int) $L->v($g('days'));
            $words = ['no complete day', 'only one complete day', 'only two complete days', 'only three complete days'];
            $p[] = $sym . ' has ' . (isset($words[$nd]) ? $words[$nd] : 'only ' . $L->t($g('days')) . ' complete days') . ' of price history on CoinGecko, too few to measure how its price swings.';
            if ($d['note']) {
                $p[] = $d['note'];
            }
            return ['summary' => implode(' ', $p), 'sections' => []];
        }
        $p[] = 'Over the last ' . $L->t($g('days')) . ' complete days, **' . $sym . ' moved about ' . $L->t($g('typical')) . ' on a typical day**, up or down.';
        $bad = $L->has($g('var_usd')) ? '; on a bad day, one day in twenty, it lost more than ' . $L->t($g('var_usd')) : '';
        $p[] = 'For a ' . $pos . ' position that is a swing of about ' . $L->t($g('typ_usd')) . $bad . '.';
        $p[] = 'The worst day was ' . $L->t($g('worst')) . ' on ' . $L->t($g('worst_at')) . ' and the best ' . $L->t($g('best')) . ' on ' . $L->t($g('best_at')) . '.';
        $sol = isset($d['cmp']['sol']) ? $d['cmp']['sol'] : null;
        if ($sol && $sol['e_corr']) {
            $p[] = 'It swings ' . $L->t($sol['e_ratio']) . ' as much as SOL, and its daily moves ' . self::link($sol['corr'], 'SOL') . ' (correlation ' . $L->t($sol['e_corr']) . ').';
        }
        if ($d['short']) {
            $p[] = 'The history is short, so read these figures as a first impression.';
        }
        if ($d['note']) {
            $p[] = $d['note'];
        }

        $sections = [];
        $lines = [];
        $lines[] = '- Daily volatility: ' . $L->t($g('vol')) . '. On roughly two days in three, the move stays within that distance.';
        if ($L->has($g('var'))) {
            $lines[] = '- Bad day, one in twenty: ' . $L->t($g('var')) . ' or worse.';
        }
        if ($L->has($g('big'))) {
            $lines[] = '- Days that moved more than ⟦' . self::BIG . '%⟧: ' . $L->t($g('big')) . ' in the window.';
        }
        if ($L->has($g('dd'))) {
            $lines[] = '- Deepest fall from a high: ' . $L->t($g('dd')) . '. Someone who bought at that high was this far down at the worst point.';
        }
        $sections[] = ['title' => 'How bumpy the ride has been', 'md' => implode("\n", $lines)];
        $lines = [];
        foreach ($d['cmp'] as $x) {
            if (!$x['e_corr']) {
                $lines[] = '- ' . $x['label'] . ': only ' . $L->t($x['e_pairs']) . ' days to compare, fewer than the ⟦' . self::MIN_PAIRS . '⟧ the comparison needs.';
                continue;
            }
            $dir = $x['beta'] < 0 ? 'in the opposite direction' : 'the same way';
            $lines[] = '- ' . $x['label'] . ': the token\'s daily moves ' . self::link($x['corr'], $x['label']) . ', with a correlation of ' . $L->t($x['e_corr']) . '. When ' . $x['label'] . ' moved ⟦1%⟧, ' . $sym . ' tended to move about ' . $L->t($x['e_beta']) . ' ' . $dir . '. ' . $sym . ' swings ' . $L->t($x['e_ratio']) . ' as much as ' . $x['label'] . ', whose own daily volatility was ' . $L->t($x['e_vol']) . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Against SOL and Bitcoin', 'md' => implode("\n", $lines)];
        }
        $sections[] = ['title' => 'How to read price swings', 'md' => implode("\n", [
            '- These figures describe the past. A calm token can turn wild, and the next bad day can be worse than any in the window.',
            '- Daily volatility is how far the price usually moves in a day. Large coins often move a few percent a day; young tokens can move much more.',
            '- The bad-day loss is the loss the token went beyond on one day in twenty in this window. The dollar figures apply it to a ' . $pos . ' position.',
            '- Correlation shows whether the token moves when SOL or Bitcoin moves. A token with a high correlation and large swings tends to fall harder when the whole market falls.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    // ---------- Helpers ----------

    // How closely the token's daily moves follow another coin's, in words.
    private static function link(float $c, string $label): string
    {
        $who = $label . "'s";
        if ($c >= 0.7) {
            return 'closely follow ' . $who;
        }
        if ($c >= 0.4) {
            return 'partly follow ' . $who;
        }
        if ($c >= 0.2) {
            return 'loosely follow ' . $who;
        }
        if ($c > -0.2) {
            return 'hardly follow ' . $who;
        }
        return 'tend to go against ' . $who;
    }

    private static function sd(array $x): float
    {
        $n = count($x);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($x) / $n;
        $s = 0.0;
        foreach ($x as $v) {
            $s += ($v - $mean) * ($v - $mean);
        }
        return sqrt($s / ($n - 1));
    }

    private static function cov(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n < 2) {
            return 0.0;
        }
        $ma = array_sum($a) / $n;
        $mb = array_sum($b) / $n;
        $s = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $s += ($a[$i] - $ma) * ($b[$i] - $mb);
        }
        return $s / ($n - 1);
    }
}
