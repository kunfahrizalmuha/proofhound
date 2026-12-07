<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Resolver;
use Proofhound\Risk;

// Chart check: a plain reading of a Solana token's price chart. Reads CoinGecko's onchain
// daily and hourly candles and works out where the price sits against its twenty and fifty
// day averages, how fast it moved (RSI over fourteen days, Wilder's method), the nearest
// support and resistance from recent swing lows and highs, this week's trading against the
// weeks before, and the last day hour by hour. It describes the chart; it never says buy or sell.
class Chart
{
    const DAYS = 200;      // daily candles asked for
    const HOURS = 168;     // hourly candles asked for (seven days)
    const SHORT = 20;      // days in the short average
    const LONG = 50;       // days in the long average
    const RSI_N = 14;      // RSI period in days
    const RSI_HIGH = 70;   // RSI above this: it rose fast
    const RSI_LOW = 30;    // RSI below this: it fell fast
    const SWING = 2;       // candles on each side a swing low or high must beat
    const LOOKBACK = 90;   // days searched for swing lows and highs
    const NEAR = 3.0;      // percent: a price this close above support is near it
    const VOL_LOW = 0.5;   // this week's trading under half of the usual week: interest fading
    const DROP_24 = -10.0; // percent: a fall like this over the last day is flagged
    const MIN_DAYS = 8;    // fewer daily candles than this and there is no chart to read

    public static function meta(): array
    {
        return [
            'kind' => 'chart',
            'label' => 'Chart check',
            'cmd' => 'chart',
            'emoji' => "\u{1F56F}\u{FE0F}",
            'mcp' => 'chart_check',
            'needs' => 'token',
            'optional' => false,
            'match' => '/\b(?:chart check|chart (?:of|for)|(?:read|check) (?:the |its )?chart|technical analysis|technicals|rsi|moving averages?|support (?:and|&) resistance|support levels?|resistance levels?|trend check)\b/',
            'plan' => 'Plan: read the token\'s daily and hourly candles on CoinGecko, compare the price with its twenty and fifty day averages, measure how fast it moved (RSI), find the nearest support and resistance, and compare this week\'s trading with the weeks before.',
            'blurb' => 'A token\'s price chart in plain words: the trend against its averages, how fast it moved, the nearest floor and ceiling, and whether trading is growing or fading.',
            'every' => null,
            'example' => 'BONK',
        ];
    }

