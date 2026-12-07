<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;

// Market regime: is the crypto market risk-on, neutral or risk-off right now? Eight
// signals from CoinGecko's global data, the ninety-day total market cap and volume
// chart and the SOL and Bitcoin daily charts each cast a vote of +1, 0 or -1; the sum
// is the regime score. The state is stored for the trading agents, which take no new
// buys while the regime is risk-off.
class Regime
{
    // Score at or above ON is risk-on, at or below OFF is risk-off.
    const ON = 3;
    const OFF = -3;
    // Seven-day and thirty-day change of the total market cap, percent either way.
    const CHG7 = 3.0;
    const CHG30 = 8.0;
    // Drawdown from the ninety-day high: shallower than DD_ON is risk-on, deeper than DD_OFF risk-off.
    const DD_ON = 10.0;
    const DD_OFF = 25.0;
    // Seven-day average volume over the thirty-day average at which volume counts as expanding.
    const VOL_UP = 1.1;
    // SOL against the total market over thirty days, percent either way.
    const RS = 5.0;
    // Bitcoin dominance change over thirty days, percentage points either way.
    const DOM = 1.0;
    const WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'];
    const STATES = ['risk-on' => 'Risk-on', 'neutral' => 'Neutral', 'risk-off' => 'Risk-off'];
    // Plain check labels per signal; the signal's own label stays in the ledger and the table.
    const CHECK_LABELS = ['sma20' => 'Twenty-day trend', 'sma50' => 'Fifty-day trend', 'chg7' => 'Market change over seven days', 'chg30' => 'Market change over thirty days', 'drawdown' => 'Fall from the ninety-day peak', 'volume' => 'Trading activity', 'sol' => 'SOL against the whole market', 'dom' => 'Bitcoin\'s share of the market'];

    public static function meta(): array
    {
        return [
            'kind' => 'regime',
            'label' => 'Market mood',
            'cmd' => 'regime',
            'emoji' => "\u{1F6A6}",
            'mcp' => 'market_regime',
            'needs' => 'none',
            'optional' => true,
            'match' => '/\b(regime|risk-on|risk[ -]off|risk on(?=\s*(?:$|[?.!,]|or\b|and\b|\/))|market conditions?)\b/',
            'plan' => 'Plan: read CoinGecko\'s global market data and ninety days of total market cap, SOL and Bitcoin history, score eight trend, drawdown, volume and rotation signals, and call the regime risk-on, neutral or risk-off.',
            'blurb' => 'Is the crypto market confident or nervous right now? Read from prices, trading and Bitcoin\'s share of the market. When it is nervous (risk-off), the practice robots stop buying.',
            'every' => 60,
            'example' => '',
        ];
    }

