<?php
namespace Proofhound;

use Proofhound\Skills\Ask;
use Proofhound\Skills\Backtest;
use Proofhound\Skills\Brief;
use Proofhound\Skills\Compare;
use Proofhound\Skills\Depeg;
use Proofhound\Skills\Guard;
use Proofhound\Skills\Move;
use Proofhound\Skills\Narrative;
use Proofhound\Skills\News;
use Proofhound\Skills\PostMortem;
use Proofhound\Skills\Scout;
use Proofhound\Skills\Token;
use Proofhound\Skills\AiTrade;
use Proofhound\Skills\Trade;
use Proofhound\Skills\Wallet;

// The agent loop: read the request, pick a skill, gather evidence, score,
// write, verify every figure, save, and sign a receipt on Solana.
class Agent
{
    // The three answers of Check before you buy, as they read in a report title.
    const GUARD_WORDS = ['ALLOW' => 'looks OK', 'WARN' => 'be careful', 'BLOCK' => 'do not buy'];

    public static function intent(string $q): string
    {
        $base = self::baseIntent($q);
        if ($base === 'token' && Llm::available() && Ask::looksLikeQuestion($q)) {
            return 'ask';
        }
        return $base;
    }

    public static function baseIntent(string $q): string
    {
        $l = strtolower($q);
        if (preg_match('/\bai[ -]?(trad(e|er|ing)|robot)\b/', $l)) {
            return 'aitrade';
        }
        $rk = Skills\Registry::intent($q);
        if ($rk) {
            return $rk;
        }
        if (preg_match('/\b(back-?test(ing)?|time machine|would (the )?(trader|agent|proofhound|robot) have|test (the )?(robot\'?s? )?rules)\b/', $l)) {
            return 'backtest';
        }
        if (preg_match('/\b(post-?mortem|what happened to|why did .* (rug|die|collapse|crash)|why (it|did it) crash(ed)?)\b/', $l)) {
            return 'postmortem';
        }
        if (preg_match('/\b(news|headlines?)\b/', $l)) {
            return 'news';
        }
        if (preg_match('/\b(narratives?|rotation|sectors? (heating|rotating)|hot sectors?|which sectors?|hot themes?|themes? (are )?heating( up)?)\b/', $l)) {
            return 'narrative';
        }
        if (preg_match('/\b(de-?peg|depeg|peg check|stablecoins? (check|peg)|lst peg|liquid staking peg)\b/', $l)) {
            return 'depeg';
        }
        if (preg_match('/\b(guard|swap|pre-?trade|price check|quote check|safe to buy|check before (i|you) buy|check a buy)\b/', $l) || preg_match('/\bbuy\s+[\d.]+\s*sol\b/', $l) || preg_match('/\bcheck (a )?[\d.]+\s*sol buy\b/', $l)) {
            return 'guard';
        }
        if (preg_match('/\b(vs\.?|versus|compare|against)\b/', $l) || preg_match('/\bwhich is (safer|better)\b/', $l)) {
            return 'compare';
        }
        if (preg_match('/\b(brief|briefing|market (overview|update|today)|solana today|state of solana|what\'?s happening|today\'?s summary)\b/', $l)) {
            return 'brief';
        }
        if (preg_match('/\b(scout|new pools?|fresh pools?|new launch(es)?|launches|new tokens?|just launched)\b/', $l)) {
            return 'scout';
        }
        if (preg_match('/\b(wallet|portfolio|treasury|holdings|my bags|x-?ray)\b/', $l)) {
            return 'wallet';
        }
        if (preg_match('/\b(why|pump(ed|ing|s)?|dump(ed|ing|s)?|mov(e|ed|es|ing)|rall(y|ied|ying)|crash(ed|ing)?|spik(e|ed|ing)|surg(e|ed|ing)|drop(ped|ping)?|tank(ed|ing)?|moon(ed|ing)?|bleed(ing)?|nuk(e|ed))\b/', $l)) {
            return 'move';
        }
        return 'token';
    }

    // Why a person-started AI robot or autopilot run is refused right now, or null when it may run (and is counted).
    public static function heavyRefusal(string $intent): ?string
    {
        if (!Llm::available()) {
            return 'The AI robot needs an AI model, and this server has none configured.';
        }
        if ($intent === 'autopilot') {
            return Db::allowKey('autopilot-global', (int) env('AUTOPILOT_WEB_PER_HOUR', 12), 3600) ? null : 'The autopilot has run often in the last hour. Give it a few minutes.';
        }
        $last = (int) Db::kvGet('last_ai_trader', 0);
        if ($last > time() - 600) {
            return 'The AI robot decided ' . ago($last) . '. It runs on its own every ' . (int) env('AI_TRADER_INTERVAL_MIN', 60) . ' minutes; open the latest decision on the AI trader page.';
        }
        if (!Db::allowKey('aitrade-global', (int) env('AI_TRADER_WEB_PER_HOUR', 4), 3600)) {
            return 'The AI robot has been run often in the last hour. It keeps running on its own every ' . (int) env('AI_TRADER_INTERVAL_MIN', 60) . ' minutes.';
        }
        Db::kvSet('last_ai_trader', time());
        return null;
    }