    public static function title(array $T): string
    {
        $sym = isset($T['subject']['symbol']) ? (string) $T['subject']['symbol'] : '';
        return 'Chart check, ' . ($sym !== '' ? $sym . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        // The token: a mint, or a ticker resolved the same way the rest of Proofhound does.
        $mint = !empty($opt['mint']) && is_sol_address((string) $opt['mint']) ? (string) $opt['mint'] : null;
        $sym = '';
        $note = null;
        if ($mint === null) {
            $q = trim(preg_replace('/^\$/', '', trim((string) (isset($opt['arg']) ? $opt['arg'] : ''))));
            if ($q === '') {
                return ['ok' => false, 'error' => 'Name a Solana token to read the chart of, by ticker or mint address, for example BONK.'];
            }
            if (is_sol_address($q)) {
                $mint = $q;
            } else {
                $s = $ctx->begin('fetch', 'Finding the Solana mint for ' . strtoupper(mb_substr($q, 0, 30)));
                $t = Resolver::resolveTerm($q, $ctx);
                if ($t['type'] === 'choose' && !empty($t['options'])) {
                    $mint = $t['options'][0]['mint'];
                    $sym = (string) $t['options'][0]['symbol'];
                    $note = 'Several Solana tokens use the ticker ' . strtoupper($q) . '. This reads the first match, ranked by CoinGecko listing and liquidity; give the mint to pick another.';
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

        $s = $ctx->begin('fetch', 'Reading the daily and hourly candles from CoinGecko');
        $r = $ctx->cg->batch([
            'token' => CoinGecko::sToken($mint),
            'day' => ['label' => 'Daily candles (OHLCV)'] + CoinGecko::sOhlcv($mint, 'day', 1, self::DAYS),
            'hour' => ['label' => 'Hourly candles (OHLCV), last seven days'] + CoinGecko::sOhlcv($mint, 'hour', 1, self::HOURS),
        ]);
        if (!$r['day']['ok']) {
            $ctx->end($s, 'error', 'No daily candles: ' . $r['day']['error']);
            return ['ok' => false, 'error' => $r['day']['status'] === 404 ? 'CoinGecko has no price history for this address. It may be a wallet rather than a token mint, or a token that does not trade on a Solana DEX.' : 'CoinGecko did not return the daily candles: ' . $r['day']['error']];
        }
        $dc = $r['day']['call'];
        $djson = (array) dig($r['day']['json'], 'data.attributes.ohlcv_list', []);
        $rows = [];
        foreach ($djson as $i => $row) {
            if (is_array($row) && count($row) >= 6 && is_numeric($row[4]) && (float) $row[4] > 0) {
                $rows[] = ['i' => $i, 'ts' => (int) $row[0], 'o' => (float) $row[1], 'h' => (float) $row[2], 'l' => (float) $row[3], 'c' => (float) $row[4], 'v' => (float) $row[5]];
            }
        }
        // CoinGecko lists the newest candle first; the reading below goes oldest first.
        usort($rows, function ($a, $b) {
            return $a['ts'] <=> $b['ts'];
        });
        $hrows = [];
        $hc = $r['hour']['ok'] ? $r['hour']['call'] : null;
        if ($hc) {
            foreach ((array) dig($r['hour']['json'], 'data.attributes.ohlcv_list', []) as $i => $row) {
                if (is_array($row) && count($row) >= 6 && is_numeric($row[4]) && (float) $row[4] > 0) {
                    $hrows[] = ['i' => $i, 'ts' => (int) $row[0], 'c' => (float) $row[4], 'v' => (float) $row[5]];
                }
            }
            usort($hrows, function ($a, $b) {
                return $a['ts'] <=> $b['ts'];
            });
        }
        $n = count($rows);
        $ctx->end($s, $n ? 'ok' : 'error', $n . ' daily and ' . count($hrows) . ' hourly candles');
        if (!$n) {
            return ['ok' => false, 'error' => 'CoinGecko returned no daily candles for this token yet. It may be too new or have no trading.'];
        }

        $ta = $r['token']['ok'] ? (array) dig($r['token']['json'], 'data.attributes', []) : [];
        $symbol = ltrim(strtoupper(trim((string) (!empty($ta['symbol']) ? $ta['symbol'] : $sym))), '$');
        $symbol = $symbol !== '' ? mb_substr($symbol, 0, 20) : short_addr($mint);
        $name = !empty($ta['name']) ? (string) $ta['name'] : $symbol;
        $image = isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null;

        $s = $ctx->begin('analyze', 'Reading the chart: averages, RSI, support, resistance and volume');
        $path = function ($row, $col) {
            return 'data.attributes.ohlcv_list[' . $row['i'] . '].' . $col;
        };
        $closes = array_column($rows, 'c');
        $last = $rows[$n - 1];
        $f['days'] = $L->derive('Days of price history', $n, 'count', 'Daily candles CoinGecko returned', [], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list']);
        $f['close'] = $L->add($dc, 'Latest price (close of today\'s daily candle)', $last['c'], 'usd', $path($last, 4), ['note' => 'Today\'s candle is still open, so its close is the latest traded price']);
        $closePath = ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[*].4'];

        // Moving averages, today's candle included.
        $sma = function ($len) use ($closes, $n) {
            return $n >= $len ? array_sum(array_slice($closes, $n - $len)) / $len : null;
        };
        $s20 = $sma(self::SHORT);
        $s50 = $sma(self::LONG);
        if ($s20 !== null) {
            $f['sma20'] = $L->derive('Twenty day average price', $s20, 'usd', 'Average of the last ' . self::SHORT . ' daily closes, today\'s candle included', [], $closePath);
            $f['vs20'] = $L->derive('Price against the twenty day average', round(($last['c'] / $s20 - 1) * 100, 2), 'pct', 'Latest price divided by the twenty day average, minus 1', [$f['close'], $f['sma20']]);
        }
        if ($s50 !== null) {
            $f['sma50'] = $L->derive('Fifty day average price', $s50, 'usd', 'Average of the last ' . self::LONG . ' daily closes, today\'s candle included', [], $closePath);
            $f['vs50'] = $L->derive('Price against the fifty day average', round(($last['c'] / $s50 - 1) * 100, 2), 'pct', 'Latest price divided by the fifty day average, minus 1', [$f['close'], $f['sma50']]);
        }

        // RSI over fourteen days, Wilder's smoothing.
        $rsi = null;
        if ($n > self::RSI_N) {
            $g = 0.0;
            $lo = 0.0;
            for ($i = 1; $i <= self::RSI_N; $i++) {
                $d = $closes[$i] - $closes[$i - 1];
                $g += max($d, 0);
                $lo += max(-$d, 0);
            }
            $ag = $g / self::RSI_N;
            $al = $lo / self::RSI_N;
            for ($i = self::RSI_N + 1; $i < $n; $i++) {
                $d = $closes[$i] - $closes[$i - 1];
                $ag = ($ag * (self::RSI_N - 1) + max($d, 0)) / self::RSI_N;
                $al = ($al * (self::RSI_N - 1) + max(-$d, 0)) / self::RSI_N;
            }
            $rsi = $al == 0.0 ? 100.0 : 100 - 100 / (1 + $ag / $al);
            $f['rsi'] = $L->derive('RSI over fourteen days', round($rsi, 1), 'count', 'Relative strength index: 100 minus 100 divided by (1 plus average gain over average loss), daily closes, Wilder smoothing over ' . self::RSI_N . ' days', [], $closePath + ['display' => number_format($rsi, 1)]);
        }

        // Support and resistance: swing lows and highs in the recent window, each lower (or higher)
        // than the candles on both sides of it. Support is the highest swing low under the price,
        // resistance the lowest swing high above it.
        $from = max(0, $n - self::LOOKBACK);
        $lows = [];
        $highs = [];
        for ($k = $from + self::SWING; $k < $n - self::SWING; $k++) {
            $isLow = true;
            $isHigh = true;
            for ($j = 1; $j <= self::SWING; $j++) {
                if ($rows[$k]['l'] >= $rows[$k - $j]['l'] || $rows[$k]['l'] >= $rows[$k + $j]['l']) {
                    $isLow = false;
                }
                if ($rows[$k]['h'] <= $rows[$k - $j]['h'] || $rows[$k]['h'] <= $rows[$k + $j]['h']) {
                    $isHigh = false;
                }
            }
            if ($isLow) {
                $lows[] = $k;
            }
            if ($isHigh) {
                $highs[] = $k;
            }
        }
        $sup = null;
        $res = null;
        foreach ($lows as $k) {
            if ($rows[$k]['l'] < $last['c'] && ($sup === null || $rows[$k]['l'] > $rows[$sup]['l'])) {
                $sup = $k;
            }
        }
        foreach ($highs as $k) {
            if ($rows[$k]['h'] > $last['c'] && ($res === null || $rows[$k]['h'] < $rows[$res]['h'])) {
                $res = $k;
            }
        }
        $method = 'A daily low (or high) lower (or higher) than the ' . self::SWING . ' candles on each side, within the last ' . self::LOOKBACK . ' days';
        $belowAll = $lows && $sup === null;
        if ($sup !== null) {
            $f['support'] = $L->add($dc, 'Support: the swing low of ' . gmdate('M j', $rows[$sup]['ts']), $rows[$sup]['l'], 'usd', $path($rows[$sup], 3), ['note' => 'The highest swing low under the latest price. ' . $method]);
            $f['sup_gap'] = $L->derive('Support below the price', round((1 - $rows[$sup]['l'] / $last['c']) * 100, 2), 'pct_abs', '1 minus the support level divided by the latest price', [$f['close'], $f['support']]);
        }
        if ($res !== null) {
            $f['resist'] = $L->add($dc, 'Resistance: the swing high of ' . gmdate('M j', $rows[$res]['ts']), $rows[$res]['h'], 'usd', $path($rows[$res], 2), ['note' => 'The lowest swing high above the latest price. ' . $method]);
            $f['res_gap'] = $L->derive('Price below resistance', round(($rows[$res]['h'] / $last['c'] - 1) * 100, 2), 'pct_abs', 'Resistance level divided by the latest price, minus 1', [$f['close'], $f['resist']]);
        }
        if ($belowAll) {
            $lowest = null;
            foreach ($lows as $k) {
                if ($lowest === null || $rows[$k]['l'] < $rows[$lowest]['l']) {
                    $lowest = $k;
                }
            }
            $f['broken'] = $L->add($dc, 'Lowest swing low of the window, now above the price (' . gmdate('M j', $rows[$lowest]['ts']) . ')', $rows[$lowest]['l'], 'usd', $path($rows[$lowest], 3), ['note' => $method]);
        }

        // Trading this week against the weeks before (complete days only; today's candle is still open).
        $done = array_slice($rows, 0, $n - 1);
        $nd = count($done);
        if ($nd >= 14) {
            $wk = array_slice($done, $nd - 7);
            $prev = array_slice($done, max(0, $nd - 28), min(21, $nd - 7));
            $weeks = count($prev) / 7;
            $v7 = array_sum(array_column($wk, 'v'));
            $vp = array_sum(array_column($prev, 'v')) / $weeks;
            $volPath = ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[*].5'];
            $f['vol7'] = $L->derive('Trading volume over the last seven full days', $v7, 'usd_c', 'Sum of daily volume over the seven complete days before today', [], $volPath);
            $f['volprev'] = $L->derive('Average weekly volume in the weeks before', $vp, 'usd_c', 'Sum of daily volume over the ' . count($prev) . ' complete days before that week, divided by ' . round($weeks, 2), [], $volPath);
            if ($vp > 0) {
                $f['volratio'] = $L->derive('This week\'s volume against the usual week', round($v7 / $vp, 2), 'ratio', 'Last seven days of volume divided by the average week before', [$f['vol7'], $f['volprev']]);
            }
        }

        // The last day hour by hour.
        $hn = count($hrows);
        if ($hn >= 25) {
            $h0 = $hrows[$hn - 25];
            $h1 = $hrows[$hn - 1];
            $f['h_now'] = $L->add($hc, 'Latest hourly close', $h1['c'], 'usd', 'data.attributes.ohlcv_list[' . $h1['i'] . '].4');
            $f['h_then'] = $L->add($hc, 'Hourly close a day earlier', $h0['c'], 'usd', 'data.attributes.ohlcv_list[' . $h0['i'] . '].4');
            $f['h24'] = $L->derive('Change over the last 24 hours (hourly closes)', round(($h1['c'] / $h0['c'] - 1) * 100, 2), 'pct', 'Latest hourly close divided by the close 24 hours earlier, minus 1', [$f['h_now'], $f['h_then']]);
            $up = 0;
            for ($k = $hn - 24; $k < $hn; $k++) {
                if ($hrows[$k]['c'] > $hrows[$k - 1]['c']) {
                    $up++;
                }
            }
            $f['up_hours'] = $L->derive('Hours that closed higher, of the last 24', $up, 'count', 'Hourly candles in the last 24 whose close beat the hour before', [], ['call' => $hc, 'path' => 'data.attributes.ohlcv_list[*].4']);
        }
        $ctx->end($s, 'ok', ($rsi !== null ? 'RSI ' . number_format($rsi, 1) : 'Too few days for RSI') . ($sup !== null ? ', support found' : '') . ($res !== null ? ', resistance found' : ''));

        // Readings.
        $checks = [];
        if ($n < self::MIN_DAYS) {
            $checks[] = Risk::check('chart_history', 'Price history', 'unknown', Token::stripNums($symbol) . ' has ' . ($n === 1 ? 'one day' : $L->t($f['days']) . ' days') . ' of price history, too few to read a chart. Young tokens can swing hard while their price finds its level.', [$f['days']]);
        }
        $trend = null;
        if (isset($f['vs20'])) {
            $a20 = $L->v($f['vs20']) >= 0;
            $a50 = isset($f['vs50']) ? $L->v($f['vs50']) >= 0 : null;
            if ($a50 === null) {
                $trend = $a20 ? 'up' : 'down';
                $d = 'The price of ' . $L->t($f['close']) . ' is ' . ($a20 ? 'above' : 'below') . ' its twenty day average of ' . $L->t($f['sma20']) . ' (' . $L->t($f['vs20']) . '). There is not enough history yet for the fifty day average.';
            } else {
                $trend = $a20 && $a50 ? 'up' : (!$a20 && !$a50 ? 'down' : 'mixed');
                $d = 'The price of ' . $L->t($f['close']) . ' is ' . ($a20 ? 'above' : 'below') . ' its twenty day average (' . $L->t($f['vs20']) . ') and ' . ($a50 ? 'above' : 'below') . ' its fifty day average (' . $L->t($f['vs50']) . '). '
                    . ($trend === 'up' ? 'Above both usually means the recent trend is up.' : ($trend === 'down' ? 'Below both usually means the recent trend is down.' : 'Between the two usually means the trend is changing or undecided.'));
            }
            $checks[] = Risk::check('chart_trend', 'Price against its averages', $trend === 'down' ? 'warn' : 'pass', $d, [$f['close'], $f['sma20'], isset($f['sma50']) ? $f['sma50'] : null, $f['vs20'], isset($f['vs50']) ? $f['vs50'] : null]);
        } elseif ($n >= self::MIN_DAYS) {
            $checks[] = Risk::check('chart_trend', 'Price against its averages', 'unknown', 'Only ' . $L->t($f['days']) . ' days of history, too few for the twenty day average.', [$f['days']]);
        }
        if ($rsi !== null) {
            $hot = $rsi > self::RSI_HIGH;
            $cold = $rsi < self::RSI_LOW;
            $d = 'RSI is ' . $L->t($f['rsi']) . '. ' . ($hot ? 'Above ⟦' . self::RSI_HIGH . '⟧ means the price rose fast and often cools off for a while. It is not a signal to sell.' : ($cold ? 'Below ⟦' . self::RSI_LOW . '⟧ means the price fell fast and often steadies for a while. It is not a signal to buy.' : 'Between ⟦' . self::RSI_LOW . '⟧ and ⟦' . self::RSI_HIGH . '⟧ is the normal range: the price is not moving unusually fast in either direction.'));
            $checks[] = Risk::check('chart_rsi', 'How fast it moved (RSI)', $hot || $cold ? 'warn' : 'pass', $d, [$f['rsi']]);
        }
        if ($sup !== null) {
            $near = $L->v($f['sup_gap']) <= self::NEAR;
            $d = 'The nearest support is ' . $L->t($f['support']) . ', ' . $L->t($f['sup_gap']) . ' under the price. ' . ($near ? 'The price is within ⟦' . self::NEAR . '%⟧ of it. A daily close below support often brings more selling.' : 'Support is a level where buyers stepped in before; it can break.');
            $checks[] = Risk::check('chart_support', 'Nearest support', $near ? 'warn' : 'pass', $d, [$f['support'], $f['sup_gap']]);
        } elseif ($belowAll) {
            $checks[] = Risk::check('chart_support', 'Nearest support', 'warn', 'The price is under every swing low of the window, the lowest being ' . $L->t($f['broken']) . '. It has fallen through the levels where buyers stepped in before.', [$f['broken'], $f['close']]);
        } elseif ($n >= self::MIN_DAYS) {
            $checks[] = Risk::check('chart_support', 'Nearest support', 'unknown', 'No swing low formed in the window yet, so there is no support level to show.', []);
        }
        if (isset($f['volratio'])) {
            $low = $L->v($f['volratio']) < self::VOL_LOW;
            $d = 'Trading over the last seven full days was ' . $L->t($f['vol7']) . ', ' . $L->t($f['volratio']) . ' the usual week of ' . $L->t($f['volprev']) . '. ' . ($low ? 'Less than half the usual trading means interest is fading, and prices move more easily on thin trading.' : ($L->v($f['volratio']) >= 1 ? 'More trading than usual means more people are paying attention.' : 'Trading is a little quieter than usual.'));
            $checks[] = Risk::check('chart_volume', 'Trading this week', $low ? 'warn' : 'pass', $d, [$f['vol7'], $f['volprev'], $f['volratio']]);
        }
        if (isset($f['h24'])) {
            $drop = $L->v($f['h24']) <= self::DROP_24;
            $d = 'Over the last day the price moved ' . $L->t($f['h24']) . ', from ' . $L->t($f['h_then']) . ' to ' . $L->t($f['h_now']) . '. ' . $L->t($f['up_hours']) . ' of those hours closed higher than the hour before.' . ($drop ? ' A fall this size in a day is worth a closer look before anything else.' : '');
            $checks[] = Risk::check('chart_day', 'Last 24 hours', $drop ? 'warn' : 'pass', $d, [$f['h24'], $f['h_then'], $f['h_now'], $f['up_hours']]);
        }

        // Charts and the table of levels.
        $charts = [];
        $pts = [];
        foreach (array_slice($rows, max(0, $n - 120)) as $row) {
            $pts[] = [$row['ts'], $row['c']];
        }
        $charts[] = ['title' => 'Daily price', 'sub' => 'Daily closes from CoinGecko onchain candles, last ' . count($pts) . ' days.', 'call' => $dc, 'points' => $pts, 'label' => 'Daily close'];
        if ($s20 !== null) {
            $gap = [];
            for ($k = max(self::SHORT - 1, $n - 120); $k < $n; $k++) {
                $avg = array_sum(array_slice($closes, $k - self::SHORT + 1, self::SHORT)) / self::SHORT;
                $gap[] = [$rows[$k]['ts'], round(($closes[$k] / $avg - 1) * 100, 2)];
            }
            $charts[] = ['title' => 'Distance from the twenty day average', 'sub' => 'Above zero the price is over its average, below zero under it. Far from zero means stretched.', 'call' => $dc, 'points' => $gap, 'label' => 'Distance', 'kind' => 'pct'];
        }
        if ($hn >= 2) {
            $hp = [];
            foreach ($hrows as $row) {
                $hp[] = [$row['ts'], $row['c']];
            }
            $charts[] = ['title' => 'Hourly price, last seven days', 'sub' => 'Hourly closes from CoinGecko onchain candles.', 'call' => $hc, 'points' => $hp, 'label' => 'Hourly close', 'date' => 'M j, H:i'];
        }
        $lv = [];
        $lv[] = [['t' => 'Latest price'], ['e' => $f['close']], '', ['t' => 'Close of today\'s candle, still open']];
        if (isset($f['resist'])) {
            $lv[] = [['t' => 'Resistance'], ['e' => $f['resist']], ['e' => $f['res_gap']], ['t' => 'A ceiling where sellers stepped in before']];
        }
        if (isset($f['sma20'])) {
            $lv[] = [['t' => 'Twenty day average'], ['e' => $f['sma20']], ['e' => $f['vs20']], ['t' => 'The short trend']];
        }
        if (isset($f['sma50'])) {
            $lv[] = [['t' => 'Fifty day average'], ['e' => $f['sma50']], ['e' => $f['vs50']], ['t' => 'The longer trend']];
        }
        if (isset($f['support'])) {
            $lv[] = [['t' => 'Support'], ['e' => $f['support']], ['e' => $f['sup_gap']], ['t' => 'A floor where buyers stepped in before']];
        }
        if (isset($f['rsi'])) {
            $lv[] = [['t' => 'RSI, fourteen days'], ['e' => $f['rsi']], '', ['t' => 'Speed of the move, from 0 to 100']];
        }
        $tables = [[
            'title' => 'Levels on the chart',
            'sub' => 'Prices from CoinGecko daily candles. The distance column is how far the price is from each level.',
            'call' => $dc,
            'cols' => ['Level', ['t' => 'Value', 'num' => true], ['t' => 'Distance', 'num' => true], ['t' => 'What it is', 'hide' => true]],
            'rows' => $lv,
        ]];

        $data = [
            'at' => $now,
            'mint' => $mint,
            'note' => $note,
            'trend' => $trend,
            'below_all' => $belowAll,
            'tables' => $tables,
            'charts' => $charts,
        ];
        return ['ok' => true, 'subject' => ['name' => $name, 'symbol' => $symbol, 'image' => $image, 'mint' => $mint], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $sym = '**' . Token::stripNums((string) $T['subject']['symbol']) . '**';
        $has = function ($k) use ($L, $f) {
            return isset($f[$k]) && $L->has($f[$k]);
        };
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $p = [];
        if (!$has('sma20')) {
            $p[] = $sym . ' has ' . ($L->v($f['days']) == 1 ? 'one day' : $t('days') . ' days') . ' of price history on CoinGecko, too few for a full chart reading. The latest price is ' . $t('close') . '.';
            if ($has('h24')) {
                $p[] = 'Over the last day it moved ' . $t('h24') . '.';
            }
        } else {
            $trend = $d['trend'];
            $lead = $sym . ' trades at ' . $t('close') . ', ' . ($L->v($f['vs20']) >= 0 ? 'above' : 'below') . ' its twenty day average of ' . $t('sma20');
            if ($has('sma50')) {
                $lead .= ' and ' . ($L->v($f['vs50']) >= 0 ? 'above' : 'below') . ' its fifty day average of ' . $t('sma50');
            }
            $lead .= '.';
            $p[] = $lead . ($trend === 'up' ? ' The recent trend is **up**.' : ($trend === 'down' ? ' The recent trend is **down**.' : ($trend === 'mixed' ? ' The trend is **mixed**.' : '')));
            if ($has('rsi')) {
                $r = $L->v($f['rsi']);
                $p[] = 'RSI is ' . $t('rsi') . ($r > Chart::RSI_HIGH ? ', above ⟦' . Chart::RSI_HIGH . '⟧: it rose fast.' : ($r < Chart::RSI_LOW ? ', below ⟦' . Chart::RSI_LOW . '⟧: it fell fast.' : ', in the normal range.'));
            }
            $lv = [];
            if ($has('support')) {
                $lv[] = 'support at ' . $t('support') . ' (' . $t('sup_gap') . ' below)';
            }
            if ($has('resist')) {
                $lv[] = 'resistance at ' . $t('resist') . ' (' . $t('res_gap') . ' above)';
            }
            if ($lv) {
                $p[] = 'Nearest ' . Token::listJoin($lv) . '.';
            } elseif (!empty($d['below_all'])) {
                $p[] = 'The price is under every recent swing low, the lowest at ' . $t('broken') . '.';
            }
            if ($has('volratio')) {
                $p[] = 'Trading this week is ' . $t('volratio') . ' the usual week.';
            }
        }
        if (!empty($d['note'])) {
            $p[] = $d['note'];
        }

        $sections = [];
        if ($has('sma20')) {
            $md = 'The twenty day average is the average closing price of the last twenty days, ' . $t('sma20') . '. The price is ' . ($L->v($f['vs20']) >= 0 ? 'above' : 'below') . ' it (' . $t('vs20') . ').';
            if ($has('sma50')) {
                $md .= ' The fifty day average, ' . $t('sma50') . ', moves slower and shows the longer trend; the price is ' . ($L->v($f['vs50']) >= 0 ? 'above' : 'below') . ' it (' . $t('vs50') . ').';
                $md .= $L->v($f['sma20']) >= $L->v($f['sma50']) ? ' The short average sits above the long one, which is how an uptrend usually looks.' : ' The short average sits below the long one, which is how a downtrend usually looks.';
            } else {
                $md .= ' There is not enough history yet for the fifty day average.';
            }
            $sections[] = ['title' => 'Trend', 'md' => $md];
        }
        if ($has('rsi')) {
            $sections[] = ['title' => 'How fast it moved (RSI)', 'md' => 'RSI compares the size of the up days with the down days over the last fourteen days, on a scale from ⟦0⟧ to ⟦100⟧. It reads ' . $t('rsi') . '. Above ⟦' . Chart::RSI_HIGH . '⟧ the price rose fast and often cools off for a while; below ⟦' . Chart::RSI_LOW . '⟧ it fell fast and often steadies. Neither is a signal to buy or sell, and in a strong trend RSI can stay high or low for weeks.'];
        }
        if ($has('support') || $has('resist') || !empty($d['below_all'])) {
            $lines = [];
            if ($has('resist')) {
                $lines[] = '- **Resistance** ' . $t('resist') . ', ' . $t('res_gap') . ' above the price: a recent high where sellers took over.';
            }
            if ($has('support')) {
                $lines[] = '- **Support** ' . $t('support') . ', ' . $t('sup_gap') . ' below the price: a recent low where buyers stepped in.';
            }
            if (!empty($d['below_all'])) {
                $lines[] = '- The price is under every recent swing low. The lowest was ' . $t('broken') . '. Old floors that break often turn into ceilings.';
            }
            $lines[] = '- A swing low is a day whose low is lower than the two days before and after it; a swing high is the mirror image. Only the last ninety days are searched.';
            $sections[] = ['title' => 'Support and resistance', 'md' => implode("\n", $lines)];
        }
        if ($has('volratio') || $has('h24')) {
            $lines = [];
            if ($has('volratio')) {
                $lines[] = '- Trading over the last seven full days: ' . $t('vol7') . ', against ' . $t('volprev') . ' in the usual week before, so ' . $t('volratio') . ' the usual amount.';
            }
            if ($has('h24')) {
                $lines[] = '- The last day: ' . $t('h24') . ', with ' . $t('up_hours') . ' of the hours closing higher than the one before.';
            }
            $sections[] = ['title' => 'Trading and the last day', 'md' => implode("\n", $lines)];
        }
        $sections[] = ['title' => 'How to read a chart check', 'md' => implode("\n", [
            '- A chart shows what the price did, not what it will do. These readings describe the chart; they are not advice to buy or sell.',
            '- The prices come from CoinGecko\'s onchain candles across the token\'s Solana trading pools. Today\'s candle is still open, so its close is the latest price.',
            '- A chart says nothing about safety. Run a token check for the risks: printing new tokens, freezing your tokens, the money in trading pools and big holders.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }
}
