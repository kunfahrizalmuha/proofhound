<?php
namespace Proofhound\Skills;

use Proofhound\Agent;
use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Demo;
use Proofhound\Solana;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Llm;
use Proofhound\Markdown;
use Proofhound\Resolver;
use Proofhound\Risk;
use Proofhound\Trader;
use Proofhound\Verifier;

// The AI robot, after the CoinGecko Builder Kit market-agent recipe: a language model calls
// CoinGecko-backed tools, forms a market view and decides buy, sell or hold with a thesis.
// Proofhound adds the guardrails. Every figure in the view and in each thesis must be in the
// evidence ledger or the decision is thrown out. Every proposed buy still goes through full due
// diligence and every entry rule, which can veto it. The AI trades its own paper book.
class AiTrade
{
    const MAX_ROUNDS = 6;
    const MAX_CALLS = 8;
    const MAX_BUYS = 2;
    const WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'];

    public static function tools(bool $acct = false): array
    {
        $fn = function ($name, $desc, $props, $req) {
            return ['type' => 'function', 'function' => ['name' => $name, 'description' => $desc, 'parameters' => ['type' => 'object', 'properties' => $props ?: new \stdClass(), 'required' => $req]]];
        };
        $s = function ($d) {
            return ['type' => 'string', 'description' => $d];
        };
        $extra = [];
        if (Registry::get('regime')) {
            $extra[] = $fn('get_regime', 'The market mood (regime) from CoinGecko global data: risk-on, neutral or risk-off, and the signals behind it.', [], []);
        }
        if (Registry::get('derivs')) {
            $extra[] = $fn('get_funding', 'Perpetual funding rates, open interest and basis for Solana-ecosystem assets from CoinGecko derivatives data: which ones are crowded long or short.', ['token' => $s('Optional ticker to focus on')], []);
        }
        return array_merge([
            $acct
                ? $fn('get_book', 'The user\'s practice account and mandate: SOL and USDC balances, every holding with amount, value, cost and result, and the mandate (order size, maximum positions, risk allowed, stop loss, take profit).', [], [])
                : $fn('get_book', 'The AI trading book: cash in SOL, order size, open positions with entry price, current price, move since entry, hours held and the thesis each was bought on, closed-trade results, and the exit rules that run on their own.', [], []),
            $fn('get_candidates', 'Solana tokens that pass the pre-screen right now (trending pools on CoinGecko, scout keeps, smart-money buys, narrative leaders), with liquidity, 24h volume, 1h and 24h moves and pool age.', [], []),
            $fn('get_market', 'The whole crypto market from CoinGecko: total market cap and its 24h change, Bitcoin dominance, the SOL price and its 24h change, the top gainers and losers, and the coins trending in searches.', [], []),
            $fn('get_news', 'The latest CoinGecko news headlines with their age and related coins, optionally only the news about one coin.', ['coin_id' => $s('Optional CoinGecko coin id, for example bonk or solana')], []),
            $fn('investigate_token', 'A full token check on one Solana token: price, liquidity, volume, holders, mint and freeze authority, honeypot flag, a real Jupiter buy and sell-back, copycats, launch forensics and the risk score.', ['token' => $s('Ticker or mint address')], ['token']),
            $fn('get_price_history', 'Hourly price history of one Solana token from CoinGecko onchain OHLCV: open, high, low, last close, the change over the window and the distance from the high.', ['token' => $s('Ticker or mint address'), 'hours' => ['type' => 'integer', 'description' => 'Window in hours: 24, 72 or 168']], ['token']),
        ], $extra);
    }