    public static function run(string $q, $emit = null, array $opt = []): array
    {
        $t0 = microtime(true);
        $ctx = new Ctx($emit);
        $L = $ctx->L;
        $id = rid(5);
        $ctx->runId = $id;
        $q = trim(mb_substr($q, 0, 300));
        $intent = isset($opt['kind']) ? $opt['kind'] : self::intent($q);

        // The AI robot and the autopilot run a language model in a loop. However a person reaches them (a button,
        // free text such as "ai trader", MCP, a paid report, the bot), they share one small hourly budget.
        if (in_array($intent, ['aitrade', 'autopilot'], true) && empty($opt['guarded']) && !in_array(isset($opt['source']) ? $opt['source'] : 'web', ['cron', 'cli', 'test'], true)) {
            $why = self::heavyRefusal($intent);
            if ($why !== null) {
                $ctx->emit('error', ['message' => $why]);
                return ['ok' => false, 'error' => $why];
            }
        }

        $s = $ctx->begin('plan', 'Reading the request');
        $T = null;
        $kind = $intent;
        $reg = Skills\Registry::get($intent);
        if ($reg) {
            $arg = isset($opt['arg']) ? trim((string) $opt['arg']) : Skills\Registry::argFrom($q, $reg);
            $ropt = ['arg' => $arg, 'standalone' => true] + $opt;
            if ($arg !== '' && is_sol_address($arg)) {
                $ropt += ['mint' => $arg, 'address' => $arg];
            }
            // A portfolio skill with no wallet named works on the visitor's practice account.
            if ($reg['needs'] === 'wallet' && $arg === '' && empty($ropt['holdings']) && !empty($opt['client']) && Demo::has($opt['client'])) {
                $ropt['holdings'] = Demo::holdingsForSkill($opt['client']);
                $ropt['label'] = 'Practice account';
            }
            if ($arg === '' && $reg['needs'] !== 'none' && empty($reg['optional']) && empty($ropt['holdings'])) {
                $what = ['token' => 'a ticker or mint', 'coin' => 'a ticker or coin', 'wallet' => 'a wallet address', 'query' => 'what to look at'];
                $msg = $reg['label'] . ' needs ' . $what[$reg['needs']] . ($reg['example'] !== '' ? ', for example "' . $reg['example'] . '"' : '') . '.';
                $ctx->end($s, 'error', $msg);
                $ctx->emit('error', ['message' => $msg]);
                return ['ok' => false, 'error' => $msg];
            }
            $ctx->end($s, 'ok', $reg['plan']);
            $T = $reg['class']::collect($ctx, $ropt);
        } elseif ($intent === 'scout') {
            $ctx->end($s, 'ok', 'Plan: screen the newest Solana pools, read each mint on Solana, apply the scout rules, write a brief.');
            $T = Scout::collect($ctx, !isset($opt['only_new']) || $opt['only_new']);
        } elseif ($intent === 'ask') {
            if (!Llm::available() && empty($opt['chat'])) {
                $intent = $kind = 'token';
                $ctx->end($s, 'ok', 'No language model is configured, so the question is answered with a token check.');
                $target = Resolver::resolve($q, $ctx);
                if ($target['type'] !== 'token') {
                    $msg = isset($target['note']) ? $target['note'] : 'Name a Solana token in the question.';
                    $ctx->emit('error', ['message' => $msg]);
                    return ['ok' => false, 'error' => $msg];
                }
                $T = Token::collect($ctx, $target['mint']);
            } else {
                $ctx->end($s, 'ok', !empty($opt['chat']) ? 'Plan: pick the agents that fit the question, run them, then answer from the tagged facts they return.' : 'Plan: let the language model choose which Proofhound tools to call, then answer from the tagged facts they return.');
                $T = Ask::collect($ctx, $q, $opt);
            }
        } elseif ($intent === 'trade') {
            if (isset($opt['action']) && $opt['action'] === 'sell') {
                $ctx->end($s, 'ok', 'Plan: re-price open position #' . (int) $opt['position']['id'] . ' in ' . $opt['position']['symbol'] . ' and apply the exit rules.');
                $T = Trade::collectSell($ctx, $opt['position'], $opt);
            } else {
                $ctx->end($s, 'ok', 'Plan: token check on ' . short_addr($opt['mint']) . ', price the exact order on Jupiter, apply the entry rules, then buy or skip.');
                $T = Trade::collectBuy($ctx, $opt['mint'], $opt);
            }
        } elseif ($intent === 'autopilot') {
            $ctx->end($s, 'ok', 'Plan: apply the mandate\'s stop loss and take profit, then let the AI read the practice account and the market through CoinGecko tools and decide; every buy goes through the guarded swap.');
            $T = AiTrade::collect($ctx, $opt);
        } elseif ($intent === 'aitrade') {
            $ctx->end($s, 'ok', 'Plan: let the language model read the AI book, the candidates, the market and the news through CoinGecko tools, check its view and every thesis against the evidence, then send each buy through due diligence and the entry rules.');
            $T = AiTrade::collect($ctx, $opt);
        } elseif ($intent === 'smart') {
            $ctx->end($s, 'ok', 'Plan: find the largest recent buyers of trending Solana tokens, vet each wallet with CoinGecko wallet PnL, follow the ones with a real record.');
            $T = Smart::collect($ctx);
        } elseif ($intent === 'news') {
            $addr = !empty($opt['address']) ? $opt['address'] : Resolver::extractAddress($q);
            $ctx->end($s, 'ok', $addr ? 'Plan: price the wallet ' . short_addr($addr) . '\'s holdings, read the latest CoinGecko news, match headlines to holdings and measure each move since the headline.' : 'Plan: read the latest CoinGecko news, match headlines to trending coins and top movers, measure each move since the headline.');
            $T = News::collect($ctx, $addr);
        } elseif ($intent === 'narrative') {
            $ctx->end($s, 'ok', 'Plan: rank CoinGecko categories and onchain categories by 24h moves, pick the narratives heating up on Solana, screen their top tokens.');
            $T = Narrative::collect($ctx);
        } elseif ($intent === 'depeg') {
            $ctx->end($s, 'ok', 'Plan: price Solana stablecoins and liquid staking tokens three ways (CoinGecko, Pyth, a real Jupiter sale) and compare with their fair value.');
            $T = Depeg::collect($ctx);
        } elseif ($intent === 'brief') {
            $ctx->end($s, 'ok', 'Plan: rank movers among large Solana coins, check sector moves, screen trending pools on Solana, collect Solana news, write the brief.');
            $T = Brief::collect($ctx);
        } elseif ($intent === 'compare') {
            $terms = !empty($opt['mints']) ? $opt['mints'] : Compare::terms($q);
            if (count($terms) < 2) {
                $msg = 'Name two or three tokens to compare, for example "BONK vs WIF".';
                $ctx->end($s, 'error', $msg);
                $ctx->emit('error', ['message' => $msg]);
                return ['ok' => false, 'error' => $msg];
            }
            $targets = [];
            $notes = [];
            foreach ($terms as $term) {
                $t = is_sol_address($term) ? Resolver::resolveAddress($term, $ctx) : Resolver::resolveTerm($term, $ctx);
                if ($t['type'] === 'choose') {
                    $o = $t['options'][0];
                    $t = ['type' => 'token', 'mint' => $o['mint'], 'symbol' => $o['symbol']];
                    $notes[] = 'For ' . strtoupper($term) . ' the most liquid Solana token was used (' . short_addr($o['mint']) . ').';
                }
                if ($t['type'] !== 'token') {
                    $msg = 'Could not resolve "' . $term . '" to a Solana token. ' . (isset($t['note']) ? $t['note'] : '');
                    $ctx->end($s, 'error', $msg);
                    $ctx->emit('error', ['message' => $msg]);
                    return ['ok' => false, 'error' => $msg];
                }
                $sym = isset($t['symbol']) ? $t['symbol'] : (is_sol_address($term) ? '' : $term);
                if ($sym === '') {
                    // A bare mint: take its ticker from CoinGecko (cached, and reused by the due diligence).
                    $tk = (new CoinGecko(null))->get(CoinGecko::sToken($t['mint']));
                    $sym = $tk['ok'] ? (string) dig($tk['json'], 'data.attributes.symbol') : '';
                }
                $targets[] = ['mint' => $t['mint'], 'symbol' => $sym];
            }
            $ctx->end($s, 'ok', 'Plan: run a token check on ' . count($targets) . ' tokens, then compare them metric by metric. ' . implode(' ', $notes));
            $T = Compare::collect($ctx, $targets);
        } elseif ($intent === 'guard') {
            $amount = isset($opt['amount']) ? (float) $opt['amount'] : (preg_match('/([\d]+(?:\.\d+)?)\s*sol\b/i', $q, $am) ? (float) $am[1] : 1.0);
            $target = !empty($opt['mint']) ? ['type' => 'token', 'mint' => $opt['mint']] : Resolver::resolve(preg_replace('/([\d]+(?:\.\d+)?)\s*sol\b/i', ' ', $q), $ctx);
            if ($target['type'] === 'choose') {
                $ctx->end($s, 'ok', $target['note']);
                $ctx->emit('choose', ['note' => $target['note'], 'options' => $target['options'], 'intent' => 'guard']);
                return ['ok' => false, 'choose' => $target];
            }
            if ($target['type'] !== 'token') {
                $msg = $target['type'] === 'wallet' ? 'That is a wallet. The guard checks a token you want to buy.' : $target['note'];
                $ctx->end($s, 'error', $msg);
                $ctx->emit('error', ['message' => $msg]);
                return ['ok' => false, 'error' => $msg];
            }
            $ctx->end($s, 'ok', 'Plan: quote a ' . rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.') . ' SOL buy of ' . short_addr($target['mint']) . ' on Jupiter, compare it with CoinGecko prices, screen the mint on Solana, decide.');
            $T = Guard::collect($ctx, $target['mint'], $amount);
        } else {
            if (!empty($opt['mint'])) {
                $target = ['type' => 'token', 'mint' => $opt['mint']];
            } elseif (!empty($opt['address'])) {
                $target = Resolver::resolveAddress($opt['address'], $ctx);
                if ($intent === 'wallet' && $target['type'] !== 'wallet') {
                    $target = ['type' => 'wallet', 'address' => $opt['address']];
                }
            } else {
                $target = Resolver::resolve($q, $ctx);
            }
            if ($target['type'] === 'choose') {
                $ctx->end($s, 'ok', $target['note']);
                $ctx->emit('choose', ['note' => $target['note'], 'options' => $target['options'], 'intent' => $intent]);
                return ['ok' => false, 'choose' => $target];
            }
            if ($target['type'] === 'none') {
                $ctx->end($s, 'error', $target['note']);
                $ctx->emit('error', ['message' => $target['note']]);
                return ['ok' => false, 'error' => $target['note']];
            }
            if ($target['type'] === 'wallet') {
                $kind = 'wallet';
                $ctx->end($s, 'ok', 'Plan: value the wallet ' . short_addr($target['address']) . ', test it against the treasury policy, screen its tokens and draft a rebalance.' . (isset($target['note']) ? ' ' . $target['note'] : ''));
                $T = Wallet::collect($ctx, $target['address'], isset($opt['policy']) ? $opt['policy'] : []);
            } else {
                $kind = in_array($intent, ['move', 'backtest', 'postmortem'], true) ? $intent : 'token';
                $plans = [
                    'move' => 'Plan: explain the recent move of ' . short_addr($target['mint']) . ' from candles, trades, pools, the market, its sector and CoinGecko insights.',
                    'backtest' => 'Plan: load hourly candles for ' . short_addr($target['mint']) . ' from CoinGecko, measure the round-trip cost on Jupiter, replay the trading rules hour by hour.',
                    'postmortem' => 'Plan: rebuild what happened to ' . short_addr($target['mint']) . ' from candles, trades, pools, holders and the earlier Proofhound reports.',
                    'token' => 'Plan: token check on ' . short_addr($target['mint']) . ': CoinGecko onchain data, the mint account on Solana, a Jupiter trade test, peers and insights, then score and write.',
                ];
                $ctx->end($s, 'ok', $plans[$kind] . (isset($target['note']) ? ' ' . $target['note'] : ''));
                if ($kind === 'move') {
                    $T = Move::collect($ctx, $target['mint']);
                } elseif ($kind === 'backtest') {
                    $T = Backtest::collect($ctx, $target['mint']);
                } elseif ($kind === 'postmortem') {
                    $T = PostMortem::collect($ctx, $target['mint']);
                } else {
                    $T = Token::collect($ctx, $target['mint']);
                }
                if ($kind === 'token' && $T['ok']) {
                    $T['diff'] = Token::diff($ctx, $T);
                    $T['data']['diff_id'] = $T['diff'] ? $T['diff']['id'] : null;
                }
            }
        }
        if (!$T || !$T['ok']) {
            $msg = $T && isset($T['error']) ? $T['error'] : 'The agent could not complete this request.';
            $ctx->emit('error', ['message' => $msg]);
            return ['ok' => false, 'error' => $msg];
        }

        $s = $ctx->begin('write', 'Writing the memo from the evidence ledger');
        $regMemo = $reg ? $reg['class']::memo($T, $L) : null;
        switch ($regMemo ? '__registry' : $kind) {
            case '__registry':
                $memo = $regMemo;
                break;
            case 'move':
                $memo = Move::memo($T, $L);
                break;
            case 'wallet':
                $memo = Wallet::memo($T, $L);
                break;
            case 'scout':
                $memo = Scout::memo($T, $L);
                break;
            case 'brief':
                $memo = Brief::memo($T, $L);
                break;
            case 'compare':
                $memo = Compare::memo($T, $L);
                break;
            case 'guard':
                $memo = Guard::memo($T, $L);
                break;
            case 'trade':
                $memo = Trade::memo($T, $L);
                break;
            case 'backtest':
                $memo = Backtest::memo($T, $L);
                break;
            case 'postmortem':
                $memo = PostMortem::memo($T, $L);
                break;
            case 'narrative':
                $memo = Narrative::memo($T, $L);
                break;
            case 'news':
                $memo = News::memo($T, $L);
                break;
            case 'smart':
                $memo = Smart::memo($T, $L);
                break;
            case 'aitrade':
            case 'autopilot':
                $memo = AiTrade::memo($T, $L);
                break;
            case 'depeg':
                $memo = Depeg::memo($T, $L);
                break;
            case 'ask':
                $memo = ['summary' => $T['answer'], 'sections' => $T['sections']];
                break;
            default:
                $memo = Token::memo($T, $L);
        }
        $ctx->end($s, 'ok', count($memo['sections']) . ' sections, every figure tagged');

        $note = null;
        // The optional analyst note is written for reports people ask for. Scheduled reports go without it, so the
        // language model's daily budget stays for the chat, Ask a question and the AI robot.
        $auto = in_array(isset($opt['source']) ? $opt['source'] : 'web', ['cron', 'trader', 'watch'], true);
        if (Llm::available() && empty($opt['no_llm']) && empty($T['empty']) && !$auto && !in_array($kind, ['ask', 'aitrade', 'autopilot', 'swap'], true)) {
            $s = $ctx->begin('note', 'Asking the language model for a short analyst note');
            $note = self::note($L, $T, $kind, $memo, $q);
            $ctx->end($s, $note['accepted'] ? 'ok' : 'warn', $note['accepted']
                ? 'Accepted: every figure in the note matches the ledger (' . $note['model'] . ')'
                : 'Rejected: ' . $note['reason']);
        }

        $s = $ctx->begin('verify', 'Checking every figure against the evidence ledger');
        $prose = $memo['summary'] . "\n";
        foreach ($memo['sections'] as $sec) {
            $prose .= $sec['md'] . "\n";
        }
        foreach ($T['checks'] as $c) {
            $prose .= $c['detail'] . "\n";
        }
        if ($note && $note['accepted']) {
            $prose .= $note['text'] . "\n";
        }
        $v = Verifier::check($prose, $L);
        $ctx->end($s, $v['ok'] ? 'ok' : 'warn', $v['grounded'] . ' of ' . $v['total'] . ' figures traced to evidence' . ($v['flagged'] ? ', ' . count($v['flagged']) . ' flagged' : ''));

        $subject = $T['subject'];
        $sym = isset($subject['symbol']) ? strtoupper($subject['symbol']) : '';
        $titles = [
            'token' => $sym . ' token check',
            'move' => 'Why ' . $sym . ' moved',
            'wallet' => 'Wallet scan ' . short_addr(isset($subject['address']) ? $subject['address'] : ''),
            'scout' => 'New tokens checked, ' . gmdate('M j, H:i') . ' UTC',
            'brief' => 'Today\'s Solana summary, ' . gmdate('M j, H:i') . ' UTC',
            'ask' => mb_strlen($q) > 90 ? rtrim(mb_substr($q, 0, 88)) . '...' : $q,
            'compare' => isset($subject['name']) ? $subject['name'] : 'Comparison',
            'backtest' => 'Test of the robot\'s rules on ' . $sym,
            'postmortem' => 'Why it crashed: what happened to ' . $sym,
            'narrative' => 'Hot themes, ' . gmdate('M j, H:i') . ' UTC',
            'news' => !empty($T['subject']['address']) ? 'Holdings in the news: wallet ' . short_addr($T['subject']['address']) : 'Crypto news that moves coins, ' . gmdate('M j, H:i') . ' UTC',
            'smart' => 'Smart money discovery, ' . gmdate('M j, H:i') . ' UTC',
            'aitrade' => 'AI robot decision, ' . gmdate('M j, H:i') . ' UTC',
            'autopilot' => 'Autopilot for a practice account, ' . gmdate('M j, H:i') . ' UTC',
            'depeg' => 'Stablecoin check, ' . gmdate('M j, H:i') . ' UTC',
            'trade' => 'Rule robot: ' . strtolower(isset($T['data']['decision']) ? $T['data']['decision'] : '') . ' ' . $sym . (isset($T['data']['exit_rules']) && $T['data']['exit_rules'] ? ' (' . implode(', ', array_map('label_lc', $T['data']['exit_rules'])) . ')' : ''),
            'guard' => 'Check before you buy: ' . (isset($T['data']['decision']) ? (isset(self::GUARD_WORDS[$T['data']['decision']]) ? self::GUARD_WORDS[$T['data']['decision']] : strtolower((string) $T['data']['decision'])) : '') . ', ' . (isset($T['data']['amount_sol']) ? rtrim(rtrim(number_format($T['data']['amount_sol'], 4, '.', ''), '0'), '.') : '') . ' SOL of ' . $sym,
        ];
        $rep = [
            'v' => 1,
            'id' => $id,
            'kind' => $kind,
            'query' => $q,
            'source' => isset($opt['source']) ? $opt['source'] : 'web',
            'title' => $reg ? $reg['class']::title($T) : $titles[$kind],
            'created_at' => time(),
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'subject' => $subject,
            'summary' => $memo['summary'],
            'note' => $note && $note['accepted'] ? $note['text'] : null,
            'note_model' => $note && $note['accepted'] ? $note['model'] : null,
            'note_log' => $note ? ['accepted' => $note['accepted'], 'reason' => $note['reason'], 'model' => $note['model'], 'attempts' => $note['attempts']] : null,
            'sections' => $memo['sections'],
            'checks' => $T['checks'],
            'risk' => $T['risk'],
            'data' => $T['data'],
            'evidence' => array_values($L->evidence()),
            'calls' => array_values($L->calls()),
            'grounding' => $v,
            'steps' => [],
        ];
        // The receipt commits to the report exactly as it is stored and read back: text an API returned with broken
        // characters, or an empty object, changes shape when it is written as JSON, so the stored form is what is hashed.
        $stored = json_decode(json_enc($rep), true);
        $rep['hash'] = Anchor::hash(is_array($stored) ? $stored : $rep);
        $rep['steps'] = $ctx->steps();
        $meta = ['source' => isset($opt['source']) ? $opt['source'] : 'web', 'ip' => isset($opt['ip']) ? $opt['ip'] : null];
        Store::save($rep, $L->raw(), $meta);
        try {
            Outcomes::record($rep);
        } catch (\Throwable $e) {
            error_log('outcomes: ' . $e->getMessage());
        }
        if ($kind === 'scout' && !empty($T['data']['pools'])) {
            foreach ($T['data']['pools'] as $p) {
                Db::exec('INSERT OR IGNORE INTO scout_seen (pool, mint, verdict, run_id, first_seen) VALUES (?, ?, ?, ?, ?)', [$p['pool'], $p['mint'], $p['verdict'], $id, time()]);
            }
        }
        $ctx->emit('saved', ['id' => $id, 'url' => '/r/' . $id]);

        if (empty($opt['no_anchor'])) {
            $s = $ctx->begin('anchor', 'Signing an onchain receipt on Solana (' . Solana::anchorCluster() . ')');
            $a = Anchor::send($id, $rep['hash']);
            Store::setAnchor($id, $a);
            $ctx->end($s, $a['ok'] ? 'ok' : 'warn', $a['ok'] ? 'Memo transaction ' . short_addr($a['signature'], 6, 6) . ' sent' : $a['error']);
            if ($kind === 'token' && $a['ok']) {
                $s = $ctx->begin('attest', 'Writing a Solana Attestation Service record of the verdict');
                try {
                    $att = Attest::attest($rep);
                } catch (\Throwable $e) {
                    $att = ['ok' => false, 'status' => 'error', 'error' => $e->getMessage()];
                }
                $rep['attestation'] = $att;
                $ctx->end($s, $att['ok'] ? 'ok' : 'warn', $att['ok'] ? ($att['status'] === 'exists' ? 'Today\'s attestation for this token already exists' : 'Attestation written') : (isset($att['error']) ? $att['error'] : $att['status']));
            }
            $rep['steps'] = $ctx->steps();
            Db::exec('UPDATE runs SET report = ? WHERE id = ?', [json_enc($rep), $id]);
        }
        Db::activity($kind, $rep['title'], $id, ['source' => $meta['source']]);
        $ctx->emit('done', ['id' => $id, 'url' => '/r/' . $id, 'title' => $rep['title'], 'ms' => (int) round((microtime(true) - $t0) * 1000)]);
        return ['ok' => true, 'id' => $id, 'report' => $rep];
    }

    // The optional language-model note. It is accepted only if the Verifier finds
    // every figure in the ledger; one retry is allowed with the offending figures named.
    public static function note(Ledger $L, array $T, string $kind, array $memo, string $q): array
    {
        $facts = [];
        foreach ($L->evidence() as $e) {
            if ($e['unit'] === 'text' && mb_strlen($e['display']) > 140) {
                continue;
            }
            $facts[] = $e['id'] . ' | ' . $e['label'] . ' | ' . $e['display'];
        }
        $checks = [];
        foreach ($T['checks'] as $c) {
            $checks[] = $c['label'] . ': ' . strtoupper($c['status']) . '. ' . Markdown::plain($c['detail']);
        }
        $system = "You are Proofhound, a due-diligence analyst for Solana tokens and wallets. Write a short analyst note of 70 to 130 words for the report below.\n"
            . "Rules:\n"
            . "1. Use only the facts listed. No outside knowledge, no price predictions, no financial advice. Give readings, not signals: never call the token or its chart bullish or bearish, or a buy or sell signal.\n"
            . "2. Every number you write must be copied exactly as displayed in a fact and followed immediately by that fact's tag, for example: liquidity of \$1.26M [E4].\n"
            . "3. Never compute, round or restate a number differently. Never write a number that is not in the facts, including thresholds, dates and counts.\n"
            . "4. Write time windows in compact form (24h, 7d, 30d) and never invent one.
"
            . "5. Plain English for a careful trader. One paragraph, no headings, no lists, no em dashes, no hype words. Lead with the verdict and the two facts that matter most.\n"
            . 'Reply as JSON: {"note": "..."}';
        $user = 'Request: ' . $q . "\nReport type: " . $kind . "\nDraft summary: " . Markdown::plain($memo['summary']) . "\n\nFacts (tag | label | value):\n" . implode("\n", array_slice($facts, 0, 140)) . "\n\nChecks:\n" . implode("\n", $checks);
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
        $attempts = 0;
        $model = null;
        $reason = '';
        while ($attempts < 2) {
            $attempts++;
            $r = Llm::chat($messages, ['json' => true, 'max_tokens' => 600]);
            if (!$r['ok']) {
                return ['accepted' => false, 'reason' => 'The model did not answer (' . $r['error'] . ').', 'model' => $model, 'attempts' => $attempts, 'text' => null];
            }
            $model = $r['model'];
            $j = json_decode($r['text'], true);
            $text = is_array($j) && isset($j['note']) ? (string) $j['note'] : (string) $r['text'];
            $text = Llm::tidy($text);
            if (mb_strlen($text) < 40) {
                $reason = 'The note was empty.';
                continue;
            }
            $v = Verifier::check($text, $L);
            $dir = Verifier::directional($text);
            if ($v['ok'] && $v['total'] > 0 && !$dir) {
                return ['accepted' => true, 'reason' => '', 'model' => $model, 'attempts' => $attempts, 'text' => $text, 'grounding' => $v];
            }
            $bad = array_slice(array_column($v['flagged'], 'figure'), 0, 6);
            $reason = $v['ok'] && $v['total'] > 0 ? 'The note called the price ' . implode(', ', $dir) . ' instead of giving readings.' : ($v['total'] === 0 ? 'The note cited no figures.' : count($v['flagged']) . ' figure(s) were not in the evidence: ' . implode(', ', $bad) . '.');
            $messages[] = ['role' => 'assistant', 'content' => $r['text']];
            $messages[] = ['role' => 'user', 'content' => 'Your note was rejected. ' . $reason . ' Rewrite it: copy every number exactly as displayed in the facts, each followed by its tag' . ($dir ? ', and give readings, not signals (no bullish, bearish, buy signal or sell signal)' : '') . '. Reply as JSON.'];
        }
        return ['accepted' => false, 'reason' => $reason, 'model' => $model, 'attempts' => $attempts, 'text' => null];
    }

    // ---- Market pulse for the home page (cached through the CoinGecko cache) ----

    public static function pulse(): array
    {
        $cg = new CoinGecko(null);
        $r = $cg->batch([
            'trending' => CoinGecko::sTrendingPools('24h'),
            'price' => CoinGecko::sSimplePrice(['solana', 'jupiter-exchange-solana', 'bonk', 'jito-governance-token', 'raydium']),
            'cats' => CoinGecko::sCategories(),
            'insights' => CoinGecko::sInsights(null, 8),
            'global' => CoinGecko::sGlobal(),
        ]);
        $out = ['fetched_at' => iso_time(), 'trending' => [], 'sectors' => [], 'insights' => [], 'sol' => null, 'global' => null, 'majors' => []];
        if ($r['price']['ok']) {
            $p = $r['price']['json'];
            $out['sol'] = ['price' => dig($p, 'solana.usd'), 'chg24' => dig($p, 'solana.usd_24h_change'), 'mcap' => dig($p, 'solana.usd_market_cap'), 'vol' => dig($p, 'solana.usd_24h_vol')];
            $names = ['jupiter-exchange-solana' => 'JUP', 'bonk' => 'BONK', 'jito-governance-token' => 'JTO', 'raydium' => 'RAY'];
            foreach ($names as $k => $sym) {
                if (isset($p[$k])) {
                    $out['majors'][] = ['id' => $k, 'symbol' => $sym, 'price' => dig($p, $k . '.usd'), 'chg24' => dig($p, $k . '.usd_24h_change')];
                }
            }
        }
        if ($r['global']['ok']) {
            $out['global'] = ['mcap' => dig($r['global']['json'], 'data.total_market_cap.usd'), 'chg24' => dig($r['global']['json'], 'data.market_cap_change_percentage_24h_usd')];
        }
        if ($r['cats']['ok']) {
            foreach ((array) $r['cats']['json'] as $c) {
                if (in_array($c['id'], ['solana-ecosystem', 'solana-meme-coins', 'token-2022'], true)) {
                    $out['sectors'][] = ['id' => $c['id'], 'name' => $c['name'], 'mcap' => $c['market_cap'], 'chg24' => $c['market_cap_change_24h'], 'vol' => $c['volume_24h']];
                }
            }
        }
        if ($r['trending']['ok']) {
            $meta = [];
            foreach ((array) dig($r['trending']['json'], 'included', []) as $inc) {
                $meta[$inc['type'] . ':' . $inc['id']] = $inc['attributes'];
            }
            foreach (array_slice((array) dig($r['trending']['json'], 'data', []), 0, 10) as $p) {
                $a = $p['attributes'];
                $bid = (string) dig($p, 'relationships.base_token.data.id');
                $bm = isset($meta['token:' . $bid]) ? $meta['token:' . $bid] : [];
                $out['trending'][] = [
                    'name' => $a['name'],
                    'symbol' => isset($bm['symbol']) ? $bm['symbol'] : explode(' / ', $a['name'])[0],
                    'mint' => strpos($bid, 'solana_') === 0 ? substr($bid, 7) : null,
                    'image' => isset($bm['image_url']) && strpos((string) $bm['image_url'], 'missing') === false ? $bm['image_url'] : null,
                    'dex' => Token::dexName((string) dig($p, 'relationships.dex.data.id')),
                    'price' => num($a['base_token_price_usd']),
                    'liq' => num($a['reserve_in_usd']),
                    'vol24' => num(dig($a, 'volume_usd.h24')),
                    'chg24' => num(dig($a, 'price_change_percentage.h24')),
                    'age_h' => $a['pool_created_at'] ? round((time() - strtotime($a['pool_created_at'])) / 3600, 1) : null,
                ];
            }
        }
        if ($r['insights']['ok']) {
            foreach (array_slice((array) $r['insights']['json'], 0, 6) as $in) {
                $out['insights'][] = ['title' => $in['title'], 'description' => $in['description'], 'coins' => isset($in['related_coin_ids']) ? $in['related_coin_ids'] : [], 'posted_at' => strtotime((string) $in['posted_at'])];
            }
        }
        return $out;
    }

    // ---- Autonomous loop ----

    public static function cron(bool $force = false): array
    {
        $now = time();
        $lock = (int) Db::kvGet('cron_lock', 0);
        if (!$force && $lock > $now - 240) {
            return ['ok' => false, 'skipped' => 'A cron run is already in progress.'];
        }
        Db::kvSet('cron_lock', $now);
        $done = [];
        try {
            $lastScout = (int) Db::kvGet('last_scout', 0);
            if ($force || $lastScout < $now - 60 * (int) env('SCOUT_INTERVAL_MIN', 20)) {
                Db::kvSet('last_scout', $now);
                $res = self::run('scout new Solana pools', null, ['kind' => 'scout', 'only_new' => true, 'source' => 'cron']);
                $done['scout'] = $res['ok'] ? $res['id'] : (isset($res['error']) ? $res['error'] : 'failed');
                if ($res['ok'] && !empty($res['report']['data']['pools'])) {
                    $kept = 0;
                    foreach ($res['report']['data']['pools'] as $p) {
                        $kept += $p['verdict'] === 'keep' ? 1 : 0;
                    }
                    Notify::send('Proofhound scout: ' . $kept . ' of ' . count($res['report']['data']['pools']) . ' new Solana pools passed', Markdown::plain($res['report']['summary']), self::publicUrl('/r/' . $res['id']));
                }
            }
            $lastBrief = (int) Db::kvGet('last_brief', 0);
            if ($force || $lastBrief < $now - 60 * (int) env('BRIEF_INTERVAL_MIN', 360)) {
                Db::kvSet('last_brief', $now);
                $res = self::run('solana market brief', null, ['kind' => 'brief', 'source' => 'cron']);
                $done['brief'] = $res['ok'] ? $res['id'] : (isset($res['error']) ? $res['error'] : 'failed');
                if ($res['ok']) {
                    Notify::send('Proofhound: Solana market brief', Markdown::plain($res['report']['summary']), self::publicUrl('/r/' . $res['id']));
                }
            }
            $lastWallets = (int) Db::kvGet('last_wallet_watch', 0);
            if ($force || $lastWallets < $now - 60 * (int) env('WALLET_WATCH_INTERVAL_MIN', 60)) {
                Db::kvSet('last_wallet_watch', $now);
                $done['wallets'] = Watcher::tickWallets();
            }
            // Weekly report cards for followed wallets with Telegram linked: looked for every ten minutes, one wallet at a time.
            $lastCard = (int) Db::kvGet('last_wallet_card', 0);
            if ($force || $lastCard < $now - 600) {
                Db::kvSet('last_wallet_card', $now);
                $card = Watcher::weeklyCard();
                if ($card) {
                    $done['wallet_card'] = $card;
                }
            }
            if (!Db::kvGet('outcomes_backfilled')) {
                Db::kvSet('outcomes_backfilled', time());
                $done['backfill'] = Outcomes::backfill();
            }
            $lastNar = (int) Db::kvGet('last_narrative', 0);
            if ($force || $lastNar < $now - 60 * (int) env('NARRATIVE_INTERVAL_MIN', 180)) {
                Db::kvSet('last_narrative', $now);
                $res = self::run('solana narrative radar', null, ['kind' => 'narrative', 'source' => 'cron', 'no_llm' => true]);
                $done['narrative'] = $res['ok'] ? $res['id'] : (isset($res['error']) ? $res['error'] : 'failed');
            }
            $lastPeg = (int) Db::kvGet('last_depeg', 0);
            if ($force || $lastPeg < $now - 60 * (int) env('DEPEG_INTERVAL_MIN', 120)) {
                Db::kvSet('last_depeg', $now);
                $res = self::run('stablecoin and LST peg check', null, ['kind' => 'depeg', 'source' => 'cron', 'no_llm' => true]);
                $done['depeg'] = $res['ok'] ? $res['id'] : (isset($res['error']) ? $res['error'] : 'failed');
                if ($res['ok'] && $res['report']['data']['worst'] !== 'pass' && Db::kvGet('depeg_state') !== $res['report']['data']['worst']) {
                    Notify::send('Proofhound peg alert: ' . ($res['report']['data']['worst'] === 'fail' ? 'an asset is off its peg' : 'an asset is drifting'), Markdown::plain($res['report']['summary']), self::publicUrl('/r/' . $res['id']));
                }
                if ($res['ok']) {
                    Db::kvSet('depeg_state', $res['report']['data']['worst']);
                }
            }
            $lastEval = (int) Db::kvGet('last_eval', 0);
            if ($force || $lastEval < $now - 86400) {
                Db::kvSet('last_eval', $now);
                $ev = Evals::run(Llm::available());
                $done['eval'] = isset($ev['verifier']['caught']) ? $ev['verifier']['caught'] : null;
            }
            $lastSmart = (int) Db::kvGet('last_smart', 0);
            if ($force || $lastSmart < $now - 60 * (int) env('SMART_INTERVAL_MIN', 60)) {
                Db::kvSet('last_smart', $now);
                $done['smart'] = Smart::cycle();
            }
            $lastTrade = (int) Db::kvGet('last_trader', 0);
            if (Trader::enabled() && ($force || $lastTrade < $now - 60 * (int) env('TRADER_INTERVAL_MIN', 15))) {
                Db::kvSet('last_trader', $now);
                $done['trader'] = Trader::cycle();
            }
            // The AI trader: a language model proposes, the evidence check and the entry rules decide.
            $lastAi = (int) Db::kvGet('last_ai_trader', 0);
            if (Trader::enabled() && Llm::available() && env('AI_TRADER', '1') !== '0' && ($force || $lastAi < $now - 60 * (int) env('AI_TRADER_INTERVAL_MIN', 60))) {
                Db::kvSet('last_ai_trader', $now);
                Db::kvSet('cron_lock', time());
                $res = self::run('ai trader decision', null, ['kind' => 'aitrade', 'source' => 'cron']);
                Db::kvSet('cron_lock', time());
                $done['ai_trader'] = $res['ok'] ? $res['id'] : $res['error'];
            }
            // Practice accounts with the autopilot on, one per tick (they share the language model's budget).
            if (Llm::available()) {
                foreach (Db::all("SELECT client, autopilot, autopilot_at FROM demo_accounts WHERE autopilot LIKE '%\"on\":true%' ORDER BY autopilot_at LIMIT 20") as $ap) {
                    $mm = json_decode((string) $ap['autopilot'], true);
                    if (!is_array($mm) || (int) $ap['autopilot_at'] > $now - 60 * max(30, (int) $mm['every'])) {
                        continue;
                    }
                    Db::kvSet('cron_lock', time());
                    $res = self::run('autopilot ' . substr($ap['client'], 0, 12), null, ['kind' => 'autopilot', 'client' => $ap['client'], 'source' => 'cron', 'no_anchor' => true]);
                    $done['autopilot'] = $res['ok'] ? $res['id'] : $res['error'];
                    Db::kvSet('cron_lock', time());
                    break;
                }
            }
            // Registry skills on their own schedules, at most two per tick so one tick stays short.
            $ran = 0;
            foreach (Skills\Registry::all() as $rk => $rm) {
                if (empty($rm['every']) || $ran >= 2 || ($rm['needs'] !== 'none' && empty($rm['optional'])) || env('SKILL_' . strtoupper($rk), '1') === '0') {
                    continue;
                }
                if (!$force && (int) Db::kvGet('last_rk_' . $rk, 0) >= $now - 60 * (int) env('SKILL_' . strtoupper($rk) . '_MIN', $rm['every'])) {
                    continue;
                }
                Db::kvSet('last_rk_' . $rk, $now);
                Db::kvSet('cron_lock', time());
                $ran++;
                $res = self::run(strtolower($rm['label']), null, ['kind' => $rk, 'arg' => '', 'source' => 'cron', 'no_llm' => true]);
                $done['rk_' . $rk] = $res['ok'] ? $res['id'] : $res['error'];
                if ($res['ok'] && method_exists($rm['class'], 'alert')) {
                    try {
                        $line = $rm['class']::alert($res['report']);
                        // Post only when the finding changes, so a lasting condition is not repeated every run.
                        if ($line && $line !== Db::kvGet('last_alert_' . $rk, '')) {
                            Db::kvSet('last_alert_' . $rk, $line);
                            Notify::send('Proofhound ' . $rm['label'], $line, self::publicUrl('/r/' . $res['id']));
                        }
                    } catch (\Throwable $e) {
                        error_log('alert ' . $rk . ': ' . $e->getMessage());
                    }
                }
            }
            $lastOut = (int) Db::kvGet('last_outcomes', 0);
            if ($force || $lastOut < $now - 900) {
                Db::kvSet('last_outcomes', $now);
                $done['outcomes'] = Outcomes::tick();
                $done['postmortem'] = Skills\PostMortem::autoTrigger();
                $lastCal = (int) Db::kvGet('last_calibration', 0);
                if ($force || $lastCal < $now - 6 * 3600) {
                    Db::kvSet('last_calibration', $now);
                    $done['calibration'] = Calibrate::run();
                }
            }
            $lastWatch = (int) Db::kvGet('last_watch', 0);
            if ($force || $lastWatch < $now - 60 * (int) env('WATCH_INTERVAL_MIN', 10)) {
                Db::kvSet('last_watch', $now);
                $done['watch'] = Watcher::tick();
                $done['orders'] = Orders::monitor();
                // Copy-trade guard: new buys of followed wallets, each checked before the follower is told.
                $done['copy'] = CopyWatch::tick();
            }
        } catch (\Throwable $e) {
            error_log('cron: ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
            $done['error'] = $e->getMessage();
        }
        Db::kvSet('cron_lock', 0);
        Db::kvSet('last_cron', $now);
        return ['ok' => true, 'done' => $done];
    }

    public static function cronDue(): bool
    {
        $now = time();
        if ((int) Db::kvGet('cron_lock', 0) > $now - 240) {
            return false;
        }
        return (int) Db::kvGet('last_scout', 0) < $now - 60 * (int) env('SCOUT_INTERVAL_MIN', 20)
            || (int) Db::kvGet('last_watch', 0) < $now - 60 * (int) env('WATCH_INTERVAL_MIN', 10)
            || (int) Db::kvGet('last_brief', 0) < $now - 60 * (int) env('BRIEF_INTERVAL_MIN', 360)
            || (int) Db::kvGet('last_wallet_watch', 0) < $now - 60 * (int) env('WALLET_WATCH_INTERVAL_MIN', 60)
            || (Trader::enabled() && (int) Db::kvGet('last_trader', 0) < $now - 60 * (int) env('TRADER_INTERVAL_MIN', 15));
    }

    public static function publicUrl(string $path = ''): string
    {
        $base = env('APP_URL') ?: Db::kvGet('public_url', '');
        return $base ? rtrim($base, '/') . $path : $path;
    }
}