    public static function title(array $T): string
    {
        return 'Market mood: ' . strtolower(self::STATES[$T['data']['state']]) . ', ' . gmdate('M j, H:i') . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $s = $ctx->begin('fetch', 'Reading the global market and ninety days of market cap, SOL and Bitcoin history');
        $daily = ['vs_currency' => 'usd', 'days' => 90, 'interval' => 'daily'];
        $r = $ctx->cg->batch([
            'global' => CoinGecko::sGlobal(),
            'chart' => ['path' => '/global/market_cap_chart', 'params' => ['days' => 90], 'ttl' => 900, 'label' => 'Total market cap and volume, 90 days', 'docs' => 'global-market-cap-chart'],
            'sol' => ['path' => '/coins/solana/market_chart', 'params' => $daily, 'ttl' => 900, 'label' => 'SOL price and market cap, 90 days', 'docs' => 'coins-id-market-chart'],
            'btc' => ['path' => '/coins/bitcoin/market_chart', 'params' => $daily, 'ttl' => 900, 'label' => 'Bitcoin price and market cap, 90 days', 'docs' => 'coins-id-market-chart'],
        ]);
        $ok = count(array_filter($r, function ($x) {
            return $x['ok'];
        }));
        $mc = $r['chart']['ok'] ? self::series(dig($r['chart']['json'], 'market_cap_chart.market_cap', [])) : [];
        if (!$r['global']['ok'] || count($mc) < 51) {
            $ctx->end($s, 'error', 'CoinGecko did not answer');
            return ['ok' => false, 'error' => 'CoinGecko did not return ' . (!$r['global']['ok'] ? 'the global market data: ' . $r['global']['error'] : 'enough market cap history to score the regime.')];
        }
        $ctx->end($s, $ok === 4 ? 'ok' : 'warn', $ok . ' of 4 CoinGecko endpoints answered');

        $s = $ctx->begin('analyze', 'Scoring trend, drawdown, volume, SOL strength and Bitcoin dominance');
        $g = $r['global']['json'];
        $gc = $r['global']['call'];
        $cc = $r['chart']['call'];
        $now = (float) num(dig($g, 'data.total_market_cap.usd'));
        $at = (int) (num(dig($g, 'data.updated_at')) ?: time());
        $f['mcap'] = $L->add($gc, 'Total crypto market cap', $now, 'usd_c', 'data.total_market_cap.usd');
        $f['chg24'] = $L->add($gc, 'Total market cap, 24h change', num(dig($g, 'data.market_cap_change_percentage_24h_usd')), 'pct', 'data.market_cap_change_percentage_24h_usd');
        $f['vol24'] = $L->add($gc, 'Total 24h trading volume', num(dig($g, 'data.total_volume.usd')), 'usd_c', 'data.total_volume.usd');
        $f['dom'] = $L->add($gc, 'Bitcoin dominance', num(dig($g, 'data.market_cap_percentage.btc')), 'pct_abs', 'data.market_cap_percentage.btc');
        $fng = num(dig($g, 'data.fear_and_greed_index.value'));
        $f['fng'] = $L->add($gc, 'Fear and greed index', $fng, 'count', 'data.fear_and_greed_index.value', ['display' => $fng === null ? 'n/a' : (string) (int) $fng]);
        $sent = (string) dig($g, 'data.fear_and_greed_index.sentiment', '');
        $f['fng_txt'] = $sent !== '' ? $L->add($gc, 'Fear and greed reading', ucfirst(str_replace('_', ' ', $sent)), 'text', 'data.fear_and_greed_index.sentiment') : null;

        $sig = [];
        $n = count($mc);
        $path = function ($i, $k = 1) {
            return 'market_cap_chart.market_cap.' . $i . '.' . $k;
        };

        // 1 and 2: market cap against its twenty-day and fifty-day averages.
        foreach ([20 => 'twenty', 50 => 'fifty'] as $days => $word) {
            $avg = array_sum(array_column(array_slice($mc, -$days), 1)) / $days;
            $eA = $L->derive('Total market cap, ' . $days . '-day average', round($avg), 'usd_c', 'Average of the last ' . $word . ' daily total market cap values', [], ['call' => $cc, 'path' => 'market_cap_chart.market_cap[last ' . $days . ']']);
            $eV = $L->derive('Total market cap versus its ' . $days . '-day average', round(($now / $avg - 1) * 100, 2), 'pct', 'Market cap now divided by the ' . $days . '-day average, minus 1', [$f['mcap'], $eA]);
            $v = $now >= $avg ? 1 : -1;
            $sig['sma' . $days] = ['label' => 'Trend against the ' . $word . '-day average', 'vote' => $v, 'read' => $eV, 'ev' => [$f['mcap'], $eA, $eV],
                'txt' => 'All crypto together is worth ' . $L->t($f['mcap']) . ', which is ' . $L->t($eV) . ' against its ' . $word . '-day average of ' . $L->t($eA) . ($v > 0 ? ': above it, a vote for risk-on (a confident market).' : ': below it, a vote for risk-off (a cautious market).')];
        }

        // 3 and 4: seven-day and thirty-day change.
        $ref = [];
        foreach ([7 => [self::CHG7, 'seven'], 30 => [self::CHG30, 'thirty']] as $days => $cfg) {
            $i = self::near($mc, ($at - $days * 86400) * 1000);
            $eP = $L->add($cc, 'Total market cap ' . $days . ' days ago', round($mc[$i][1]), 'usd_c', $path($i));
            $chg = ($now / $mc[$i][1] - 1) * 100;
            $eC = $L->derive('Total market cap, ' . $days . '-day change', round($chg, 2), 'pct', 'Market cap now divided by the daily value ' . $cfg[1] . ' days earlier, minus 1', [$f['mcap'], $eP]);
            $ref[$days] = ['chg' => $chg, 'e' => $eC, 'ep' => $eP];
            $v = $chg > $cfg[0] ? 1 : ($chg < -$cfg[0] ? -1 : 0);
            $sig['chg' . $days] = ['label' => ucfirst($cfg[1]) . '-day change', 'vote' => $v, 'read' => $eC, 'ev' => [$eP, $eC],
                'txt' => 'The value of all crypto changed ' . $L->t($eC) . ' over ' . $cfg[1] . ' days, from ' . $L->t($eP) . ($v > 0 ? ', above the ⟦+' . $cfg[0] . '%⟧ line: a vote for risk-on (a confident market).' : ($v < 0 ? ', below the ⟦' . Format::MINUS . $cfg[0] . '%⟧ line: a vote for risk-off (a cautious market).' : ', inside the ⟦±' . $cfg[0] . '%⟧ range: too small a move to vote either way.'))];
        }

        // 5: drawdown from the ninety-day high.
        $hi = 0;
        foreach ($mc as $i => $p) {
            $hi = $p[1] > $mc[$hi][1] ? $i : $hi;
        }
        if ($now > $mc[$hi][1]) {
            $eH = $f['mcap'];
            $eHt = null;
            $dd = 0.0;
        } else {
            $eH = $L->add($cc, 'Total market cap, 90-day high', round($mc[$hi][1]), 'usd_c', $path($hi));
            $eHt = $L->add($cc, 'Date of the 90-day high', (int) ($mc[$hi][0] / 1000), 'time', $path($hi, 0), ['display' => gmdate('M j', (int) ($mc[$hi][0] / 1000))]);
            $dd = ($now / $mc[$hi][1] - 1) * 100;
        }
        $eD = $L->derive('Drawdown from the 90-day high', round($dd, 2), 'pct', 'Market cap now divided by the highest daily value of the last ninety days, minus 1', [$f['mcap'], $eH]);
        $v = -$dd < self::DD_ON ? 1 : (-$dd > self::DD_OFF ? -1 : 0);
        $sig['drawdown'] = ['label' => 'Drawdown from the ninety-day high', 'vote' => $v, 'read' => $eD, 'ev' => [$eH, $eD],
            'txt' => 'The value of all crypto is ' . $L->t($eD) . ' from its highest point in ninety days, ' . $L->t($eH) . ($eHt ? ' on ' . $L->t($eHt) : '') . ($v > 0 ? '. That is within ⟦' . self::DD_ON . '%⟧ of the peak: a vote for risk-on (a confident market).' : ($v < 0 ? '. That is more than ⟦' . self::DD_OFF . '%⟧ below the peak: a vote for risk-off (a cautious market).' : '. That is between ⟦' . self::DD_ON . '%⟧ and ⟦' . self::DD_OFF . '%⟧ below the peak, so it casts no vote.'))];

        // 6: volume trend, seven-day average against thirty-day average, read with the week's direction.
        $vol = $r['chart']['ok'] ? self::series(dig($r['chart']['json'], 'market_cap_chart.volume', [])) : [];
        if (count($vol) >= 30) {
            $a7 = array_sum(array_column(array_slice($vol, -7), 1)) / 7;
            $a30 = array_sum(array_column(array_slice($vol, -30), 1)) / 30;
            $e7 = $L->derive('Total volume, 7-day average', round($a7), 'usd_c', 'Average of the last seven daily total volume values', [], ['call' => $cc, 'path' => 'market_cap_chart.volume[last 7]']);
            $e30 = $L->derive('Total volume, 30-day average', round($a30), 'usd_c', 'Average of the last thirty daily total volume values', [], ['call' => $cc, 'path' => 'market_cap_chart.volume[last 30]']);
            $ratio = $a30 > 0 ? $a7 / $a30 : null;
            $eR = $L->derive('Volume trend, 7-day over 30-day average', $ratio === null ? null : round($ratio, 2), 'ratio', 'Seven-day average volume divided by the thirty-day average', [$e7, $e30]);
            $up = $ratio !== null && $ratio >= self::VOL_UP;
            $v = $up ? ($ref[7]['chg'] > 0 ? 1 : ($ref[7]['chg'] < 0 ? -1 : 0)) : 0;
            $sig['volume'] = ['label' => 'Volume trend', 'vote' => $v, 'read' => $eR, 'ev' => [$e7, $e30, $eR, $ref[7]['e']],
                'txt' => 'Daily trading over the last seven days averaged ' . $L->t($e7) . ', which is ' . $L->t($eR) . ' the thirty-day average of ' . $L->t($e30) . ($up
                    ? '. Trading is picking up, past the ⟦' . self::VOL_UP . 'x⟧ line, in a week when the market moved ' . $L->t($ref[7]['e']) . ($v > 0 ? ': buyers are pushing, a vote for risk-on (a confident market).' : ($v < 0 ? ': people are selling as trading picks up, a vote for risk-off (a cautious market).' : ', so it casts no vote.'))
                    : '. That is under the ⟦' . self::VOL_UP . 'x⟧ line for busier trading: no strong push either way, so it casts no vote.')];
        } else {
            $sig['volume'] = ['label' => 'Volume trend', 'vote' => null, 'read' => null, 'ev' => [], 'txt' => 'CoinGecko has too little trading history to read this signal.'];
        }

        // 7: SOL against the total market over thirty days.
        $sol = $r['sol']['ok'] ? self::series(dig($r['sol']['json'], 'prices', [])) : [];
        $f['sol'] = null;
        if (count($sol) >= 31) {
            $k = count($sol) - 1;
            $i = self::near($sol, $sol[$k][0] - 30 * 86400000);
            $f['sol'] = $L->add($r['sol']['call'], 'SOL price', $sol[$k][1], 'usd', 'prices.' . $k . '.1');
            $eS0 = $L->add($r['sol']['call'], 'SOL price 30 days ago', $sol[$i][1], 'usd', 'prices.' . $i . '.1');
            $sc = ($sol[$k][1] / $sol[$i][1] - 1) * 100;
            $f['sol_chg'] = $L->derive('SOL 30-day change', round($sc, 2), 'pct', 'SOL price now divided by its price thirty days earlier, minus 1', [$f['sol'], $eS0]);
            $rs = ((1 + $sc / 100) / (1 + $ref[30]['chg'] / 100) - 1) * 100;
            $eRS = $L->derive('SOL against the total market, 30 days', round($rs, 2), 'pct', 'SOL growth over thirty days divided by the total market cap growth over the same days, minus 1', [$f['sol_chg'], $ref[30]['e']]);
            $v = $rs > self::RS ? 1 : ($rs < -self::RS ? -1 : 0);
            $sig['sol'] = ['label' => 'SOL relative strength', 'vote' => $v, 'read' => $eRS, 'ev' => [$f['sol'], $eS0, $f['sol_chg'], $eRS],
                'txt' => 'SOL moved ' . $L->t($f['sol_chg']) . ' over thirty days, to ' . $L->t($f['sol']) . ', while the whole market moved ' . $L->t($ref[30]['e']) . '. That puts SOL ' . $L->t($eRS) . ' against the market' . ($v > 0 ? ', ahead by more than ⟦' . self::RS . '%⟧: people want riskier coins that swing more than the market, a vote for risk-on (a confident market).' : ($v < 0 ? ', behind by more than ⟦' . self::RS . '%⟧: riskier coins that swing more than the market are being sold, a vote for risk-off (a cautious market).' : ', within ⟦±' . self::RS . '%⟧, so it casts no vote.'))];
        } else {
            $sig['sol'] = ['label' => 'SOL relative strength', 'vote' => null, 'read' => null, 'ev' => [], 'txt' => 'CoinGecko has too little SOL price history to compare it with the market.'];
        }

        // 8: Bitcoin dominance change over thirty days, on matching daily points of the two charts.
        $btc = $r['btc']['ok'] ? self::series(dig($r['btc']['json'], 'market_caps', [])) : [];
        $bi = [];
        foreach ($btc as $i => $p) {
            $bi[(string) $p[0]] = $i;
        }
        $pair = [];
        foreach ($mc as $i => $p) {
            if (isset($bi[(string) $p[0]])) {
                $pair[] = [$i, $bi[(string) $p[0]]];
            }
        }
        if (count($pair) >= 31) {
            $p1 = $pair[count($pair) - 1];
            $p0 = $pair[count($pair) - 31];
            $bc = $r['btc']['call'];
            $eB1 = $L->add($bc, 'Bitcoin market cap, latest daily point', round($btc[$p1[1]][1]), 'usd_c', 'market_caps.' . $p1[1] . '.1');
            $eM1 = $L->add($cc, 'Total market cap, latest daily point', round($mc[$p1[0]][1]), 'usd_c', $path($p1[0]));
            $eB0 = $L->add($bc, 'Bitcoin market cap 30 days earlier', round($btc[$p0[1]][1]), 'usd_c', 'market_caps.' . $p0[1] . '.1');
            $eM0 = $L->add($cc, 'Total market cap 30 days earlier', round($mc[$p0[0]][1]), 'usd_c', $path($p0[0]));
            $d1 = $btc[$p1[1]][1] / $mc[$p1[0]][1] * 100;
            $d0 = $btc[$p0[1]][1] / $mc[$p0[0]][1] * 100;
            $eD1 = $L->derive('Bitcoin share of total market cap, latest daily point', round($d1, 2), 'pct_abs', 'Bitcoin market cap divided by total market cap on the same daily point', [$eB1, $eM1]);
            $eD0 = $L->derive('Bitcoin share of total market cap, 30 days earlier', round($d0, 2), 'pct_abs', 'Bitcoin market cap divided by total market cap on the same daily point', [$eB0, $eM0]);
            $dc = round($d1 - $d0, 2);
            $eDC = $L->derive('Bitcoin dominance change, 30 days', $dc, 'amount', 'Bitcoin share now minus its share thirty days earlier, in percentage points', [$eD1, $eD0], ['display' => ($dc < 0 ? Format::MINUS : ($dc > 0 ? '+' : '')) . number_format(abs($dc), 2) . ' points']);
            $falling = $ref[30]['chg'] < 0;
            $v = $dc > self::DOM ? -1 : ($dc < -self::DOM && !$falling ? 1 : 0);
            $txt = 'Bitcoin\'s share of the whole crypto market went from ' . $L->t($eD0) . ' to ' . $L->t($eD1) . ' over thirty days on the daily charts, a change of ' . $L->t($eDC);
            if ($v < 0) {
                $txt .= '. That is up more than ⟦' . self::DOM . '⟧ point: money is pulling back into Bitcoin, a vote for risk-off (a cautious market).';
            } elseif ($v > 0) {
                $txt .= '. That is down more than ⟦' . self::DOM . '⟧ point while the market rises: money is moving out of Bitcoin into riskier coins, a vote for risk-on (a confident market).';
            } elseif ($dc < -self::DOM) {
                $txt .= '. That is down more than ⟦' . self::DOM . '⟧ point, but in a falling market this mostly means stablecoins (coins built to hold a steady price) kept their value, so it casts no vote.';
            } else {
                $txt .= '. That is within ⟦±' . self::DOM . '⟧ point, so it casts no vote.';
            }
            $sig['dom'] = ['label' => 'Bitcoin dominance', 'vote' => $v, 'read' => $eDC, 'ev' => [$eD0, $eD1, $eDC], 'txt' => $txt];
        } else {
            $sig['dom'] = ['label' => 'Bitcoin dominance', 'vote' => null, 'read' => null, 'ev' => [], 'txt' => 'CoinGecko has too little Bitcoin history to measure the change in its share of the market.'];
        }

        // Votes, score and state.
        $voteIds = [];
        $on = 0;
        $off = 0;
        $score = 0;
        foreach ($sig as $k => $x) {
            if ($x['vote'] === null) {
                continue;
            }
            $score += $x['vote'];
            $on += $x['vote'] > 0 ? 1 : 0;
            $off += $x['vote'] < 0 ? 1 : 0;
            $sig[$k]['e_vote'] = $L->derive('Vote: ' . $x['label'], $x['vote'], 'count', 'Plus one for a risk-on reading, minus one for risk-off, zero inside the band', array_values(array_filter([$x['read']])), ['display' => self::signed($x['vote'])]);
            $voteIds[] = $sig[$k]['e_vote'];
        }
        $state = $score >= self::ON ? 'risk-on' : ($score <= self::OFF ? 'risk-off' : 'neutral');
        $f['score'] = $L->derive('Regime score', $score, 'count', 'Sum of the signal votes, from minus eight to plus eight', $voteIds, ['display' => self::signed($score)]);
        $f['state'] = $L->derive('Market regime', self::STATES[$state], 'text', 'Risk-on when the score is +' . self::ON . ' or more, risk-off when it is ' . Format::MINUS . abs(self::OFF) . ' or less, neutral in between', [$f['score']]);
        $ctx->end($s, $state === 'risk-off' ? 'warn' : 'ok', self::STATES[$state] . ', score ' . self::signed($score));

        // The previous state, read before it is overwritten, then the new one for the trading agents.
        $prev = json_decode((string) Db::kvGet('regime_state', ''), true);
        $prevState = is_array($prev) && isset($prev['state']) ? (string) $prev['state'] : null;
        // The link points at a Market mood report: a run where another agent used this as a tool keeps the last one.
        $link = !empty($opt['standalone']) || !is_array($prev) || empty($prev['run']) ? $ctx->runId : $prev['run'];
        Db::kvSet('regime_state', json_enc(['state' => $state, 'score' => $score, 'at' => time(), 'run' => $link]));

        // Checks, the signal table and the charts.
        $badge = function ($v) {
            return $v === null ? ['badge' => 'unknown', 't' => 'No data'] : ($v > 0 ? ['badge' => 'pass', 't' => 'Risk-on'] : ($v < 0 ? ['badge' => 'fail', 't' => 'Risk-off'] : ['badge' => 'warn', 't' => 'Neutral']));
        };
        $checks = [];
        $rows = [];
        foreach ($sig as $k => $x) {
            $checks[] = Risk::check('regime_' . $k, self::CHECK_LABELS[$k], $x['vote'] === null ? 'unknown' : ($x['vote'] > 0 ? 'pass' : ($x['vote'] < 0 ? 'fail' : 'warn')), $x['txt'], $x['ev']);
            $rows[] = [$x['label'], $x['read'] ? ['e' => $x['read']] : 'n/a', $badge($x['vote'])];
        }
        $pts = [];
        foreach ($mc as $p) {
            $pts[] = [(int) ($p[0] / 1000), round($p[1])];
        }
        if ($at > $pts[count($pts) - 1][0]) {
            $pts[] = [$at, round($now)];
        }
        $charts = [['title' => 'Total crypto market cap, ninety days', 'sub' => 'Daily values from CoinGecko\'s global chart, with the latest reading from the global endpoint.', 'points' => $pts, 'label' => 'Market cap', 'date' => 'M j']];
        if ($sol) {
            $charts[] = ['title' => 'SOL price, ninety days', 'sub' => 'Daily closes from CoinGecko, with the latest price.', 'points' => array_map(function ($p) {
                return [(int) ($p[0] / 1000), $p[1]];
            }, $sol), 'label' => 'SOL price', 'date' => 'M j'];
        }
        $data = [
            'state' => $state, 'score' => $score, 'on' => $on, 'off' => $off, 'voted' => count($voteIds), 'prev' => $prevState,
            'sig' => array_map(function ($x) {
                return ['label' => $x['label'], 'vote' => $x['vote'], 'read' => $x['read']];
            }, $sig),
            'tables' => [['title' => 'Regime signals', 'sub' => 'Each signal votes risk-on (+1), neutral (0) or risk-off (' . Format::MINUS . '1); the votes add up to the regime score.', 'call' => $cc, 'cols' => ['Signal', ['t' => 'Reading', 'num' => true], 'Vote'], 'rows' => $rows]],
            'charts' => $charts,
        ];
        $subject = ['name' => 'Crypto market regime', 'symbol' => 'REGIME', 'image' => null, 'mint' => null];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $d = $T['data'];
        $f = $T['f'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $w = function ($n) {
            return isset(self::WORDS[$n]) ? self::WORDS[$n] : 'several';
        };
        $sig = $d['sig'];
        $state = $d['state'];
        $head = ['risk-on' => 'Risk-on.', 'neutral' => 'Neutral.', 'risk-off' => 'Risk-off.'][$state];
        $offTxt = $d['off'] ? ucfirst($w($d['off'])) . ' of ' . $w($d['voted']) . ' signals ' . ($d['off'] === 1 ? 'votes' : 'vote') . ' risk-off' : 'None of the ' . $w($d['voted']) . ' signals votes risk-off';
        $onTxt = $d['on'] ? $w($d['on']) . ' ' . ($d['on'] === 1 ? 'votes' : 'vote') . ' risk-on' : 'none votes risk-on';
        $sum = $head . ' ' . $offTxt . ' and ' . $onTxt . ', for a regime score of ' . $t('score') . ' (risk-on at ⟦+' . self::ON . '⟧ or above, risk-off at ⟦' . Format::MINUS . abs(self::OFF) . '⟧ or below).';
        $bits = [];
        if (!empty($sig['sma20']['read'])) {
            $bits[] = $L->t($sig['sma20']['read']) . ' against its twenty-day average';
        }
        if (!empty($sig['drawdown']['read'])) {
            $bits[] = $L->t($sig['drawdown']['read']) . ' off its ninety-day high';
        }
        if ($bits) {
            $sum .= ' Total market cap of ' . $t('mcap') . ' sits ' . Token::listJoin($bits) . (!empty($sig['sol']['read']) ? '; SOL is ' . $L->t($sig['sol']['read']) . ' relative to the market over thirty days.' : '.');
        }
        if ($state === 'risk-off') {
            $sum .= ' The trading agents take no new buys until the regime lifts.';
        } elseif ($state === 'risk-on') {
            $sum .= ' The trend backs new entries; every entry rule still applies.';
        } else {
            $sum .= ' Signals are mixed, so entries need to stand on their own merits.';
        }

        $sections = [];
        $snap = ['- Total market cap: ' . $t('mcap') . ', ' . $t('chg24') . ' in 24h, on ' . $t('vol24') . ' of 24h volume.'];
        if (isset($f['dom'])) {
            $snap[] = '- Bitcoin dominance: ' . $t('dom') . ' live on CoinGecko\'s global endpoint. The dominance signal compares two daily chart points instead, so both ends are measured the same way.';
        }
        if (!empty($f['fng'])) {
            $snap[] = '- Fear and greed index: ' . $t('fng') . (!empty($f['fng_txt']) ? ', ' . $t('fng_txt') : '') . '.';
        }
        if (!empty($f['sol'])) {
            $snap[] = '- SOL: ' . $t('sol') . ', ' . $t('sol_chg') . ' over thirty days.';
        }
        $sections[] = ['title' => 'Market snapshot', 'md' => implode("\n", $snap)];

        $use = [
            'risk-on' => '- The trading agents read this state before every buy. Risk-on lets entries through; position size, liquidity and every due-diligence check still decide each trade.',
            'neutral' => '- The trading agents read this state before every buy. Neutral lets entries through, but with no tailwind from the market each one has to carry its own case.',
            'risk-off' => '- The trading agents read this state before every buy. Risk-off is an entry rule: no new buys while it lasts.',
        ][$state];
        $use .= "\n- Open positions keep their own exits (stops, targets, trailing stops and time limits); the regime does not force sales.";
        if ($d['prev'] !== null && $d['prev'] !== $state && isset(self::STATES[$d['prev']])) {
            $use .= "\n- The regime changed from " . strtolower(self::STATES[$d['prev']]) . ' on the previous run.';
        }
        $sections[] = ['title' => 'What it means for trading', 'md' => $use];

        $sections[] = ['title' => 'How the score works', 'md' => implode("\n", [
            '- Eight signals vote ⟦+1⟧ (risk-on), ⟦0⟧ (neutral) or ⟦' . Format::MINUS . '1⟧ (risk-off). The score is their sum; ⟦+' . self::ON . '⟧ or more is risk-on, ⟦' . Format::MINUS . abs(self::OFF) . '⟧ or less is risk-off.',
            '- **Trend:** total market cap above or below its twenty-day and fifty-day averages, one vote each.',
            '- **Momentum:** the seven-day change beyond ⟦±' . self::CHG7 . '%⟧ and the thirty-day change beyond ⟦±' . self::CHG30 . '%⟧.',
            '- **Drawdown:** within ⟦' . self::DD_ON . '%⟧ of the ninety-day high is risk-on, more than ⟦' . self::DD_OFF . '%⟧ below it is risk-off.',
            '- **Volume:** a seven-day average at least ⟦' . self::VOL_UP . 'x⟧ the thirty-day average votes with the direction of the week; otherwise no vote.',
            '- **SOL relative strength:** SOL beating the total market by more than ⟦' . self::RS . '%⟧ over thirty days is risk-on, lagging by more is risk-off.',
            '- **Bitcoin dominance:** a rise of more than ⟦' . self::DOM . '⟧ point in thirty days is risk-off; a fall of the same size is risk-on only when the market is not falling, since in a falling market a lower share mostly reflects stablecoins holding their value.',
        ])];
        return ['summary' => $sum, 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $d = isset($rep['data']) ? $rep['data'] : [];
        if (empty($d['prev']) || !isset($d['state']) || $d['prev'] === $d['state'] || !isset(self::STATES[$d['prev']])) {
            return null;
        }
        $tail = $d['state'] === 'risk-off' ? ' The practice robots pause new buys.' : ($d['prev'] === 'risk-off' ? ' New buys are allowed again.' : '');
        return 'Market mood turned ' . strtolower(self::STATES[$d['state']]) . ' (was ' . strtolower(self::STATES[$d['prev']]) . '), score ' . self::signed((int) $d['score']) . '.' . $tail;
    }

    // ---------- Helpers ----------

    // [[ms, value], ...] with numeric values, oldest first.
    private static function series($pts): array
    {
        $out = [];
        foreach ((array) $pts as $p) {
            if (is_array($p) && isset($p[0], $p[1]) && num($p[1]) !== null && (float) $p[1] > 0) {
                $out[] = [(float) $p[0], (float) $p[1]];
            }
        }
        usort($out, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        return $out;
    }

    // Index of the point closest in time to $ms.
    private static function near(array $pts, float $ms): int
    {
        $best = 0;
        foreach ($pts as $i => $p) {
            if (abs($p[0] - $ms) < abs($pts[$best][0] - $ms)) {
                $best = $i;
            }
        }
        return $best;
    }

    private static function signed(int $v): string
    {
        return $v > 0 ? '+' . $v : ($v < 0 ? Format::MINUS . abs($v) : '0');
    }
}