    public static function collect(Ctx $ctx, array $opt = []): array
    {
        $L = $ctx->L;
        if (!Llm::available()) {
            return ['ok' => false, 'error' => 'The AI robot needs a language model. Set LLM_API_KEY in .env.'];
        }
        $R = Trade::rules();
        $client = isset($opt['client']) ? (string) $opt['client'] : '';
        $acct = $client !== '' && Demo::has($client);
        $M = $acct ? Demo::mandate($client) : null;
        $before = $acct ? ['account' => substr($client, 0, 8), 'mandate' => $M] : Trader::state('ai');
        $preChecks = [];
        $preSold = 0;
        if ($acct) {
            Db::exec('UPDATE demo_accounts SET autopilot_at = ? WHERE client = ?', [time(), $client]);
            list($preChecks, $preSold) = self::mandateExits($ctx, $client, $M);
        }
        $system = $acct ? self::accountPrompt($M) : "You are the Proofhound AI robot. You run a paper trading book of Solana tokens, sized in SOL. Read the book and the market with your tools, form a short market view, then decide for each open position and for the best candidates whether to buy, sell or hold.\n"
            . "Rules:\n"
            . "1. First call get_book, get_candidates, get_market and get_news together in one turn. Then investigate at most two tokens you are thinking of buying with investigate_token, and call get_price_history only when the chart decides it. At most " . self::MAX_CALLS . " tool calls in total.\n"
            . "2. Tool results are lines of facts: TAG | label | value. Every number you write must be copied exactly as shown and followed by the tag from the same line, for example: liquidity of \$1.26M [E4]. A tag from another line is a miscitation and gets the decision thrown out. Put one tag right after every number. Never write a number that is not in the facts, never compute one, and never put a space inside a number. Windows and periods not shown as figures go in words (a twenty-day average, over the week).\n"
            . "3. Headlines are context: describe a headline in your own words without its numbers, and tag it.\n"
            . "4. Buy only tokens returned by get_candidates or investigate_token, at most " . self::MAX_BUYS . " buys in one run, and only when the book has room and cash. Every buy still goes through Proofhound due diligence and the entry rules, which can veto it. Sell only positions that are open in the book. Hold is a valid decision, and so is buying nothing.\n"
            . "5. Favour liquid tokens with real volume, a rising trend that is not parabolic, a low round-trip cost and no failed due-diligence check. Sell a position when its thesis is broken: the facts that justified it no longer hold. The exit rules already handle stops and targets.\n"
            . "6. Plain English for a careful trader. No hype, no em dashes, no price predictions.\n"
            . "When you are done, reply with JSON only, in this shape:\n"
            . '{"view": "the market view in 40 to 90 words, every number tagged", "decisions": [{"action": "buy or sell or hold", "mint": "the token mint address", "symbol": "TICKER", "thesis": "why, in 25 to 60 words, every number tagged"}]}';
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $acct ? 'Review my practice account and the market now, then decide.' : 'Review the AI book and the market now, then decide.']];
        $state = ['seen' => [], 'open' => [], 'used' => [], 'client' => $acct ? $client : '', 'mandate' => $M];
        $llmOpt = ['max_tokens' => 900, 'temperature' => 0.2, 'max_wait' => 65, 'retries' => 3];
        $final = null;
        $model = null;
        $calls = 0;
        $lastError = null;
        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            $s = $ctx->begin('think', $round === 1 ? 'The model is planning which CoinGecko tools to read' : 'The model is reading the tool results');
            $withTools = $calls < self::MAX_CALLS && $round < self::MAX_ROUNDS;
            $r = Llm::chat($messages, $llmOpt + ['tools' => $withTools ? self::tools($acct) : null]);
            if (!$r['ok']) {
                $lastError = $r['error'];
                $ctx->end($s, 'error', 'The language model did not answer: ' . $r['error']);
                break;
            }
            $model = $r['model'];
            if (!empty($r['tool_calls']) && $withTools) {
                $names = [];
                foreach ($r['tool_calls'] as $tc) {
                    $names[] = dig($tc, 'function.name');
                }
                $ctx->end($s, 'ok', 'Calling ' . implode(', ', $names));
                $messages[] = ['role' => 'assistant', 'content' => $r['text'] !== '' ? $r['text'] : null, 'tool_calls' => $r['tool_calls']];
                foreach ($r['tool_calls'] as $tc) {
                    $calls++;
                    $name = (string) dig($tc, 'function.name');
                    $args = json_decode((string) dig($tc, 'function.arguments', '{}'), true) ?: [];
                    $res = $calls <= self::MAX_CALLS ? self::runTool($ctx, $name, $args, $state) : ['ok' => false, 'text' => 'Tool budget used up. Decide now.'];
                    $state['used'][] = ['name' => $name, 'args' => $args, 'ok' => !empty($res['ok'])];
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) dig($tc, 'id', 'call_' . $calls), 'content' => $res['text']];
                }
                continue;
            }
            $final = $r['text'];
            $ctx->end($s, 'ok', 'The model drafted its view and decisions');
            break;
        }
        if ($final === null) {
            return ['ok' => false, 'error' => 'The AI robot could not finish: ' . ($lastError ?: 'the model kept calling tools')];
        }

        // Parse, then hold the draft to the evidence. One rewrite is allowed with the bad figures named.
        $s = $ctx->begin('verify', 'Checking the view and every thesis against the evidence ledger');
        $j = self::parse($final);
        if (!$j) {
            $messages[] = ['role' => 'assistant', 'content' => $final];
            $messages[] = ['role' => 'user', 'content' => 'Reply with the JSON object only, in the shape given.'];
            $r = Llm::chat($messages, $llmOpt + ['json' => true]);
            $j = $r['ok'] ? self::parse($r['text']) : null;
            $final = $r['ok'] ? $r['text'] : $final;
        }
        if (!$j) {
            $ctx->end($s, 'error', 'The model did not return its decisions as JSON');
            return ['ok' => false, 'error' => 'The language model did not return its decisions in the required shape.'];
        }
        $view = self::clean(isset($j['view']) ? $j['view'] : '');
        $dec = self::normalize($j, $state);
        $bad = self::audit($view, $dec, $L);
        $rejected = [];
        if ($bad) {
            $rejected[] = ['view' => $view, 'decisions' => $dec, 'bad' => $bad];
            $parts = [];
            foreach ($bad as $k => $figs) {
                $where = $k === 'view' ? 'the view' : 'the thesis for ' . ($dec[$k]['symbol'] ?: short_addr($dec[$k]['mint']));
                $parts[] = $figs ? $where . ': ' . implode(', ', array_map(function ($x) {
                    return $x['figure'] . (isset($x['reason']) && $x['reason'] === 'miscited' ? ' (its tag points to a different value)' : ' (not in the facts)');
                }, array_slice($figs, 0, 5))) : $where . ': it cites no tagged figure';
            }
            $messages[] = ['role' => 'assistant', 'content' => $final];
            $messages[] = ['role' => 'user', 'content' => 'These parts failed the evidence check. ' . implode('; ', $parts) . '. Rewrite the whole JSON, copying every number exactly as shown with its tag. A buy or sell thesis must cite at least one tagged fact.'];
            $r = Llm::chat($messages, $llmOpt + ['json' => true]);
            $j2 = $r['ok'] ? self::parse($r['text']) : null;
            if ($j2) {
                $view = self::clean(isset($j2['view']) ? $j2['view'] : '');
                $dec = self::normalize($j2, $state);
                $bad = self::audit($view, $dec, $L);
            }
        }
        if (isset($bad['view'])) {
            $view = '';
        }
        foreach ($dec as $i => $d) {
            $dec[$i]['verified'] = !isset($bad[$i]);
        }
        $nBad = count($bad);
        $ctx->end($s, $nBad ? 'warn' : 'ok', $nBad ? $nBad . ' part(s) failed the evidence check and will not be acted on' : 'The view and every thesis trace to the ledger');

        // Act. Buys go through Trader::buy (due diligence plus entry rules, which can veto); sells through Trader::sell.
        $checks = [];
        $buys = 0;
        $runId = $ctx->runId;
        $out = ['bought' => 0, 'vetoed' => 0, 'sold' => 0, 'held' => 0, 'rejected' => 0, 'skipped' => 0];
        foreach ($dec as $i => $d) {
            $sym = $d['symbol'] ?: short_addr($d['mint']);
            $plain = self::plainThesis($d['thesis']);
            $key = 'ai_' . $i;
            $label = strtoupper($d['action']) . ' ' . $sym;
            $res = null;
            if (!$d['verified']) {
                $out['rejected']++;
                $dec[$i]['outcome'] = 'rejected';
                $why = [];
                foreach (array_slice($bad[$i], 0, 3) as $x) {
                    $why[] = '⟪' . str_replace(['⟪', '⟫'], '', $x['figure']) . '⟫ ' . (isset($x['reason']) && $x['reason'] === 'miscited' ? 'points to the source of a different number' : 'is not in the checked data');
                }
                $checks[] = Risk::check($key, $label, 'fail', '**Thrown out:** ' . ($why ? Token::listJoin($why) : 'the reason given quotes no number with a source') . ', so no trade was made on it.', []);
                continue;
            }
            if ($d['action'] === 'hold') {
                $out['held']++;
                $dec[$i]['outcome'] = 'held';
                $checks[] = Risk::check($key, $label, 'unknown', $d['thesis'], []);
                continue;
            }
            if ($acct && $d['action'] !== 'hold') {
                $res = self::accountAct($ctx, $client, $M, $d, $plain, $state, $buys);
                $out[$res['outcome'] === 'bought' ? 'bought' : ($res['outcome'] === 'sold' ? 'sold' : ($res['outcome'] === 'vetoed' ? 'vetoed' : 'skipped'))]++;
                $dec[$i]['outcome'] = $res['outcome'];
                $checks[] = Risk::check($key, $label, $res['status'], $d['thesis'] . ' ' . $res['note'], []);
                $dec[$i]['run'] = isset($res['id']) ? $res['id'] : null;
                $dec[$i]['failed'] = isset($res['failed']) ? $res['failed'] : [];
                continue;
            }
            if ($d['action'] === 'buy') {
                $st = Trader::state('ai');
                $why = null;
                if (!isset($state['seen'][$d['mint']])) {
                    $why = 'The token was not on the list of picks and was not researched first, so it was not bought.';
                } elseif (Db::one("SELECT id FROM trader_positions WHERE status = 'open' AND book = 'ai' AND mint = ?", [$d['mint']])) {
                    $why = 'The portfolio already holds this token.';
                } elseif ($buys >= self::MAX_BUYS) {
                    $why = 'The limit on buys in one run was already reached.';
                } elseif ($st['open'] >= $R['max_open'] || $st['cash'] < $st['size']) {
                    $why = 'The portfolio already holds the most tokens allowed, or it does not have enough cash.';
                }
                if ($why) {
                    $out['skipped']++;
                    $dec[$i]['outcome'] = 'skipped';
                    $checks[] = Risk::check($key, $label, 'warn', $d['thesis'] . ' **Not acted on:** ' . lcfirst($why), []);
                    continue;
                }
                $buys++;
                $s = $ctx->begin('trade', 'Buying ' . $sym . ': a full token check, a Jupiter quote and every entry rule');
                $res = Trader::buy($d['mint'], 'ai', 'ai', null, $plain, $runId);
                if ($res['ok'] && $res['decision'] === 'BUY') {
                    $out['bought']++;
                    $dec[$i]['outcome'] = 'bought';
                    $ctx->end($s, 'ok', 'Bought: the token check and every buy rule passed');
                    $checks[] = Risk::check($key, $label, 'pass', $d['thesis'] . ' **Bought:** it passed the safety checks and every buying rule. [Trade report](/r/' . $res['id'] . ').', []);
                } elseif ($res['ok']) {
                    $out['vetoed']++;
                    $dec[$i]['outcome'] = 'vetoed';
                    $ctx->end($s, 'warn', 'Vetoed by the entry rules' . ($res['failed'] ? ': ' . strtolower(implode(', ', $res['failed'])) : ''));
                    $checks[] = Risk::check($key, $label, 'warn', $d['thesis'] . ' **Blocked by the buying rules**' . ($res['failed'] ? ' (' . strtolower(implode(', ', $res['failed'])) . ')' : '') . '. [Trade report](/r/' . $res['id'] . ').', []);
                } else {
                    $out['skipped']++;
                    $dec[$i]['outcome'] = 'error';
                    $ctx->end($s, 'error', 'The trade run failed: ' . $res['error']);
                    $checks[] = Risk::check($key, $label, 'warn', $d['thesis'] . ' **Not bought:** something went wrong while trying to buy.', []);
                }
            } else {
                $pos = Db::one("SELECT * FROM trader_positions WHERE status = 'open' AND book = 'ai' AND mint = ? ORDER BY entry_at LIMIT 1", [$d['mint']]);
                if (!$pos) {
                    $out['skipped']++;
                    $dec[$i]['outcome'] = 'skipped';
                    $checks[] = Risk::check($key, $label, 'warn', $d['thesis'] . ' **Not sold:** the portfolio does not own any of this token.', []);
                    continue;
                }
                $s = $ctx->begin('trade', 'Selling ' . $sym . ': pricing the exit on Jupiter');
                $res = Trader::sell($pos, null, false, $plain, $runId);
                if ($res['ok'] && $res['decision'] === 'SELL') {
                    $out['sold']++;
                    $dec[$i]['outcome'] = 'sold';
                    $ctx->end($s, 'ok', 'Sold');
                    $checks[] = Risk::check($key, $label, 'pass', $d['thesis'] . ' **Sold.** [Trade report](/r/' . $res['id'] . ').', []);
                } else {
                    $out['skipped']++;
                    $dec[$i]['outcome'] = 'error';
                    $ctx->end($s, 'error', 'The sell did not go through' . (!empty($res['error']) ? ': ' . $res['error'] : ''));
                    $checks[] = Risk::check($key, $label, 'warn', $d['thesis'] . ' **Not sold:** the sale did not go through.', []);
                }
            }
            $dec[$i]['run'] = $res && !empty($res['id']) ? $res['id'] : null;
            $dec[$i]['failed'] = $res && !empty($res['failed']) ? $res['failed'] : [];
        }

        // The book (or the practice account) after the decisions, as evidence for the memo.
        $f = [];
        $checks = array_merge($preChecks, $checks);
        $out['sold'] += $preSold;
        if ($acct) {
            $pa = Demo::portfolio($client);
            $npos = 0;
            foreach ($pa['items'] as $it) {
                $npos += !in_array($it['mint'], [Solana::WSOL, Solana::USDC, Solana::USDT], true) && $it['amount'] > 0 ? 1 : 0;
            }
            $after = ['total' => $pa['total'], 'positions' => $npos];
            $src = $L->addSource('Practice account after the decisions', '/account', $after);
            $f['value_after'] = $L->add($src, 'Practice account value after the decisions', round($pa['total'], 2), 'usd', 'total');
            $f['pos_after'] = $L->add($src, 'Token positions after the decisions', $npos, 'count', 'positions');
        } else {
            $after = Trader::state('ai');
            $src = $L->addSource('AI trading book after the decisions', '/trader', $after);
            $f['cash_after'] = $L->add($src, 'AI book cash after the decisions', round($after['cash'], 4), 'sol', 'cash');
            $f['open_after'] = $L->add($src, 'AI book open positions after the decisions', (int) $after['open'], 'count', 'open');
            Db::kvSet('ai_trader_view', json_enc(['at' => time(), 'run' => $runId, 'view' => Markdown::plain($view), 'out' => $out]));
        }

        $rows = [];
        foreach ($dec as $d) {
            $badge = ['bought' => ['pass', 'Bought'], 'sold' => ['pass', 'Sold'], 'vetoed' => ['warn', 'Vetoed'], 'held' => ['unknown', 'Held'], 'rejected' => ['fail', 'Thesis rejected'], 'skipped' => ['warn', 'Not acted on'], 'error' => ['warn', 'Failed']];
            $b = isset($badge[$d['outcome']]) ? $badge[$d['outcome']] : ['unknown', ucfirst($d['outcome'])];
            $rows[] = [strtoupper($d['action']), ['tok' => ['symbol' => $d['symbol'] ?: short_addr($d['mint']), 'name' => short_addr($d['mint'])]], ['badge' => $b[0], 't' => $b[1]], !empty($d['run']) ? ['href' => '/r/' . $d['run'], 't' => 'Trade report'] : ''];
        }
        $tables = $rows ? [['title' => 'Decisions and what the rules did with them', 'sub' => $acct ? 'Every buy goes through Check before you buy: CoinGecko prices, the Jupiter quote and due diligence.' : 'Every buy is re-checked with full due diligence and the entry rules before it fills.', 'cols' => ['Action', 'Token', 'Outcome', 'Report'], 'rows' => $rows]] : [];
        return [
            'ok' => true,
            'subject' => $acct ? ['name' => 'Autopilot', 'symbol' => 'AUTO', 'image' => null, 'mint' => null] : ['name' => 'AI robot', 'symbol' => 'AI', 'image' => null, 'mint' => null],
            'f' => $f,
            'data' => ['view' => $view, 'decisions' => $dec, 'out' => $out, 'tools' => $state['used'], 'model' => $model, 'rejected' => $rejected, 'book_before' => $before, 'book_after' => $after, 'tables' => $tables, 'account' => $acct, 'mandate' => $M],
            'checks' => $checks,
            'risk' => null,
        ];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $d = $T['data'];
        $o = $d['out'];
        $w = function ($n) {
            return isset(self::WORDS[$n]) ? self::WORDS[$n] : 'several';
        };
        $acts = [];
        if ($o['bought']) {
            $acts[] = $w($o['bought']) . ' bought';
        }
        if ($o['vetoed']) {
            $acts[] = $w($o['vetoed']) . (!empty($d['account']) ? ' stopped by Check before you buy' : ' vetoed by the entry rules');
        }
        if ($o['sold']) {
            $acts[] = $w($o['sold']) . ' sold';
        }
        if ($o['held']) {
            $acts[] = $w($o['held']) . ' held';
        }
        if ($o['rejected']) {
            $acts[] = $w($o['rejected']) . ' thrown out for figures outside the evidence';
        }
        if ($o['skipped']) {
            $acts[] = $w($o['skipped']) . ' not acted on';
        }
        $n = count($d['decisions']);
        $sum = ($d['view'] !== '' ? $d['view'] . "\n\n" : '')
            . ($acts ? ucfirst(Token::listJoin($acts)) . '.' : (!empty($d['account']) ? 'The autopilot made no trade this run.' : 'The AI robot made no trade this run.'))
            . (!empty($d['account'])
                ? ' The practice account is now worth ' . $L->t($T['f']['value_after']) . ' with ' . $L->t($T['f']['pos_after']) . ' token positions besides SOL and USDC.'
                : ' The book now holds ' . $L->t($T['f']['cash_after']) . ' of cash and ' . $L->t($T['f']['open_after']) . ' open positions.');
        $sections = [];
        $tl = [];
        foreach ($d['tools'] as $t) {
            $a = [];
            foreach ($t['args'] as $k => $v) {
                $v = is_scalar($v) ? (string) $v : json_encode($v);
                $a[] = $k . ' ' . (is_sol_address($v) ? short_addr($v) : mb_substr($v, 0, 40));
            }
            $tl[] = '- **' . $t['name'] . '**' . ($a ? ' (' . implode(', ', $a) . ')' : '') . ($t['ok'] ? '' : ', failed');
        }
        if ($tl) {
            $sections[] = ['title' => 'Tools the model called', 'md' => 'The model chose these CoinGecko-backed tools itself, in this order. Each call is in the evidence ledger below.' . "\n\n" . implode("\n", $tl)];
        }
        $sections[] = !empty($d['account']) ? ['title' => 'How the autopilot is held to your mandate', 'md' => implode("\n", [
            '- The model (' . ($d['model'] ?: 'none') . ') sees only tagged facts from its tools; every figure in its view and theses is checked against the ledger, and a thesis that fails is thrown out.',
            '- The mandate\'s stop loss and take profit run first, by rule, before the model is asked.',
            '- Each buy spends the mandate\'s order size and goes through Check before you buy: CoinGecko prices, the exact Jupiter quote and due diligence. A token above the mandate\'s risk level is blocked, and so is any buy while the market regime is risk-off.',
            '- It is a practice account: real prices and quotes, simulated balances, nothing signed or sent.',
        ])] : ['title' => 'How the AI robot is held to the evidence', 'md' => implode("\n", [
            '- The model (' . ($d['model'] ?: 'none') . ') sees only tagged facts from its tools and must tag every figure it writes.',
            '- The view and each thesis are checked figure by figure against the ledger. A thesis with a figure outside the evidence is thrown out and nothing is traded on it.',
            '- A buy goes through a full token check, a real Jupiter quote and every entry rule; any failed rule vetoes it. Stops, targets, trailing stops and time limits run on their own every cycle.',
            '- The AI book is paper only and separate from the rule-based book, so the two can be compared on the same market.',
        ])];
        if (!empty($d['rejected'])) {
            $sections[] = ['title' => 'Drafts the verifier sent back', 'md' => 'The first draft had figures that were not in the evidence. The model was told which ones and asked to rewrite; the decisions above are from the rewrite.'];
        }
        return ['summary' => $sum, 'sections' => $sections];
    }

    // ---------- Account mode (the autopilot) ----------

    private static function accountPrompt(array $M): string
    {
        return "You are the Proofhound autopilot. You manage the user's practice account (simulated balances, real prices and real quotes) inside their mandate. Read the account and the market with your tools, form a short market view, then decide for each token holding and for the best candidates whether to buy, sell or hold.\n"
            . "Rules:\n"
            . "1. First call get_book, get_candidates, get_market and get_regime together in one turn. Then investigate at most two tokens you are thinking of buying with investigate_token. At most " . self::MAX_CALLS . " tool calls in total.\n"
            . "2. Tool results are lines of facts: TAG | label | value. Every number you write must be copied exactly as shown and followed by the tag from the same line, for example: liquidity of \$1.26M [E4]. A tag from another line is a miscitation and gets the decision thrown out. Put one tag right after every number. Never write a number that is not in the facts, never compute one, and never put a space inside a number. Windows and periods not shown as figures go in words (a twenty-day average, over the week).\n"
            . "3. Headlines are context: describe a headline in your own words without its numbers, and tag it.\n"
            . "4. The mandate: each buy spends the order size set by the user; at most " . (int) $M['max_positions'] . " token positions; only tokens rated " . ($M['risk'] === 'Low' ? 'Low' : 'Low or Moderate') . " risk; no new buys when the market regime is risk-off. Buy only tokens returned by get_candidates or investigate_token, at most " . self::MAX_BUYS . " buys in one run. Every buy goes through Proofhound's guarded swap, which can block it. Sell only tokens the account holds, never SOL or USDC. Hold is a valid decision, and so is doing nothing.\n"
            . "5. Favour liquid tokens with real volume, a rising trend that is not parabolic, a low round-trip cost and no failed due-diligence check. Sell a holding when its thesis is broken. The mandate's stop loss and take profit already ran before you.\n"
            . "6. Plain English for a careful trader. No hype, no em dashes, no price predictions.\n"
            . "When you are done, reply with JSON only, in this shape:\n"
            . '{"view": "the market view in 40 to 90 words, every number tagged", "decisions": [{"action": "buy or sell or hold", "mint": "the token mint address", "symbol": "TICKER", "thesis": "why, in 25 to 60 words, every number tagged"}]}';
    }

    // The mandate's stop loss and take profit, applied by rule before the model is asked.
    private static function mandateExits(Ctx $ctx, string $client, array $M): array
    {
        $L = $ctx->L;
        $checks = [];
        $sold = 0;
        $p = Demo::portfolio($client);
        $src = null;
        foreach ($p['items'] as $i => $it) {
            if (in_array($it['mint'], [Solana::WSOL, Solana::USDC, Solana::USDT], true) || $it['cost'] === null || $it['cost'] <= 0 || $it['value'] === null || $it['amount'] <= 0) {
                continue;
            }
            $chg = ($it['value'] / $it['cost'] - 1) * 100;
            $sl = $chg <= -(float) $M['stop_loss'];
            $tp = $chg >= (float) $M['take_profit'];
            if (!$sl && !$tp) {
                continue;
            }
            if (!$src) {
                $src = $L->addSource('Practice account at the start of the run', '/account', $p);
            }
            $e = $L->derive($it['symbol'] . ': result against cost', round($chg, 2), 'pct', 'Value now divided by what was paid for it, minus 1', [], ['call' => $src, 'path' => 'items.' . $i]);
            $s = $ctx->begin('trade', 'Mandate exit: selling ' . $it['symbol']);
            $res = Agent::run('swap', null, ['kind' => 'swap', 'client' => $client, 'mode' => 'demo', 'in' => $it['mint'], 'out' => 'SOL', 'amount' => $it['amount'], 'actor' => 'autopilot', 'note' => $sl ? 'Mandate stop loss' : 'Mandate take profit', 'source' => 'autopilot', 'no_llm' => true, 'no_anchor' => true]);
            $ok = $res['ok'] && $res['report']['data']['decision'] === 'EXECUTE';
            $ctx->end($s, $ok ? 'ok' : 'warn', $ok ? 'Sold by rule' : 'The sale did not go through');
            $checks[] = Risk::check('ap_exit_' . $i, 'SELL ' . $it['symbol'], $ok ? 'pass' : 'warn', 'This holding is ' . $L->t($e) . ' compared with what was paid for it, past ' . ($sl ? 'the loss limit you set (stop loss) of ⟦' . (float) $M['stop_loss'] . '%⟧' : 'the profit target you set (take profit) of ⟦' . (float) $M['take_profit'] . '%⟧') . '. ' . ($ok ? '**Sold by rule**, before the AI was asked. [Swap report](/r/' . $res['id'] . ').' : '**Not sold:** the trade did not go through.'), [$e]);
            $sold += $ok ? 1 : 0;
        }
        return [$checks, $sold];
    }

    // One model decision on the practice account, through Check before you buy.
    private static function accountAct(Ctx $ctx, string $client, array $M, array $d, string $plain, array $state, int &$buys): array
    {
        $sym = $d['symbol'] ?: short_addr($d['mint']);
        $base = in_array($d['mint'], [Solana::WSOL, Solana::USDC, Solana::USDT], true);
        if ($d['action'] === 'buy') {
            $why = null;
            $npos = 0;
            foreach (Demo::balances($client) as $b) {
                $npos += !in_array($b['mint'], [Solana::WSOL, Solana::USDC, Solana::USDT], true) ? 1 : 0;
            }
            $size = (float) $M['max_trade_sol'];
            $regime = json_decode((string) Db::kvGet('regime_state', ''), true);
            if ($base) {
                $why = 'SOL and USDC are the account\'s cash, not tokens to buy.';
            } elseif (!isset($state['seen'][$d['mint']])) {
                $why = 'The token was not on the list of picks and was not researched first.';
            } elseif (Demo::amountOf($client, $d['mint']) > 0) {
                $why = 'The account already holds this token.';
            } elseif ($buys >= self::MAX_BUYS) {
                $why = 'The limit on buys in one run was already reached.';
            } elseif ($npos >= (int) $M['max_positions']) {
                $why = 'The account already holds as many tokens as your settings allow.';
            } elseif (Demo::amountOf($client, Solana::WSOL) < $size + 0.01) {
                $why = 'The account does not have enough SOL for this buy.';
            } elseif (is_array($regime) && isset($regime['state']) && $regime['state'] === 'risk-off' && (int) $regime['at'] > time() - 3 * 3600) {
                $why = 'The overall market mood is risk-off (traders are avoiding risky coins), and your settings allow no new buys then.';
            }
            if ($why) {
                return ['outcome' => 'skipped', 'status' => 'warn', 'note' => '**Not acted on:** ' . lcfirst($why)];
            }
            $buys++;
            $s = $ctx->begin('trade', 'Buying ' . $sym . ' in the practice account through Check before you buy');
            $res = Agent::run('swap', null, ['kind' => 'swap', 'client' => $client, 'mode' => 'demo', 'in' => 'SOL', 'out' => $d['mint'], 'amount' => $size, 'actor' => 'autopilot', 'max_risk' => $M['risk'], 'note' => mb_substr($plain, 0, 300), 'source' => 'autopilot', 'no_llm' => true, 'no_anchor' => true]);
        } else {
            $have = $base ? 0 : Demo::amountOf($client, $d['mint']);
            if ($have <= 0) {
                return ['outcome' => 'skipped', 'status' => 'warn', 'note' => '**Not sold:** the account holds none of this token.'];
            }
            $s = $ctx->begin('trade', 'Selling ' . $sym . ' in the practice account');
            $res = Agent::run('swap', null, ['kind' => 'swap', 'client' => $client, 'mode' => 'demo', 'in' => $d['mint'], 'out' => 'SOL', 'amount' => $have, 'actor' => 'autopilot', 'note' => mb_substr($plain, 0, 300), 'source' => 'autopilot', 'no_llm' => true, 'no_anchor' => true]);
        }
        if (!$res['ok']) {
            $ctx->end($s, 'error', 'The swap failed: ' . $res['error']);
            return ['outcome' => 'error', 'status' => 'warn', 'note' => '**Not done:** the trade failed.'];
        }
        $rep = $res['report'];
        $failed = [];
        foreach ($rep['checks'] as $c) {
            if ($c['status'] === 'fail') {
                $failed[] = label_lc($c['label']);
            }
        }
        if ($rep['data']['decision'] === 'EXECUTE') {
            $ctx->end($s, 'ok', $d['action'] === 'buy' ? 'Bought' : 'Sold');
            return ['outcome' => $d['action'] === 'buy' ? 'bought' : 'sold', 'status' => 'pass', 'id' => $rep['id'], 'note' => ($d['action'] === 'buy' ? '**Bought** through Check before you buy, which checks a token before it buys.' : '**Sold.**') . ' [Swap report](/r/' . $rep['id'] . ').'];
        }
        $ctx->end($s, 'warn', 'Stopped by Check before you buy' . ($failed ? ': ' . implode(', ', $failed) : ''));
        return ['outcome' => 'vetoed', 'status' => 'warn', 'id' => $rep['id'], 'failed' => $failed, 'note' => '**Stopped by the safety checks of Check before you buy**' . ($failed ? ' (' . implode(', ', $failed) . ')' : '') . '. [Swap report](/r/' . $rep['id'] . ').'];
    }

    // The practice account as tagged facts for the model.
    private static function accountBook(Ctx $ctx, array &$state): array
    {
        $L = $ctx->L;
        $M = $state['mandate'];
        $p = Demo::portfolio($state['client']);
        $src = $L->addSource('Your practice account', '/account', $p);
        $msrc = $L->addSource('Your mandate', '/account', $M);
        $L->add($src, 'Practice account total value', round($p['total'], 2), 'usd', 'total');
        $L->add($msrc, 'Order size per buy', (float) $M['max_trade_sol'], 'sol', 'max_trade_sol');
        $L->add($msrc, 'Maximum token positions', (int) $M['max_positions'], 'count', 'max_positions');
        $L->add($msrc, 'Mandate stop loss', (float) $M['stop_loss'], 'pct_abs', 'stop_loss');
        $L->add($msrc, 'Mandate take profit', (float) $M['take_profit'], 'pct_abs', 'take_profit');
        $tail = ['Risk allowed: ' . ($M['risk'] === 'Low' ? 'Low only' : 'Low and Moderate') . '.'];
        foreach ($p['items'] as $i => $it) {
            $sym = $it['symbol'];
            $L->prefix = $sym . ': ';
            $L->add($src, 'amount held', $it['amount'], $it['mint'] === Solana::WSOL ? 'sol' : 'amount', 'items.' . $i . '.amount');
            $L->add($src, 'value', $it['value'] !== null ? round($it['value'], 2) : null, 'usd', 'items.' . $i . '.value');
            if (!in_array($it['mint'], [Solana::WSOL, Solana::USDC, Solana::USDT], true)) {
                $state['seen'][$it['mint']] = $sym;
                $state['open'][$it['mint']] = $sym;
                $L->add($src, 'result against cost', $it['pnl'] !== null ? round($it['pnl'], 2) : null, 'usd', 'items.' . $i . '.pnl');
                $L->add($src, '24h change', $it['chg24'] !== null ? round($it['chg24'], 2) : null, 'pct', 'items.' . $i . '.chg24');
                $tail[] = $sym . ' (mint ' . $it['mint'] . ') is held.';
            }
            $L->prefix = '';
        }
        return ['head' => 'Your practice account and mandate', 'tail' => $tail];
    }

    // ---------- Tools ----------

    private static function runTool(Ctx $ctx, string $name, array $a, array &$state): array
    {
        $L = $ctx->L;
        $from = $L->count();
        $L->prefix = '';
        $ctx->tag = '';
        $extra = [];
        try {
            switch ($name) {
                case 'get_book':
                    $extra = !empty($state['client']) ? self::accountBook($ctx, $state) : self::book($ctx, $state);
                    break;
                case 'get_regime':
                case 'get_funding':
                    $reg = Registry::get($name === 'get_regime' ? 'regime' : 'derivs');
                    if (!$reg) {
                        return ['ok' => false, 'text' => 'This tool is not available.'];
                    }
                    $T = $reg['class']::collect($ctx, ['arg' => isset($a['token']) ? (string) $a['token'] : '']);
                    $L->prefix = '';
                    if (!$T['ok']) {
                        $extra = ['error' => 'The tool failed: ' . $T['error']];
                        break;
                    }
                    $chk = [];
                    foreach ($T['checks'] as $c) {
                        $chk[] = $c['label'] . ': ' . strtoupper($c['status']) . '. ' . Markdown::plain($c['detail']);
                    }
                    $extra = ['head' => $reg['label'], 'tail' => array_slice($chk, 0, 8), 'max' => 30];
                    break;
                case 'get_candidates':
                    $extra = self::candidates($ctx, $state);
                    break;
                case 'get_market':
                    $extra = self::market($ctx);
                    break;
                case 'get_news':
                    $extra = self::news($ctx, isset($a['coin_id']) ? (string) $a['coin_id'] : '');
                    break;
                case 'investigate_token':
                    $extra = self::investigate($ctx, isset($a['token']) ? (string) $a['token'] : '', $state);
                    break;
                case 'get_price_history':
                    $extra = self::history($ctx, isset($a['token']) ? (string) $a['token'] : '', isset($a['hours']) ? (int) $a['hours'] : 72, $state);
                    break;
                default:
                    return ['ok' => false, 'text' => 'Unknown tool ' . $name];
            }
        } catch (\Throwable $e) {
            $extra = ['error' => 'The tool failed: ' . $e->getMessage()];
        }
        $L->prefix = '';
        $ctx->tag = '';
        if (isset($extra['error'])) {
            return ['ok' => false, 'text' => $extra['error']];
        }
        $lines = isset($extra['lines']) ? $extra['lines'] : self::facts($L, $from, isset($extra['max']) ? $extra['max'] : 40);
        $text = (isset($extra['head']) ? $extra['head'] . "\n" : '') . "Facts (TAG | label | value):\n" . implode("\n", $lines) . (!empty($extra['tail']) ? "\n" . implode("\n", $extra['tail']) : '');
        return ['ok' => true, 'text' => $text];
    }

    // New ledger entries since $from as tagged lines, the deciding ones first.
    private static function facts(Ledger $L, int $from, int $max): array
    {
        $lines = [];
        $i = 0;
        foreach ($L->evidence() as $e) {
            if (++$i <= $from) {
                continue;
            }
            if ($e['unit'] === 'text' && mb_strlen($e['display']) > 120) {
                continue;
            }
            $key = preg_match('/(Price|liquidity|volume|Risk score|Market cap|top 10|impact|Round-trip|authority|1h|24h|7d|Failed checks|Caution checks|honeypot|age|change|move|cash|Open|Order size)/i', $e['label']);
            $lines[] = [$key ? 0 : 1, $i, $e['id'] . ' | ' . $e['label'] . ' | ' . $e['display']];
        }
        usort($lines, function ($a, $b) {
            return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
        });
        return array_column(array_slice($lines, 0, $max), 2);
    }

    private static function book(Ctx $ctx, array &$state): array
    {
        $L = $ctx->L;
        $R = Trade::rules();
        $st = Trader::state('ai');
        $open = Db::all("SELECT * FROM trader_positions WHERE status = 'open' AND book = 'ai' ORDER BY entry_at");
        $closed = Db::all("SELECT sol_in, exit_sol FROM trader_positions WHERE status = 'closed' AND book = 'ai'");
        $wins = 0;
        $pnl = 0.0;
        foreach ($closed as $c) {
            $r = (float) $c['exit_sol'] - (float) $c['sol_in'];
            $pnl += $r;
            $wins += $r > 0 ? 1 : 0;
        }
        $src = $L->addSource('AI trading book', '/trader', ['state' => $st, 'open' => $open, 'closed' => count($closed), 'wins' => $wins, 'realized' => round($pnl, 6), 'rules' => $R]);
        $L->add($src, 'AI book cash', round($st['cash'], 4), 'sol', 'state.cash');
        $L->add($src, 'AI book order size', $st['size'], 'sol', 'state.size');
        $L->add($src, 'AI book open positions', (int) $st['open'], 'count', 'state.open');
        $L->add($src, 'Max open positions', (int) $R['max_open'], 'count', 'rules.max_open');
        $L->add($src, 'Closed AI trades', count($closed), 'count', 'closed');
        if ($closed) {
            $L->add($src, 'Winning AI trades', $wins, 'count', 'wins');
            $L->add($src, 'AI book realized result', round($pnl, 4), 'sol', 'realized');
        }
        $L->add($src, 'Stop-loss rule', $R['stop_loss'], 'pct_abs', 'rules.stop_loss');
        $L->add($src, 'Take-profit rule', $R['take_profit'], 'pct_abs', 'rules.take_profit');
        $L->add($src, 'Max hold rule', $R['max_hold_h'], 'hours', 'rules.max_hold_h');
        $tail = [];
        if ($open) {
            $px = $ctx->cg->get(CoinGecko::sOnchainPrice(array_column($open, 'mint')));
            foreach ($open as $k => $p) {
                $sym = Token::stripNums(strtoupper((string) $p['symbol']));
                $state['seen'][$p['mint']] = $sym;
                $state['open'][$p['mint']] = $sym;
                $L->prefix = $sym . ': ';
                $eE = $L->add($src, 'entry price', (float) $p['entry_price'], 'usd', 'open.' . $k . '.entry_price');
                $L->derive('hours held', round((time() - (int) $p['entry_at']) / 3600, 1), 'hours', 'Now minus the entry time', [], ['call' => $src, 'path' => 'open.' . $k . '.entry_at']);
                $now = $px['ok'] ? num(dig($px['json'], 'data.attributes.token_prices.' . $p['mint'])) : null;
                $eN = $L->add($px['call'], 'price now', $now, 'usd', 'data.attributes.token_prices.' . $p['mint']);
                if ($eN && (float) $p['entry_price'] > 0) {
                    $L->derive('move since entry', round(($now / (float) $p['entry_price'] - 1) * 100, 2), 'pct', 'Price now divided by the entry price, minus 1', [$eN, $eE]);
                }
                $L->prefix = '';
                $tail[] = $sym . ' (mint ' . $p['mint'] . ') was bought on this thesis: ' . ($p['thesis'] ? '"' . $p['thesis'] . '"' : 'none recorded');
            }
        } else {
            $tail[] = 'The book has no open positions.';
        }
        return ['head' => 'AI trading book (paper)', 'tail' => $tail];
    }

    private static function candidates(Ctx $ctx, array &$state): array
    {
        $L = $ctx->L;
        $c = Trader::candidates($ctx, 'ai');
        $L->derive('Candidates screened', (int) $c['screened'], 'count', 'Mints from trending pools, scout keeps, smart-money buys and narrative leaders, before the pre-screen', []);
        $L->derive('Candidates that passed the pre-screen', count($c['list']), 'count', 'Mints that met the liquidity, volume, momentum and age floors', []);
        $tail = [];
        foreach (array_slice($c['list'], 0, 8) as $x) {
            $sym = Token::stripNums(strtoupper((string) $x['symbol']));
            $state['seen'][$x['mint']] = $sym;
            $L->prefix = $sym . ': ';
            $p = 'data[address=' . $x['mint'] . '].attributes';
            $L->add($x['call'], 'liquidity', $x['liq'], 'usd_c', $p . '.total_reserve_in_usd');
            $L->add($x['call'], '24h volume', $x['vol'], 'usd_c', $p . '.volume_usd.h24');
            $L->add($x['call'], '1h move', $x['c1'], 'pct', 'included[top pool].attributes.price_change_percentage.h1');
            $L->add($x['call'], '24h move', $x['c24'], 'pct', 'included[top pool].attributes.price_change_percentage.h24');
            $L->add($x['call'], 'pool age', round($x['age'], 1), 'hours', 'included[top pool].attributes.pool_created_at');
            $L->prefix = '';
            $tail[] = $sym . ': mint ' . $x['mint'] . ', found by ' . $x['source'];
        }
        if (!$c['list']) {
            $tail[] = 'No candidate passed the pre-screen right now. Buying nothing is the expected decision.';
        }
        return ['head' => 'Candidates for the AI book', 'tail' => $tail, 'max' => 60];
    }

    private static function market(Ctx $ctx): array
    {
        $L = $ctx->L;
        $r = $ctx->cg->batch([
            'global' => CoinGecko::sGlobal(),
            'movers' => CoinGecko::sGainersLosers(),
            'trending' => ['path' => '/search/trending', 'ttl' => 300, 'label' => 'Trending coins in CoinGecko searches', 'docs' => 'trending-search'],
            'sol' => ['path' => '/simple/price', 'params' => ['ids' => 'solana', 'vs_currencies' => 'usd', 'include_24hr_change' => 'true'], 'ttl' => 60, 'label' => 'SOL price', 'docs' => 'simple-price'],
        ]);
        if ($r['sol']['ok']) {
            $L->add($r['sol']['call'], 'SOL price', num(dig($r['sol']['json'], 'solana.usd')), 'usd', 'solana.usd');
            $L->add($r['sol']['call'], 'SOL 24h change', num(dig($r['sol']['json'], 'solana.usd_24h_change')), 'pct', 'solana.usd_24h_change');
        }
        if ($r['global']['ok']) {
            $g = $r['global']['json'];
            $L->add($r['global']['call'], 'Total crypto market cap', num(dig($g, 'data.total_market_cap.usd')), 'usd_c', 'data.total_market_cap.usd');
            $L->add($r['global']['call'], 'Total market cap 24h change', num(dig($g, 'data.market_cap_change_percentage_24h_usd')), 'pct', 'data.market_cap_change_percentage_24h_usd');
            $L->add($r['global']['call'], 'Bitcoin dominance', num(dig($g, 'data.market_cap_percentage.btc')), 'pct_abs', 'data.market_cap_percentage.btc');
        }
        if ($r['movers']['ok']) {
            foreach (['top_gainers' => 'Top gainer', 'top_losers' => 'Top loser'] as $side => $lab) {
                foreach (array_slice((array) dig($r['movers']['json'], $side, []), 0, 4) as $i => $c) {
                    $L->add($r['movers']['call'], $lab . ' ' . strtoupper((string) $c['symbol']) . ', 24h change', num(isset($c['usd_24h_change']) ? $c['usd_24h_change'] : null), 'pct', $side . '.' . $i . '.usd_24h_change');
                }
            }
        }
        if ($r['trending']['ok']) {
            foreach (array_slice((array) dig($r['trending']['json'], 'coins', []), 0, 6) as $i => $c) {
                $it = $c['item'];
                $L->add($r['trending']['call'], 'Trending ' . strtoupper((string) $it['symbol']) . ' (' . $it['id'] . '), 24h change', num(dig($it, 'data.price_change_percentage_24h.usd')), 'pct', 'coins.' . $i . '.item.data.price_change_percentage_24h.usd');
            }
        }
        return ['head' => 'Crypto market from CoinGecko', 'max' => 40];
    }

    private static function news(Ctx $ctx, string $coin): array
    {
        $L = $ctx->L;
        $params = ['per_page' => 10, 'page' => 1];
        if ($coin !== '' && preg_match('/^[a-z0-9-]{2,60}$/', $coin)) {
            $params['coin_id'] = $coin;
        }
        $r = $ctx->cg->get(['path' => '/news', 'params' => $params, 'ttl' => 300, 'label' => 'CoinGecko news' . (isset($params['coin_id']) ? ' for ' . $params['coin_id'] : ''), 'docs' => 'news']);
        if (!$r['ok']) {
            return ['error' => 'CoinGecko news did not answer: ' . $r['error']];
        }
        $lines = [];
        foreach (array_slice((array) $r['json'], 0, 8) as $i => $n) {
            if (empty($n['title']) || empty($n['posted_at'])) {
                continue;
            }
            $ts = strtotime($n['posted_at']);
            if ($ts < time() - 7 * 86400) {
                continue;
            }
            $title = str_replace(["\u{2014}", "\u{2013}"], [', ', '-'], (string) $n['title']);
            $eT = $L->add($r['call'], 'Headline from ' . (isset($n['source_name']) ? $n['source_name'] : 'a news source'), mb_substr($title, 0, 160), 'text', $i . '.title');
            $eA = $L->derive('Headline age', round((time() - $ts) / 3600, 1), 'hours', 'Now minus the time the headline was posted', [$eT], ['call' => $r['call'], 'path' => $i . '.posted_at']);
            $rel = array_slice((array) (isset($n['related_coin_ids']) ? $n['related_coin_ids'] : []), 0, 4);
            $lines[] = $eT . ' | headline, ' . $L->d($eA) . ' old [' . $eA . ']' . ($rel ? ', coins: ' . implode(', ', $rel) : '') . ' | ' . $title;
        }
        if (!$lines) {
            $lines[] = 'No headline from the last week.';
        }
        return ['head' => 'CoinGecko news' . (isset($params['coin_id']) ? ' about ' . $params['coin_id'] : ''), 'lines' => $lines];
    }

    private static function resolve(Ctx $ctx, string $q, array $state)
    {
        $q = trim(preg_replace('/^\$/', '', $q));
        if (is_sol_address($q)) {
            return ['mint' => $q, 'symbol' => isset($state['seen'][$q]) ? $state['seen'][$q] : ''];
        }
        foreach ($state['seen'] as $m => $s) {
            if (strtoupper($s) === strtoupper($q)) {
                return ['mint' => $m, 'symbol' => $s];
            }
        }
        if ($q === '') {
            return null;
        }
        $t = Resolver::resolveTerm($q, $ctx);
        if ($t['type'] === 'choose') {
            $o = $t['options'][0];
            return ['mint' => $o['mint'], 'symbol' => $o['symbol']];
        }
        return $t['type'] === 'token' ? ['mint' => $t['mint'], 'symbol' => isset($t['symbol']) ? $t['symbol'] : ''] : null;
    }

    private static function investigate(Ctx $ctx, string $q, array &$state): array
    {
        $L = $ctx->L;
        $t = self::resolve($ctx, $q, $state);
        if (!$t) {
            return ['error' => 'Could not resolve the token ' . $q . '.'];
        }
        $sym = Token::stripNums(strtoupper((string) $t['symbol']));
        $L->prefix = $sym !== '' ? $sym . ': ' : '';
        $ctx->tag = $sym;
        $from = $L->count();
        $T = Token::collect($ctx, $t['mint'], ['light' => true]);
        $L->prefix = '';
        $ctx->tag = '';
        if (!$T['ok']) {
            return ['error' => 'Token check failed: ' . (isset($T['error']) ? $T['error'] : 'no data')];
        }
        $sym = Token::stripNums(strtoupper((string) $T['subject']['symbol']));
        $state['seen'][$t['mint']] = $sym;
        $checks = [];
        $passed = [];
        foreach ($T['checks'] as $c) {
            if ($c['status'] === 'pass') {
                $passed[] = $c['label'];
            } elseif ($c['status'] !== 'unknown') {
                $checks[] = $c['label'] . ': ' . strtoupper($c['status']) . '. ' . Markdown::plain($c['detail']);
            }
        }
        if ($passed) {
            $checks[] = 'Passed: ' . implode(', ', $passed) . '.';
        }
        return [
            'head' => 'Token check of ' . $sym . ' (mint ' . $t['mint'] . '): ' . $T['risk']['level'] . ' risk',
            'lines' => self::facts($L, $from, 26),
            'tail' => array_merge(['Checks:'], array_slice($checks, 0, 8)),
        ];
    }

    private static function history(Ctx $ctx, string $q, int $hours, array &$state): array
    {
        $L = $ctx->L;
        $t = self::resolve($ctx, $q, $state);
        if (!$t) {
            return ['error' => 'Could not resolve the token ' . $q . '.'];
        }
        $hours = $hours <= 24 ? 24 : ($hours <= 72 ? 72 : 168);
        $sym = Token::stripNums(strtoupper((string) $t['symbol'])) ?: short_addr($t['mint']);
        $r = $ctx->cg->get(CoinGecko::sOhlcv($t['mint'], 'hour', 1, $hours));
        if (!$r['ok']) {
            return ['error' => 'CoinGecko OHLCV did not answer: ' . $r['error']];
        }
        $rows = (array) dig($r['json'], 'data.attributes.ohlcv_list', []);
        if (count($rows) < 3) {
            return ['error' => 'Not enough hourly candles for ' . $sym . '.'];
        }
        $n = count($rows);
        $hi = 0;
        $lo = 0;
        foreach ($rows as $k => $row) {
            $hi = (float) $row[2] > (float) $rows[$hi][2] ? $k : $hi;
            $lo = (float) $row[3] < (float) $rows[$lo][3] ? $k : $lo;
        }
        $L->prefix = $sym . ': ';
        $eO = $L->add($r['call'], 'open ' . $n . ' hours ago', (float) $rows[$n - 1][1], 'usd', 'data.attributes.ohlcv_list.' . ($n - 1) . '.1');
        $eC = $L->add($r['call'], 'last hourly close', (float) $rows[0][4], 'usd', 'data.attributes.ohlcv_list.0.4');
        $eH = $L->add($r['call'], 'high over the window', (float) $rows[$hi][2], 'usd', 'data.attributes.ohlcv_list.' . $hi . '.2');
        $L->add($r['call'], 'low over the window', (float) $rows[$lo][3], 'usd', 'data.attributes.ohlcv_list.' . $lo . '.3');
        $L->derive('hours since the high', $hi, 'hours', 'Hourly candles after the one with the high', [$eH], ['call' => $r['call'], 'path' => 'data.attributes.ohlcv_list.' . $hi . '.0']);
        if ((float) $rows[$n - 1][1] > 0) {
            $L->derive('change over the window', round(((float) $rows[0][4] / (float) $rows[$n - 1][1] - 1) * 100, 2), 'pct', 'Last close divided by the first open, minus 1', [$eC, $eO]);
        }
        if ((float) $rows[$hi][2] > 0) {
            $L->derive('distance from the high', round(((float) $rows[0][4] / (float) $rows[$hi][2] - 1) * 100, 2), 'pct', 'Last close divided by the high, minus 1', [$eC, $eH]);
        }
        $L->prefix = '';
        return ['head' => 'Hourly price history of ' . $sym . ' over ' . $n . ' candles'];
    }

    // ---------- Draft handling ----------

    private static function parse($text)
    {
        $text = trim((string) $text);
        $a = strpos($text, '{');
        $b = strrpos($text, '}');
        if ($a === false || $b === false || $b <= $a) {
            return null;
        }
        $j = json_decode(substr($text, $a, $b - $a + 1), true);
        return is_array($j) && (isset($j['view']) || isset($j['decisions'])) ? $j : null;
    }

    private static function clean($s): string
    {
        $s = is_string($s) ? $s : '';
        return mb_substr(trim(str_replace(["\u{2014}", "\u{2013}", "\u{2011}", "\u{2010}"], [', ', '-', '-', '-'], $s)), 0, 900);
    }

    private static function normalize(array $j, array $state): array
    {
        $out = [];
        $keys = [];
        foreach (array_slice(isset($j['decisions']) && is_array($j['decisions']) ? $j['decisions'] : [], 0, 8) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $action = strtolower(trim(isset($d['action']) ? (string) $d['action'] : ''));
            if (!in_array($action, ['buy', 'sell', 'hold'], true)) {
                continue;
            }
            $mint = trim(isset($d['mint']) ? (string) $d['mint'] : '');
            $sym = Token::stripNums(strtoupper(trim(str_replace('$', '', isset($d['symbol']) ? (string) $d['symbol'] : ''))));
            if (!is_sol_address($mint)) {
                $mint = '';
                foreach ($state['seen'] as $m => $s) {
                    if ($sym !== '' && strtoupper($s) === $sym) {
                        $mint = $m;
                        break;
                    }
                }
            }
            if ($mint === '' || isset($keys[$mint])) {
                continue;
            }
            $keys[$mint] = true;
            if (isset($state['seen'][$mint])) {
                $sym = $state['seen'][$mint];
            }
            $out[] = ['action' => $action, 'mint' => $mint, 'symbol' => $sym, 'thesis' => self::clean(isset($d['thesis']) ? $d['thesis'] : '')];
        }
        return $out;
    }

    // Parts that fail the evidence check, keyed 'view' or the decision index, with the figures that failed.
    private static function audit(string $view, array $dec, Ledger $L): array
    {
        $bad = [];
        if ($view !== '') {
            $v = Verifier::check($view, $L);
            if (!$v['ok']) {
                $bad['view'] = $v['flagged'];
            }
        }
        foreach ($dec as $i => $d) {
            $v = Verifier::check($d['thesis'], $L);
            if (!$v['ok'] || $d['thesis'] === '' || ($d['action'] !== 'hold' && $v['total'] === 0)) {
                $bad[$i] = $v['ok'] ? [] : $v['flagged'];
            }
        }
        return $bad;
    }

    // The thesis as stored on the position: tags removed, since they point into this run's ledger.
    private static function plainThesis(string $t): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\s*\[E\d+\]/', '', Markdown::plain($t))));
    }
}
