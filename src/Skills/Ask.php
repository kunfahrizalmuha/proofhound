<?php
namespace Proofhound\Skills;

use Proofhound\CgMcp;
use Proofhound\Ctx;
use Proofhound\Agent;
use Proofhound\Demo;
use Proofhound\Llm;
use Proofhound\Watcher;
use Proofhound\Markdown;
use Proofhound\Resolver;
use Proofhound\Verifier;

// The open-ended agent loop. A language model reads the question, chooses which
// Proofhound tools to call, reads the tagged facts they return and writes an
// answer. Every tool writes into the same evidence ledger, and the answer must
// pass the Verifier; otherwise the agent falls back to the tools' own memos.
class Ask
{
    const MAX_ROUNDS = 5;
    const MAX_CALLS = 6;
    // Questions about CoinGecko data the Solana tools do not cover: other chains' coins, the whole market,
    // categories, exchanges, NFTs, history. Only then is the CoinGecko SDK tool offered (it costs tokens to describe).
    const SDK_MATCH = '/\b(btc|bitcoin|eth|ethereum|bnb|xrp|doge|dogecoin|cardano|tron|ton|sui|avax|polkadot|litecoin|exchanges?|binance|coinbase|kraken|nfts?|categor(?:y|ies)|dominance|all[- ]?time|ath|atl|history|historical|ranks?|ranked|global market|total market|whole market|crypto market|derivatives?|treasur(?:y|ies)|etfs?|fear|greed|coingecko)\b/';

    // One CoinGecko MCP client per run, so its session and its call budget are shared by every tool call of one answer.
    private static $sdk = null;
    private static $sdkRun = null;

    // The tools for one question: the core research tools, the registry skills the question is
    // about (all of them are callable, only the relevant ones are offered to save tokens), and,
    // when the visitor has a practice account, tools that act on it.
    public static function tools(array $opt = [], string $question = ''): array
    {
        $out = self::coreTools();
        $l = strtolower($question);
        $fn = function ($name, $desc, $props, $req) {
            return ['type' => 'function', 'function' => ['name' => $name, 'description' => $desc, 'parameters' => ['type' => 'object', 'properties' => $props ?: new \stdClass(), 'required' => $req]]];
        };
        $always = ['regime'];
        if (preg_match('/\b(buy|sell|swap|trade|enter|position|portfolio|holdings?|risk)\b/', $l)) {
            $always[] = 'derivs';
        }
        foreach (Registry::all() as $k => $m) {
            if (!empty($m['hidden'])) {
                continue;
            }
            $hit = in_array($k, $always, true) || (!empty($m['match']) && @preg_match($m['match'], $l)) || strpos($l, strtolower($m['label'])) !== false || strpos($l, $m['cmd']) !== false;
            if ($hit) {
                $sc = Registry::schema($m);
                $out[] = $fn($m['mcp'], $m['blurb'], (array) $sc['properties'], $sc['required']);
            }
        }
        if (CgMcp::enabled() && preg_match(self::SDK_MATCH, $l)) {
            $out[] = $fn('coingecko_sdk', 'CoinGecko data the other tools do not cover (any coin such as Bitcoin or Ethereum, the whole market, categories, exchanges, NFTs, derivatives, treasuries, history), read through CoinGecko\'s official MCP server. Pass exactly one SDK call whose result is returned as it is, for example async function run(client) { return await client.simple.price.get({ ids: \'bitcoin\', vs_currencies: \'usd\' }); } (literal arguments only; code that computes or builds its own result is refused), and list the JSON paths you need in fields, for example ["data.market_cap_percentage.btc"]. Methods: client.simple.price.get({ ids, vs_currencies, include_24hr_change: true, include_market_cap: true }), client.coins.markets.get({ vs_currency, ids }), client.coins.getID(id, { localization: false, tickers: false, community_data: false, developer_data: false }), client.coins.marketChart.get(id, { vs_currency, days }), client.coins.categories.get(), client.global.get(), client.search.trending.get(), client.exchanges.getID(id), client.nfts.getID(id). Shapes: simple.price returns { bitcoin: { usd, usd_24h_change, usd_market_cap } }; global.get() returns { data: { total_market_cap: { usd }, market_cap_percentage: { btc, eth }, market_cap_change_percentage_24h_usd } }; coins.markets returns an array of { id, current_price, market_cap, market_cap_rank, price_change_percentage_24h }. Read everything you need in one call; at most two calls per answer, and a failed call returns the error so you can fix the code.', [
                'code' => ['type' => 'string', 'description' => 'TypeScript: async function run(client) { return await client.<method>(<literal arguments>); }'],
                'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'JSON paths of the numbers you need in the result, for example bitcoin.usd or data.total_market_cap.usd'],
                'intent' => ['type' => 'string', 'description' => 'What the code reads, in a few words'],
            ], ['code']);
        }
        $client = isset($opt['client']) ? (string) $opt['client'] : '';
        if ($client !== '' && Demo::has($client)) {
            // An instruction to trade goes to demo_swap, which runs its own checks; the check-only tool would invite a check without the trade.
            if (preg_match('/\b(swap|buy|sell|trade|exchange|convert)\b/', $l)) {
                $out = array_values(array_filter($out, function ($t) {
                    return $t['function']['name'] !== 'guard_swap';
                }));
            }
            $s = function ($d) {
                return ['type' => 'string', 'description' => $d];
            };
            $out[] = $fn('account_portfolio', 'The user\'s practice account: every holding with amount, value, share, 24h change and result against cost.', [], []);
            $out[] = $fn('demo_swap', 'Swap in the user\'s practice account (a dry run at a real Jupiter quote). Runs a token check on the token bought and refuses High or Critical risk. Use only when the user asked for a trade in this message. It runs the checks itself, so call it directly and pass the user\'s risk condition as max_risk.', ['sell' => $s('Token to sell: SOL, USDC, a ticker or a mint'), 'buy' => $s('Token to buy'), 'amount' => ['type' => 'number', 'description' => 'Amount of the token sold'], 'max_risk' => ['type' => 'string', 'enum' => ['Low', 'Moderate'], 'description' => 'The highest risk level the user accepts for the token bought; anything riskier is blocked. Moderate when the user set no condition.']], ['sell', 'buy', 'amount']);
            $out[] = $fn('set_price_alert', 'Watch a token for the user and alert on a price move, for example "BONK drops 10%".', ['rule' => $s('Token and rule, for example: BONK drops 10% or liquidity falls 25%')], ['rule']);
        }
        // In the chat: the wallet connected on the site, read or used only after the user approves.
        if (!empty($opt['chat']) && (!empty($opt['wallet']) || !empty($opt['wallet_known']))) {
            $s = function ($d) {
                return ['type' => 'string', 'description' => $d];
            };
            $out[] = $fn('my_wallet', 'Read the user\'s own wallet, the one connected on this site: every holding, its value and its risks. The first time, the app asks the user to approve sharing it.', [], []);
            $out[] = $fn('wallet_swap', 'Prepare a swap from the user\'s own wallet on Solana mainnet. Nothing is sent: the user approves in the chat, Proofhound then checks the token and builds the transaction with a real Jupiter quote, and the user signs it in their wallet.', ['sell' => $s('Token to sell: SOL, USDC, a ticker or a mint'), 'buy' => $s('Token to buy'), 'amount' => ['type' => 'number', 'description' => 'Amount of the token sold'], 'max_risk' => ['type' => 'string', 'enum' => ['Low', 'Moderate'], 'description' => 'The highest risk level the user accepts; Moderate when they set no condition.']], ['sell', 'buy', 'amount']);
        }
        return $out;
    }

    private static function coreTools(): array
    {
        $fn = function ($name, $desc, $props, $req) {
            return ['type' => 'function', 'function' => ['name' => $name, 'description' => $desc, 'parameters' => ['type' => 'object', 'properties' => $props ?: new \stdClass(), 'required' => $req]]];
        };
        $s = function ($d) {
            return ['type' => 'string', 'description' => $d];
        };
        return [
            $fn('investigate_token', 'A full token check on one Solana token: price, liquidity, holders, mint and freeze authority on Solana, honeypot flag, Jupiter buy and sell-back, copycats, trade forensics, risk level.', ['query' => $s('Ticker, name or mint address')], ['query']),
            $fn('explain_move', 'Explain the recent price move of one Solana token: sharpest hour, volume, buyer versus seller flow, new pools, sector, news.', ['query' => $s('Ticker, name or mint address')], ['query']),
            $fn('guard_swap', 'Decide ALLOW, WARN or BLOCK for buying a Solana token with SOL, using a real Jupiter quote and onchain checks.', ['token' => $s('Ticker or mint'), 'amount_sol' => ['type' => 'number', 'description' => 'SOL to spend']], ['token']),
            $fn('compare_tokens', 'Compare two or three Solana tokens across ten metrics.', ['tokens' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tickers or mints']], ['tokens']),
            $fn('wallet_xray', 'Treasury check of a Solana wallet: allocation, stablecoins, exposure, exit liquidity, risky tokens.', ['address' => $s('Wallet address')], ['address']),
            $fn('market_brief', 'Current Solana market: SOL, movers among large Solana coins, sectors, trending pools, news.', [], []),
            $fn('new_pools', 'Screen the newest Solana pools and report which pass basic safety rules.', [], []),
            $fn('crypto_news', 'The latest CoinGecko news matched to trending coins and top movers, or to the holdings of one Solana wallet, with how far each coin moved since its headline.', ['wallet' => $s('Optional Solana wallet address')], []),
        ];
    }

    public static function looksLikeQuestion(string $q): bool
    {
        $q = trim($q);
        if (strpos($q, '?') !== false) {
            return true;
        }
        return (bool) preg_match('/^(should|which|what|how|can|could|is|are|does|do|would|will|tell me|explain|help me|find|give me|i want|i hold|my )\b/i', $q) && str_word_count($q) >= 4;
    }

    public static function collect(Ctx $ctx, string $question, array $opt = []): array
    {
        $L = $ctx->L;
        $client = isset($opt['client']) ? (string) $opt['client'] : '';
        $acting = $client !== '' && Demo::has($client);
        $system = "You are Proofhound, a research agent for Solana tokens and wallets. Answer the user's question by calling tools, then write the answer.\n"
            . "Rules:\n"
            . "1. Call the tools you need, at most " . self::MAX_CALLS . " calls in total. Prefer one call when one is enough.\n"
            . "2. Tool results are lines of facts: TAG | label | value. In your answer, every number must be copied exactly as shown and followed by its tag, for example: liquidity of \$1.26M [E4].\n"
            . "3. Never write a number that is not in the facts. Write time windows as 24h or 7d. No price predictions and no financial advice: when the user weighs options, say which one the facts favour and why, but never tell them to buy or sell. Give readings, not signals: say what the chart and the figures show (above or below an average, the RSI level, how near support is, more or less trading than usual), and never call a token or its chart bullish or bearish, a buy or sell signal, or say which way the price is likely to go. No em dashes.\n"
            . "4. Amounts and windows that come from the question or from general knowledge are not facts: write them in words (a one SOL buy, a twenty-day average), never as digits.
"
            . "5. Write numbers exactly as the facts show them, with no space inside them ($2.38M, not $2.38 M).
"
            . "6. Answer in 80 to 160 words of plain English: the direct answer first, then the two or three facts that decide it."
            . ($acting ? "\n7. The user has a practice account (simulated balances, real quotes). An instruction to swap, buy or sell in it is the user's confirmation: call demo_swap: it runs due diligence, the quote and the risk check itself and blocks anything riskier than the max_risk you pass, so put their risk condition there. Other conditions (a price, a market regime) you check with your tools first. investigate_token only checks; it never trades. Trade only what they asked for in this message, use set_price_alert for alerts and account_portfolio to read the account, and say plainly what you did and what the swap report decided. You never act on a real wallet." : '');
        if (!empty($opt['chat'])) {
            $w = !empty($opt['wallet']) ? (string) $opt['wallet'] : '';
            $k = !empty($opt['wallet_known']) ? (string) $opt['wallet_known'] : '';
            $system .= "\n8. This is a chat. Earlier turns are context only: a number in them is not a fact for this answer. Call a tool again when you need a number."
                . "\n9. The user's own wallet: " . ($w !== '' ? 'shared with this chat (' . short_addr($w) . '). Read it with my_wallet. Trade from it only when they ask, with wallet_swap.' : ($k !== '' ? 'connected on the site (' . short_addr($k) . ') but not shared with this chat. If the question needs it, call my_wallet: the app then asks the user to approve, and you say you will answer once they do.' : 'not connected. If the question needs it, ask the user to connect a wallet on the Account page or to paste an address.'))
                . "\n10. In this chat demo_swap and wallet_swap only prepare a trade: it waits until the user taps Approve. Speak as yourself, in one or two short sentences: \"I prepared ... It runs when you tap Approve below.\" Never say it is done. A practice account trade uses pretend money; a wallet swap uses real funds and the user signs it.";
        }
        $tools = self::tools($opt, $question);
        $messages = [['role' => 'system', 'content' => $system]];
        foreach (isset($opt['history']) && is_array($opt['history']) ? $opt['history'] : [] as $hm) {
            if (in_array($hm['role'], ['user', 'assistant'], true) && trim((string) $hm['content']) !== '') {
                $messages[] = ['role' => $hm['role'], 'content' => (string) $hm['content']];
            }
        }
        $pending = [];
        $used = [];
        $sections = [];
        $panels = [];
        $firstToken = null;
        $answer = null;
        $model = null;
        $calls = 0;
        // The planner: what the question is about and which agents show it best, decided and run without the model.
        // The model then only writes the answer from those facts, and when it is unavailable the agents' own
        // summaries are the answer.
        $planned = [];
        if (!empty($opt['chat'])) {
            try {
                $planned = self::plan($question, $ctx, $opt);
            } catch (\Throwable $e) {
                error_log('ask plan: ' . $e->getMessage());
                $planned = [];
            }
        }
        $pre = '';
        foreach ($planned as $pc) {
            $res = self::runTool($ctx, $pc[0], $pc[1], $opt);
            $used[] = ['name' => $pc[0], 'args' => $pc[1], 'ok' => !empty($res['ok']), 'planned' => true];
            if (empty($res['ok'])) {
                continue;
            }
            if (!empty($res['section'])) {
                $sections[] = $res['section'];
            }
            if (!empty($res['panel'])) {
                $panels[] = $res['panel'];
            }
            if (!$firstToken && !empty($res['token'])) {
                $firstToken = $res['token'];
            }
            $pre .= "\n\n" . self::trimFacts((string) $res['text'], count($planned) > 2 ? 12 : 20);
        }
        $messages[] = ['role' => 'user', 'content' => $question . ($pre !== '' ? "\n\nFacts Proofhound's agents just gathered for this question (answer from these):" . $pre : '')];
        for ($round = 1; $round <= (Llm::available() ? self::MAX_ROUNDS : 0); $round++) {
            $s = $ctx->begin('think', $round === 1 ? 'Planning which tools to use' : 'Reading the tool results and deciding the next step');
            $withTools = $pre === '' && $calls < self::MAX_CALLS && $round < self::MAX_ROUNDS;
            $r = Llm::chat($messages, ['tools' => $withTools ? $tools : null, 'max_tokens' => 700, 'temperature' => 0.1]);
            if (!$r['ok']) {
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
                    $res = $calls <= self::MAX_CALLS ? self::runTool($ctx, $name, $args, $opt) : ['text' => 'Tool budget used up.', 'section' => null];
                    $used[] = ['name' => $name, 'args' => $args, 'ok' => !empty($res['ok'])];
                    if (!empty($res['section'])) {
                        $sections[] = $res['section'];
                    }
                    if (!empty($res['panel'])) {
                        $panels[] = $res['panel'];
                    }
                    if (!empty($res['pending']) && !in_array($res['pending']['type'], array_column($pending, 'type'), true)) {
                        $pending[] = $res['pending'];
                    }
                    if (!$firstToken && !empty($res['token'])) {
                        $firstToken = $res['token'];
                    }
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) dig($tc, 'id', 'call_' . $calls), 'content' => $res['text']];
                }
                continue;
            }
            $ctx->end($s, 'ok', 'Drafted the answer');
            // Some models write evidence tags in full-width brackets (【E1】); the site and the verifier read [E1].
            $answer = Llm::tidy(str_replace(["\u{3010}", "\u{3011}"], [' [', ']'], $r['text']));
            $answer = preg_replace('/ +\[/', ' [', $answer);
            break;
        }

        $mode = 'llm';
        $reason = '';
        $rejected = [];
        if ($answer !== null) {
            $s = $ctx->begin('verify', 'Checking the answer against the evidence ledger');
            $v = Verifier::check($answer, $L);
            // Readings, not signals: a draft that calls the chart bullish or bearish, or a buy or sell signal, is
            // sent back like a draft with an untraced figure.
            $dir = Verifier::directional($answer);
            // An answer with no figures has nothing to trace: an honest "the data does not say" is accepted as it is.
            if (!$v['ok'] || $dir) {
                $bad = array_slice(array_column($v['flagged'], 'figure'), 0, 6);
                $rejected[] = ['draft' => $answer, 'flagged' => $v['flagged'], 'directional' => $dir];
                $messages[] = ['role' => 'assistant', 'content' => $answer];
                $fix = [];
                if (!$v['ok']) {
                    $fix[] = ($v['total'] === 0 ? 'Your answer cited no figures.' : 'These figures are not in the facts: ' . implode(', ', $bad) . '.') . ' Copy every number exactly as shown with its tag. A number that came from the question goes in words (a one SOL buy).';
                }
                if ($dir) {
                    $fix[] = 'Your answer made a call (' . implode(', ', $dir) . '). Give readings, not signals: say what the figures show, such as above or below an average, the RSI level or how near support is, without calling it bullish or bearish, a buy or sell signal, or saying which way the price will go.';
                }
                $messages[] = ['role' => 'user', 'content' => implode(' ', $fix) . ' Rewrite the answer.'];
                $r = Llm::chat($messages, ['max_tokens' => 600, 'temperature' => 0.1]);
                $answer = $r['ok'] ? Llm::tidy(str_replace(["\u{3010}", "\u{3011}"], [' [', ']'], $r['text'])) : null;
                $retryError = $r['ok'] ? null : $r['error'];
                $v = $answer !== null ? Verifier::check($answer, $L) : ['ok' => false, 'total' => 0, 'flagged' => []];
                $dir = $answer !== null ? Verifier::directional($answer) : [];
                if (!$v['ok'] || $dir || $answer === null || $answer === '') {
                    if ($answer !== null) {
                        $rejected[] = ['draft' => $answer, 'flagged' => $v['flagged'], 'directional' => $dir];
                    }
                    $reason = $retryError ? 'the model did not answer the rewrite request' : (!$v['ok'] ? ($v['total'] === 0 ? 'the answer cited no figures' : count($v['flagged']) . ' figure(s) were not in the evidence') : 'the answer called the price ' . implode(', ', $dir) . ' instead of giving readings');
                    $answer = null;
                }
            }
            $ctx->end($s, $answer !== null ? 'ok' : 'warn', $answer !== null ? 'Every figure in the answer is in the ledger' : 'Answer rejected (' . $reason . '); using the tools\' own memos');
        }
        if ($answer === null) {
            $mode = 'fallback';
            $parts = [];
            foreach ($sections as $sec) {
                $parts[] = '**' . $sec['title'] . ':** ' . $sec['summary'];
            }
            $answer = $parts ? implode("\n\n", $parts) : 'I could not answer this with my tools. Name a token (for example BONK or PAXG) or paste a wallet address, and say what you want to see: its chart, its risks, its top traders.';
        }
        return [
            'ok' => true,
            'subject' => $firstToken ? $firstToken['subject'] : ['name' => 'Question', 'symbol' => 'ASK', 'image' => null, 'mint' => null],
            'f' => [],
            'answer' => $answer,
            'sections' => array_map(function ($x) {
                return ['title' => $x['title'], 'md' => $x['md']];
            }, $sections),
            'data' => ['question' => $question, 'tools' => $used, 'answer_mode' => $mode, 'model' => $model, 'reject_reason' => $reason, 'rejected' => $rejected, 'pending' => $pending, 'panels' => array_slice($panels, 0, 6)],
            'checks' => $firstToken ? $firstToken['checks'] : [],
            'risk' => $firstToken ? $firstToken['risk'] : null,
        ];
    }

    // ---------- The planner: several agents per question, chosen without the model ----------

    // Words that are never a token name in a question.
    const PLAN_STOP = ['chart', 'charts', 'price', 'prices', 'token', 'tokens', 'coin', 'coins', 'safe', 'check', 'risk', 'risks', 'risky', 'rug', 'pull', 'watch', 'top', 'traders', 'trader', 'holders', 'holder', 'whales', 'whale', 'supply', 'swings', 'market', 'mood', 'today', 'why', 'move', 'moved', 'moving', 'show', 'me', 'the', 'full', 'everything', 'all', 'tell', 'about', 'is', 'it', 'its', 'a', 'an', 'to', 'buy', 'sell', 'good', 'what', 'how', 'and', 'of', 'for', 'on', 'in', 'please', 'analysis', 'analyze', 'analyse', 'technical', 'technicals', 'wallet', 'trades', 'graph', 'now', 'right', 'this', 'that', 'do', 'does', 'can', 'could', 'should', 'would', 'i', 'you', 'my', 'want', 'see', 'look', 'give', 'get', 'who', 'made', 'money', 'most', 'doing', 'going', 'up', 'down', 'pump', 'dump', 'pumped', 'dumped', 'deep', 'dive', 'report', 'research', 'scan', 'info', 'details', 'detail', 'with', 'at', 'are', 'there', 'any', 'scam', 'legit', 'honeypot', 'liquidity', 'locked', 'unlock', 'unlocks', 'volatile', 'volatility', 'trend', 'rsi', 'support', 'resistance', 'new', 'latest', 'some', 'much', 'many', 'will', 'be', 'or', 'not', 'yet', 'still', 'worth', 'it?', 'vs', 'versus', 'compare', 'cek', 'harga', 'grafik', 'aman', 'dong', 'tolong', 'gimana', 'bagaimana', 'apa', 'apakah', 'ini', 'itu', 'yang', 'dan', 'beli', 'jual', 'lihat', 'coba', 'saya', 'aku', 'mau', 'ingin', 'tampilkan', 'semua', 'lengkap', 'fitur', 'siapa', 'kenapa', 'naik', 'turun', 'bisa', 'gak', 'nggak', 'tidak', 'ya', 'nya', 'solana', 'crypto', 'dex', 'dexes', 'network', 'fees', 'fee', 'busy', 'graduate', 'graduated', 'launchpad', 'news', 'headlines', 'usd', 'ath', 'fdv', 'nft', 'ai', 'ok', 'hi', 'hello', 'thanks'];
    // Large coins that do not live on Solana as their main market: shown with the coin overview.
    const PLAN_COINS = ['btc' => 'bitcoin', 'bitcoin' => 'bitcoin', 'eth' => 'ethereum', 'ethereum' => 'ethereum', 'bnb' => 'binancecoin', 'xrp' => 'ripple', 'doge' => 'dogecoin', 'dogecoin' => 'dogecoin', 'ada' => 'cardano', 'cardano' => 'cardano', 'ton' => 'the-open-network', 'trx' => 'tron', 'avax' => 'avalanche-2', 'link' => 'chainlink', 'ltc' => 'litecoin', 'dot' => 'polkadot', 'sui' => 'sui', 'hype' => 'hyperliquid', 'xlm' => 'stellar', 'near' => 'near'];
    const PLAN_MAX = 5;

    // The tools for a question about one token, by what the question asks. Several, so the answer shows
    // more than one view: a chart question also gets the swings and the safety verdict.
    public static function tokenTools(string $l): array
    {
        if (preg_match('/\b(everything|full|all|deep dive|complete|semua|lengkap|research|report)\b/', $l)) {
            return ['investigate_token', 'chart_check', 'price_swings', 'rug_pull_watch', 'top_traders'];
        }
        $out = [];
        if (preg_match('/\b(charts?|graph|grafik|technicals?|technical analysis|rsi|trend|support|resistance|moving average|price action|harga|price)\b/', $l)) {
            $out = array_merge($out, ['chart_check', 'price_swings']);
        }
        if (preg_match('/\b(why|moved?|moving|pump(ed|ing)?|dump(ed|ing)?|crash(ed)?|naik|turun|kenapa)\b/', $l)) {
            $out = array_merge($out, ['explain_move', 'chart_check']);
        }
        if (preg_match('/\b(volatil\w*|swings?|how much (could|can) i lose|risky price)\b/', $l)) {
            $out = array_merge($out, ['price_swings', 'chart_check']);
        }
        if (preg_match('/\b(rug|liquidity|pulled|locked|lock)\b/', $l)) {
            $out = array_merge($out, ['rug_pull_watch', 'investigate_token']);
        }
        if (preg_match('/\b(traders?|winners?|who (made|is making)|profit|whales?|holders?|siapa)\b/', $l)) {
            $out = array_merge($out, ['top_traders', 'whale_tracker']);
        }
        if (preg_match('/\b(supply|circulating|unlocks?|dilution|printed?|mint(ed)?)\b/', $l)) {
            $out = array_merge($out, ['supply_check']);
        }
        if (preg_match('/\b(safe|risks?|risky|scam|legit|honeypot|trust|aman|should i|worth|good|buy|beli)\b/', $l)) {
            $out = array_merge($out, ['investigate_token', 'rug_pull_watch', 'chart_check']);
        }
        if (!$out) {
            $out = ['investigate_token', 'chart_check'];
        } elseif (!in_array('investigate_token', $out, true) && count($out) < 3) {
            $out[] = 'investigate_token';
        }
        return array_slice(array_values(array_unique($out)), 0, self::PLAN_MAX);
    }

    // Candidate names for the token a question is about: $TAGS first, then CAPITAL words, then the other words.
    public static function planTerms(string $q): array
    {
        $out = [];
        foreach (\Proofhound\Resolver::terms($q) as $w) {
            $w = trim($w, "?!.,'\"");
            if ($w === '' || in_array(strtolower($w), self::PLAN_STOP, true) || strlen($w) < 2 || strlen($w) > 20 || is_numeric($w)) {
                continue;
            }
            $out[] = $w;
        }
        return array_slice($out, 0, 3);
    }

    // [[tool, args], ...] for this question, or [] when the model should decide (trades, the user's own wallet).
    public static function plan(string $q, Ctx $ctx, array $opt = []): array
    {
        $l = strtolower($q);
        if (preg_match('/\bmy (wallet|portfolio|account|holdings|bags|practice)\b|\bpractice account\b|\b(swap|convert)\b|\b(buy|sell)\s+[\d.]+/', $l)) {
            return [];
        }
        $plan = [];
        $add = function ($name, array $args = []) use (&$plan) {
            foreach ($plan as $p) {
                if ($p[0] === $name) {
                    return;
                }
            }
            if (count($plan) < self::PLAN_MAX && ($name === 'coin_overview' || in_array($name, array_map(function ($t) {
                return $t['function']['name'];
            }, self::coreTools()), true) || Registry::byField('mcp', $name))) {
                $plan[] = [$name, $args];
            }
        };
        $tokenArgs = function (string $tool, string $mint) {
            return in_array($tool, ['investigate_token', 'explain_move'], true) ? ['query' => $mint] : ['token' => $mint, 'coin' => $mint];
        };
        // A pasted address: a token gets the token tools, a wallet the wallet tools.
        $addr = \Proofhound\Resolver::extractAddress($q);
        if ($addr) {
            $t = \Proofhound\Resolver::resolveAddress($addr, $ctx);
            if ($t['type'] === 'token') {
                foreach (self::tokenTools($l) as $tool) {
                    $add($tool, $tokenArgs($tool, $addr));
                }
            } elseif ($t['type'] === 'wallet') {
                $add('wallet_xray', ['address' => $addr]);
                $add('wallet_trades', ['wallet' => $addr]);
                $add('money_trail', ['wallet' => $addr]);
            }
            return $plan;
        }
        // A named token or coin.
        $tried = 0;
        foreach (self::planTerms($q) as $term) {
            $lt = strtolower($term);
            if (isset(self::PLAN_COINS[$lt])) {
                $add('coin_overview', ['coin' => self::PLAN_COINS[$lt]]);
                return $plan;
            }
            if (++$tried > 2) {
                break;
            }
            $t = \Proofhound\Resolver::resolveTerm($term, $ctx);
            $mint = $t['type'] === 'token' && !empty($t['mint']) ? (string) $t['mint'] : ($t['type'] === 'choose' && !empty($t['options'][0]['mint']) ? (string) $t['options'][0]['mint'] : '');
            if ($mint !== '') {
                foreach (self::tokenTools($l) as $tool) {
                    $add($tool, $tokenArgs($tool, $mint));
                }
                return $plan;
            }
        }
        // No token named: a follow-up such as "and its chart?" is about the token of the turn before.
        $last = isset($opt['last_mint']) && is_sol_address((string) $opt['last_mint']) ? (string) $opt['last_mint'] : '';
        if ($last !== '' && preg_match('/\b(its?|this|that|the token|same|chart|grafik|traders?|holders?|whales?|supply|rug|liquidity|swings?|safe|risks?|why|moved?)\b/', $l) && !preg_match('/\b(market|solana|network|dex(es)?|launchpad|news)\b/', $l)) {
            foreach (self::tokenTools($l) as $tool) {
                $add($tool, $tokenArgs($tool, $last));
            }
            return $plan;
        }
        // The market as a whole.
        if (preg_match('/\b(market|mood|risk[- ]?on|risk[- ]?off|today|pasar|bullish|bearish)\b/', $l)) {
            $add('market_regime');
            $add('market_brief');
        }
        if (preg_match('/\b(news|headlines?|berita)\b/', $l)) {
            $add('crypto_news');
        }
        if (preg_match('/\b(graduat\w*|launchpads?|pump\.?fun|bonding)\b/', $l)) {
            $add('launchpad_radar');
            $add('graduation_report');
        }
        if (preg_match('/\b(new (tokens?|pools?|coins?|listings?)|just launched)\b/', $l)) {
            $add('new_pools');
            $add('listing_radar');
        }
        if (preg_match('/\b(network|congest\w*|fees?|gas|tps|busy)\b/', $l)) {
            $add('solana_network');
        }
        if (preg_match('/\bdex(es|s)?\b/', $l)) {
            $add('dex_leaderboard');
        }
        if (preg_match('/\b(funding|futures|perps?|longs?|shorts?)\b/', $l)) {
            $add('funding_radar');
        }
        return $plan;
    }

    // A tool's fact text cut to its summary, the first $max facts and its checks, to keep the model's input small.
    public static function trimFacts(string $text, int $max): string
    {
        $out = [];
        $facts = 0;
        $inChecks = false;
        foreach (explode("\n", $text) as $line) {
            if (strpos($line, 'Checks:') === 0) {
                $inChecks = true;
                $out[] = $line;
                continue;
            }
            if (!$inChecks && preg_match('/^E\d+ \| /', $line)) {
                if (++$facts > $max) {
                    continue;
                }
            }
            if ($inChecks && count($out) > $max + 12) {
                continue;
            }
            $out[] = mb_strimwidth($line, 0, 420, "\u{2026}");
        }
        return implode("\n", $out);
    }

    // What a tool found, as a card for the chat: the subject, its verdict, charts, the checks and one table.
    // Every figure in it is evidence of this run's ledger, so its tags open the same sources as the answer's.
    public static function panel(array $T, array $memo, string $title, string $name): array
    {
        $S = isset($T['subject']) && is_array($T['subject']) ? $T['subject'] : [];
        $d = isset($T['data']) && is_array($T['data']) ? $T['data'] : [];
        $thin = function (array $pts) {
            $pts = array_values($pts);
            $n = count($pts);
            if ($n <= 140) {
                return $pts;
            }
            $step = $n / 140;
            $out = [];
            for ($i = 0; $i < 140; $i++) {
                $out[] = $pts[(int) floor($i * $step)];
            }
            $out[] = $pts[$n - 1];
            return $out;
        };
        $charts = [];
        foreach ((array) (isset($d['charts']) ? $d['charts'] : []) as $ch) {
            if (isset($ch['points']) && is_array($ch['points']) && count($ch['points']) >= 2 && count($charts) < 2) {
                $charts[] = ['title' => (string) $ch['title'], 'label' => isset($ch['label']) ? (string) $ch['label'] : 'Value', 'kind' => isset($ch['kind']) ? (string) $ch['kind'] : 'usd', 'date' => isset($ch['date']) ? (string) $ch['date'] : 'M j', 'points' => $thin(array_map(function ($p) {
                    return [(int) $p[0], (float) $p[1]];
                }, $ch['points']))];
            }
        }
        if (!$charts && !empty($d['series']) && is_array($d['series']) && count($d['series']) >= 2) {
            $charts[] = ['title' => 'Daily price', 'label' => 'Daily close', 'kind' => 'usd', 'date' => 'M j', 'points' => $thin(array_map(function ($p) {
                return [(int) $p[0], (float) $p[1]];
            }, $d['series']))];
        }
        $table = null;
        foreach ((array) (isset($d['tables']) ? $d['tables'] : []) as $tb) {
            if (!empty($tb['rows']) && !empty($tb['cols'])) {
                $table = ['title' => (string) $tb['title'], 'cols' => $tb['cols'], 'rows' => array_slice($tb['rows'], 0, 5), 'more' => max(0, count($tb['rows']) - 5)];
                break;
            }
        }
        $checks = [];
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'unknown' => 0];
        foreach ((array) (isset($T['checks']) ? $T['checks'] : []) as $c) {
            $st = isset($counts[$c['status']]) ? $c['status'] : 'unknown';
            $counts[$st]++;
            $checks[] = ['label' => (string) $c['label'], 'status' => $st, 'detail' => (string) $c['detail']];
        }
        // What needs attention first; a card shows six.
        usort($checks, function ($a, $b) {
            $o = ['fail' => 0, 'warn' => 1, 'pass' => 2, 'unknown' => 3];
            return $o[$a['status']] <=> $o[$b['status']];
        });
        return [
            'tool' => $name,
            'title' => $title,
            'subject' => ['symbol' => isset($S['symbol']) ? (string) $S['symbol'] : '', 'name' => isset($S['name']) ? (string) $S['name'] : '', 'image' => isset($S['image']) ? $S['image'] : null, 'mint' => isset($S['mint']) ? $S['mint'] : null, 'address' => isset($S['address']) ? $S['address'] : null],
            'risk' => !empty($T['risk']['level']) ? ['level' => (string) $T['risk']['level'], 'score' => (int) $T['risk']['score']] : null,
            'decision' => isset($d['decision']) && is_string($d['decision']) ? $d['decision'] : null,
            'summary' => (string) $memo['summary'],
            'charts' => $charts,
            'checks' => array_slice($checks, 0, 6),
            'counts' => $counts,
            'table' => $table,
        ];
    }

    // A coin that is not a Solana token (Bitcoin, Ethereum and the like): price, size, changes and a 30 day chart.
    private static function coinTool(Ctx $ctx, string $id): array
    {
        $L = $ctx->L;
        $id = strtolower(trim($id));
        if (!preg_match('/^[a-z0-9][a-z0-9.\-]{0,60}$/', $id)) {
            return ['ok' => false, 'text' => 'Unknown coin.', 'section' => null];
        }
        $s = $ctx->begin('fetch', 'Reading ' . $id . ' on CoinGecko: price, size and thirty days of prices');
        $r = $ctx->cg->batch([
            'mk' => ['path' => '/coins/markets', 'params' => ['vs_currency' => 'usd', 'ids' => $id, 'price_change_percentage' => '24h,7d,30d'], 'ttl' => 120, 'label' => 'Coin market data', 'docs' => 'coins-markets'],
            'ch' => ['path' => '/coins/' . rawurlencode($id) . '/market_chart', 'params' => ['vs_currency' => 'usd', 'days' => 30, 'interval' => 'daily'], 'ttl' => 600, 'label' => 'Thirty days of daily prices', 'docs' => 'coins-id-market-chart'],
        ]);
        $m = $r['mk']['ok'] && !empty($r['mk']['json'][0]) ? $r['mk']['json'][0] : null;
        if (!$m) {
            $ctx->end($s, 'error', 'CoinGecko has no market data for it');
            return ['ok' => false, 'text' => 'CoinGecko has no market data for ' . $id . '.', 'section' => null];
        }
        $c = $r['mk']['call'];
        $sym = strtoupper((string) $m['symbol']);
        $L->prefix = $sym . ': ';
        $f = [
            'price' => $L->add($c, 'Price', num($m['current_price']), 'usd', '[0].current_price'),
            'mcap' => $L->add($c, 'Market cap', num($m['market_cap']), 'usd_c', '[0].market_cap'),
            'rank' => $L->add($c, 'Market cap rank', num(isset($m['market_cap_rank']) ? $m['market_cap_rank'] : null), 'count', '[0].market_cap_rank'),
            'vol' => $L->add($c, '24h trading volume', num($m['total_volume']), 'usd_c', '[0].total_volume'),
            'c24' => $L->add($c, '24h price change', num(isset($m['price_change_percentage_24h_in_currency']) ? $m['price_change_percentage_24h_in_currency'] : null), 'pct', '[0].price_change_percentage_24h_in_currency'),
            'c7' => $L->add($c, '7d price change', num(isset($m['price_change_percentage_7d_in_currency']) ? $m['price_change_percentage_7d_in_currency'] : null), 'pct', '[0].price_change_percentage_7d_in_currency'),
            'c30' => $L->add($c, '30d price change', num(isset($m['price_change_percentage_30d_in_currency']) ? $m['price_change_percentage_30d_in_currency'] : null), 'pct', '[0].price_change_percentage_30d_in_currency'),
            'ath' => $L->add($c, 'All-time high', num(isset($m['ath']) ? $m['ath'] : null), 'usd', '[0].ath'),
            'athc' => $L->add($c, 'Distance from the all-time high', num(isset($m['ath_change_percentage']) ? $m['ath_change_percentage'] : null), 'pct', '[0].ath_change_percentage'),
        ];
        $L->prefix = '';
        $pts = [];
        if ($r['ch']['ok']) {
            foreach ((array) dig($r['ch']['json'], 'prices', []) as $p) {
                if (is_array($p) && isset($p[0], $p[1])) {
                    $pts[] = [(int) ($p[0] / 1000), (float) $p[1]];
                }
            }
        }
        $ctx->end($s, 'ok', $sym . ' read');
        $name = (string) $m['name'];
        $sum = '**' . $name . ' (' . $sym . ')** trades at ' . $L->t($f['price']) . ($L->has($f['rank']) ? ', number ' . $L->t($f['rank']) . ' by market cap' : '') . ($L->has($f['mcap']) ? ' at ' . $L->t($f['mcap']) : '') . '.'
            . ($L->has($f['c24']) ? ' It moved ' . $L->t($f['c24']) . ' over 24h' . ($L->has($f['c7']) ? ', ' . $L->t($f['c7']) . ' over 7d' : '') . ($L->has($f['c30']) ? ' and ' . $L->t($f['c30']) . ' over 30d' : '') . '.' : '')
            . ($L->has($f['athc']) ? ' It is ' . $L->t($f['athc']) . ' from its all-time high of ' . $L->t($f['ath']) . '.' : '')
            . ' It is not a Solana token, so the Solana checks (mint, pools, holders) do not apply.';
        $lines = [];
        $ev = $L->evidence();
        foreach ($f as $id2) {
            if ($id2) {
                $lines[] = $id2 . ' | ' . $ev[$id2]['label'] . ' | ' . $ev[$id2]['display'];
            }
        }
        $T = ['subject' => ['symbol' => $sym, 'name' => $name, 'image' => isset($m['image']) ? $m['image'] : null, 'mint' => null], 'data' => ['charts' => count($pts) >= 2 ? [['title' => $sym . ' over thirty days', 'label' => 'Daily price', 'points' => $pts]] : []], 'checks' => [], 'risk' => null];
        return [
            'ok' => true,
            'text' => "Coin overview of " . $sym . "\nSummary: " . Markdown::plain($sum) . "\nFacts (TAG | label | value):\n" . implode("\n", $lines),
            'section' => ['title' => 'Coin overview of ' . $sym, 'summary' => $sum, 'md' => $sum],
            'panel' => self::panel($T, ['summary' => $sum], 'Coin overview', 'coin_overview'),
        ];
    }

    // Runs one tool into the shared ledger and returns the facts it produced as tagged lines.
    private static function runTool(Ctx $ctx, string $name, array $a, array $opt = []): array
    {
        $L = $ctx->L;
        $before = $L->count();
        $client = isset($opt['client']) ? (string) $opt['client'] : '';
        if (in_array($name, ['my_wallet', 'wallet_swap'], true)) {
            return self::walletTool($ctx, $name, $a, $opt);
        }
        if (in_array($name, ['account_portfolio', 'demo_swap', 'set_price_alert'], true)) {
            return self::accountTool($ctx, $name, $a, $client, $opt);
        }
        if ($name === 'coingecko_sdk') {
            return self::sdkTool($ctx, $a);
        }
        if ($name === 'coin_overview') {
            return self::coinTool($ctx, (string) (isset($a['coin']) ? $a['coin'] : ''));
        }
        $reg = Registry::byField('mcp', $name);
        if ($reg && empty($reg['hidden'])) {
            $argName = Registry::argName($reg);
            $arg = $argName && isset($a[$argName]) ? trim((string) $a[$argName]) : '';
            $ropt = ['arg' => $arg, 'source' => 'ask'];
            if ($arg !== '' && is_sol_address($arg)) {
                $ropt += ['mint' => $arg, 'address' => $arg];
            }
            if ($reg['needs'] === 'wallet' && $arg === '' && $client !== '' && Demo::has($client)) {
                $ropt['holdings'] = Demo::holdingsForSkill($client);
                $ropt['label'] = 'Practice account';
            }
            if ($arg === '' && !in_array($reg['needs'], ['none'], true) && empty($reg['optional']) && empty($ropt['holdings'])) {
                return ['ok' => false, 'text' => $reg['label'] . ' needs an argument (' . $reg['needs'] . ').', 'section' => null];
            }
            try {
                $T = $reg['class']::collect($ctx, $ropt);
                $memo = $T['ok'] ? $reg['class']::memo($T, $L) : null;
            } catch (\Throwable $e) {
                $T = ['ok' => false, 'error' => $e->getMessage()];
                $memo = null;
            }
            $L->prefix = '';
            $ctx->tag = '';
            if (!$T['ok'] || !$memo) {
                return ['ok' => false, 'text' => 'The tool failed: ' . (isset($T['error']) ? $T['error'] : 'no data'), 'section' => null];
            }
            return self::factsResult($L, $before, $T, $memo, $reg['label'], $name, null);
        }
        $T = null;
        $memo = null;
        $title = '';
        $mint = null;
        $resolve = function ($q) use ($ctx) {
            $q = trim((string) $q);
            if (is_sol_address($q)) {
                return ['type' => 'token', 'mint' => $q, 'symbol' => ''];
            }
            $t = Resolver::resolveTerm(preg_replace('/^\$/', '', $q), $ctx);
            if ($t['type'] === 'choose') {
                $o = $t['options'][0];
                return ['type' => 'token', 'mint' => $o['mint'], 'symbol' => $o['symbol']];
            }
            return $t;
        };
        $prefix = function ($sym) use ($L, $ctx) {
            $tag = strtoupper(str_replace('$', '', (string) $sym));
            $L->prefix = $tag !== '' ? $tag . ': ' : '';
            $ctx->tag = $tag;
        };
        switch ($name) {
            case 'investigate_token':
            case 'explain_move':
            case 'guard_swap':
                $t = $resolve(isset($a['query']) ? $a['query'] : (isset($a['token']) ? $a['token'] : ''));
                if ($t['type'] !== 'token') {
                    return ['ok' => false, 'text' => 'Could not resolve the token: ' . (isset($t['note']) ? $t['note'] : 'unknown'), 'section' => null];
                }
                $prefix(isset($t['symbol']) ? $t['symbol'] : '');
                if ($name === 'investigate_token') {
                    $T = Token::collect($ctx, $t['mint'], ['light' => true]);
                    $memo = $T['ok'] ? Token::memo($T, $L) : null;
                    $title = 'Token check';
                } elseif ($name === 'explain_move') {
                    $T = Move::collect($ctx, $t['mint']);
                    $memo = $T['ok'] ? Move::memo($T, $L) : null;
                    $title = 'Why it moved';
                } else {
                    $T = Guard::collect($ctx, $t['mint'], isset($a['amount_sol']) ? (float) $a['amount_sol'] : 1.0);
                    $memo = $T['ok'] ? Guard::memo($T, $L) : null;
                    $title = 'Check before you buy';
                }
                $mint = $t['mint'];
                break;
            case 'compare_tokens':
                $targets = [];
                foreach (array_slice(isset($a['tokens']) && is_array($a['tokens']) ? $a['tokens'] : [], 0, 3) as $q) {
                    $t = $resolve($q);
                    if ($t['type'] === 'token') {
                        $targets[] = ['mint' => $t['mint'], 'symbol' => isset($t['symbol']) ? $t['symbol'] : ''];
                    }
                }
                if (count($targets) < 2) {
                    return ['ok' => false, 'text' => 'Need two resolvable tokens to compare.', 'section' => null];
                }
                $T = Compare::collect($ctx, $targets);
                $memo = $T['ok'] ? Compare::memo($T, $L) : null;
                $title = 'Comparison';
                break;
            case 'wallet_xray':
                if (!is_sol_address(isset($a['address']) ? $a['address'] : '')) {
                    return ['ok' => false, 'text' => 'That is not a Solana address.', 'section' => null];
                }
                $T = Wallet::collect($ctx, $a['address']);
                $memo = $T['ok'] ? Wallet::memo($T, $L) : null;
                $title = 'Wallet scan';
                break;
            case 'market_brief':
                $T = Brief::collect($ctx);
                $memo = $T['ok'] ? Brief::memo($T, $L) : null;
                $title = 'Solana market brief';
                break;
            case 'crypto_news':
                $w = isset($a['wallet']) ? trim((string) $a['wallet']) : '';
                if ($w !== '' && !is_sol_address($w)) {
                    return ['ok' => false, 'text' => 'That is not a Solana address.', 'section' => null];
                }
                $T = News::collect($ctx, $w !== '' ? $w : null);
                $memo = $T['ok'] ? News::memo($T, $L) : null;
                $title = 'In the news';
                break;
            case 'new_pools':
                $T = Scout::collect($ctx, false);
                $memo = $T['ok'] ? Scout::memo($T, $L) : null;
                $title = 'New tokens, checked';
                break;
            default:
                return ['ok' => false, 'text' => 'Unknown tool ' . $name, 'section' => null];
        }
        $L->prefix = '';
        $ctx->tag = '';
        if (!$T || !$T['ok'] || !$memo) {
            return ['ok' => false, 'text' => 'The tool failed: ' . ($T && isset($T['error']) ? $T['error'] : 'no data'), 'section' => null];
        }
        return self::factsResult($L, $before, $T, $memo, $title, $name, $mint);
    }

    // CoinGecko's MCP server: runs the model's SDK code there, records the call, and returns the numeric leaves of
    // the result as tagged facts, so the verifier traces any figure the answer takes from it.
    public static function sdkTool(Ctx $ctx, array $a): array
    {
        $runKey = $ctx->runId !== null ? $ctx->runId : spl_object_hash($ctx);
        if (self::$sdk === null || self::$sdkRun !== $runKey) {
            self::$sdk = new CgMcp($ctx->L);
            self::$sdkRun = $runKey;
        }
        $code = trim((string) (isset($a['code']) ? $a['code'] : ''));
        $intent = trim((string) (isset($a['intent']) ? $a['intent'] : ''));
        $s = $ctx->begin('fetch', 'Reading CoinGecko through its MCP server' . ($intent !== '' ? ': ' . mb_substr($intent, 0, 60) : ''));
        $r = self::$sdk->execute($code, $intent);
        if (!$r['ok']) {
            $ctx->end($s, 'warn', mb_substr((string) $r['error'], 0, 160));
            return ['ok' => false, 'text' => 'The CoinGecko SDK call failed: ' . $r['error'] . (strpos((string) $r['error'], 'At most') === 0 ? '' : ' Fix the code and call again if needed.'), 'section' => null];
        }
        $L = $ctx->L;
        $fields = isset($a['fields']) && is_array($a['fields']) ? array_slice(array_map('strval', $a['fields']), 0, 20) : [];
        $ids = CgMcp::facts($L, $r['call'], $r['result'], 'CoinGecko' . ($intent !== '' ? ' (' . mb_substr($intent, 0, 40) . ')' : ''), $fields);
        $ctx->end($s, 'ok', count($ids) . ' figures read');
        if (!$ids) {
            return ['ok' => true, 'text' => "CoinGecko SDK result (no figures):\n" . mb_substr($r['text'], 0, 1500), 'section' => null];
        }
        $ev = $L->evidence();
        $lines = [];
        $short = [];
        foreach ($ids as $i => $id) {
            $lines[] = $id . ' | ' . $ev[$id]['label'] . ' | ' . $ev[$id]['display'];
            if ($i < 6) {
                $short[] = $ev[$id]['label'] . ' ' . $ev[$id]['display'] . ' [' . $id . ']';
            }
        }
        $summary = 'From CoinGecko\'s MCP server: ' . implode('; ', $short) . '.';
        return [
            'ok' => true,
            'text' => "CoinGecko data (official MCP server)\nFacts (TAG | label | value):\n" . implode("\n", $lines),
            'section' => ['title' => 'CoinGecko data', 'summary' => $summary, 'md' => $summary],
        ];
    }

    // The tool's new ledger entries as tagged lines, the deciding ones first, with its checks.
    private static function factsResult($L, int $before, array $T, array $memo, string $title, string $name, $mint): array
    {
        $lines = [];
        $i = 0;
        foreach ($L->evidence() as $e) {
            if (++$i <= $before) {
                continue;
            }
            if ($e['unit'] === 'text' && mb_strlen($e['display']) > 120) {
                continue;
            }
            // The facts that decide most questions go first; the free tier of most model APIs counts every token.
            $key = preg_match('/(Price|liquidity|volume|Risk score|Market cap|top 10|Holder count|impact|Round-trip|authority|24h|7d|trust score|pool|buy|Failed checks|Caution checks|Decision|Fill|Tokens|SOL back|wins|value|share)/i', $e['label']);
            $lines[] = [$key ? 0 : 1, $e['id'] . ' | ' . $e['label'] . ' | ' . $e['display']];
        }
        usort($lines, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        $lines = array_column(array_slice($lines, 0, 40), 1);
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
        $sym = isset($T['subject']['symbol']) ? strtoupper((string) $T['subject']['symbol']) : '';
        $head = $title . ($sym && !in_array($name, ['market_brief', 'new_pools', 'crypto_news', 'wallet_xray'], true) && !Registry::byField('mcp', $name) ? ' of ' . $sym : '');
        $text = $head . "\nSummary: " . Markdown::plain($memo['summary']) . "\nFacts (TAG | label | value):\n" . implode("\n", $lines) . ($checks ? "\nChecks:\n" . implode("\n", $checks) : '');
        $md = $memo['summary'];
        foreach ($memo['sections'] as $sec) {
            if (in_array($sec['title'], ['Market', 'On Solana', 'Drivers', 'Allocation', 'Movers among large Solana coins', 'Headlines and how the coins moved since', 'Headlines that touch your holdings'], true)) {
                $md .= "\n\n" . $sec['md'];
            }
        }
        return [
            'ok' => true,
            'text' => $text,
            'section' => ['title' => $head, 'summary' => $memo['summary'], 'md' => $md],
            'panel' => self::panel($T, $memo, $title, $name),
            'token' => $name === 'investigate_token' ? ['subject' => $T['subject'], 'checks' => $T['checks'], 'risk' => $T['risk']] : ($mint ? ['subject' => $T['subject'], 'checks' => [], 'risk' => null] : null),
        ];
    }
    // Tools that act on the visitor's practice account. Figures they return are recorded in this run's ledger.
    private static function accountTool(Ctx $ctx, string $name, array $a, string $client, array $opt = []): array
    {
        $L = $ctx->L;
        if ($client === '' || !Demo::has($client)) {
            return ['ok' => false, 'text' => 'The user has no practice account.', 'section' => null];
        }
        if ($name === 'account_portfolio') {
            $p = Demo::portfolio($client);
            $src = $L->addSource('Your practice account', '/account', $p);
            $lines = [];
            $e = $L->add($src, 'Practice account total value', round($p['total'], 2), 'usd', 'total');
            $lines[] = $e . ' | Practice account total value | ' . $L->d($e);
            $e = $L->add($src, 'Practice account result against cost', round($p['pnl'], 2), 'usd', 'pnl');
            $lines[] = $e . ' | Practice account result against cost | ' . $L->d($e);
            foreach (array_slice($p['items'], 0, 10) as $i => $it) {
                $sym = $it['symbol'];
                foreach ([['amount', 'amount', $it['amount']], ['value', 'usd', $it['value'] !== null ? round($it['value'], 2) : null], ['share', 'pct_abs', $it['share'] !== null ? round($it['share'], 2) : null], ['result', 'usd', $it['pnl'] !== null ? round($it['pnl'], 2) : null], ['24h change', 'pct', $it['chg24'] !== null ? round($it['chg24'], 2) : null]] as $x) {
                    $id = $L->add($src, $sym . ' ' . $x[0], $x[2], $x[1], 'items.' . $i . '.' . $x[0]);
                    if ($id) {
                        $lines[] = $id . ' | ' . $sym . ' ' . $x[0] . ' | ' . $L->d($id);
                    }
                }
                $lines[] = 'mint of ' . $sym . ': ' . $it['mint'];
            }
            return ['ok' => true, 'text' => "Practice account\nFacts (TAG | label | value):\n" . implode("\n", $lines), 'section' => ['title' => 'Your practice account', 'summary' => 'Read the practice account.', 'md' => 'See [your account](/account).']];
        }
        if ($name === 'demo_swap' && !empty($opt['chat'])) {
            return self::prepared($ctx, 'demo_swap', $a, null);
        }
        if ($name === 'demo_swap') {
            $res = Agent::run('swap', null, ['kind' => 'swap', 'client' => $client, 'mode' => 'demo', 'in' => isset($a['sell']) ? (string) $a['sell'] : '', 'out' => isset($a['buy']) ? (string) $a['buy'] : '', 'amount' => isset($a['amount']) ? (float) $a['amount'] : 0, 'max_risk' => isset($a['max_risk']) && $a['max_risk'] === 'Low' ? 'Low' : 'Moderate', 'actor' => 'agent', 'source' => 'ask', 'no_llm' => true, 'no_anchor' => true]);
            if (!$res['ok']) {
                return ['ok' => false, 'text' => 'The swap was not made: ' . $res['error'], 'section' => null];
            }
            $r = $res['report'];
            $d = $r['data'];
            $src = $L->addSource('Practice trade report ' . $r['id'], '/r/' . $r['id'], ['decision' => $d['decision'], 'amount' => $d['amount'], 'out_amount' => $d['out_amount']]);
            $e1 = $L->add($src, 'Swap: ' . $d['in']['symbol'] . ' sold', (float) $d['amount'], 'amount', 'amount');
            $e2 = $L->add($src, 'Swap: ' . $d['out']['symbol'] . ' received', $d['decision'] === 'EXECUTE' ? (float) $d['out_amount'] : null, 'amount', 'out_amount');
            $why = [];
            foreach ($r['checks'] as $c) {
                if ($c['status'] !== 'pass') {
                    $why[] = $c['label'] . ': ' . strtoupper($c['status']);
                }
            }
            $text = 'Practice trade ' . ($d['decision'] === 'EXECUTE' ? 'DONE' : 'STOPPED') . ' (report /r/' . $r['id'] . ")\nFacts (TAG | label | value):\n" . $e1 . ' | ' . $d['in']['symbol'] . ' sold | ' . $L->d($e1) . ($e2 ? "\n" . $e2 . ' | ' . $d['out']['symbol'] . ' received | ' . $L->d($e2) : '') . ($why ? "\nChecks not passed: " . implode(', ', $why) : '');
            // The swap is its own report with its own ledger: link it rather than copy its tagged figures here.
            $verdict = $d['decision'] === 'EXECUTE' ? 'Done in your practice account, with pretend money.' : 'Stopped by Check before you buy.';
            return ['ok' => true, 'text' => $text, 'section' => ['title' => 'Your demo swap', 'summary' => $verdict, 'md' => $verdict . ' Every figure of it is traced in [the swap report](/r/' . $r['id'] . ').']];
        }
        $rule = Watcher::parseRule(isset($a['rule']) ? (string) $a['rule'] : '');
        $rules = ['move_pct' => $rule['move_pct'], 'liq_drop_pct' => $rule['liq_drop_pct'], 'dir' => $rule['dir']];
        $w = Watcher::add($client, $rule['q'], $rules);
        return ['ok' => !empty($w['ok']), 'text' => !empty($w['ok']) ? 'Alert set: watching ' . (isset($w['symbol']) ? $w['symbol'] : $rule['q']) . ' (' . ($rules['dir'] === 'down' ? 'a drop' : ($rules['dir'] === 'up' ? 'a rise' : 'a move')) . ' of ' . $rules['move_pct'] . ' percent, or liquidity falling ' . $rules['liq_drop_pct'] . ' percent). Alerts appear on the Watch page and in Telegram if linked.' : 'The alert was not set: ' . (isset($w['error']) ? $w['error'] : 'unknown token'), 'section' => !empty($w['ok']) ? ['title' => 'Alert set', 'summary' => 'Watching ' . $rule['q'] . '.', 'md' => 'See [your watchlist](/watch).'] : null];
    }
    // The user's own wallet in the chat: read only once shared, trades only prepared.
    private static function walletTool(Ctx $ctx, string $name, array $a, array $opt): array
    {
        $L = $ctx->L;
        $w = !empty($opt['wallet']) ? (string) $opt['wallet'] : '';
        $k = !empty($opt['wallet_known']) ? (string) $opt['wallet_known'] : '';
        if ($w === '') {
            if ($k === '') {
                return ['ok' => false, 'text' => 'No wallet is connected on this site. Ask the user to connect one on the Account page, or to paste an address.', 'section' => null];
            }
            return [
                'ok' => false,
                'text' => 'The user has not shared the wallet with this chat yet. The app now shows them an Approve button. Tell them you need their approval to read the wallet and that you will answer as soon as they approve. Do not guess what it holds.',
                'section' => ['title' => 'Waiting for your approval', 'summary' => 'To answer, Proofhound needs to read your connected wallet. Tap Approve below to share it with this chat.', 'md' => ''],
                'pending' => ['type' => 'wallet_access', 'title' => 'Read your wallet ' . short_addr($k), 'detail' => 'Share the wallet connected on this site with this chat, so the assistant can read what it holds. It cannot move anything: every trade still needs your approval and your signature.', 'address' => $k],
            ];
        }
        if ($name === 'wallet_swap') {
            return self::prepared($ctx, 'wallet_swap', $a, $w);
        }
        $before = $L->count();
        $T = Wallet::collect($ctx, $w);
        $memo = $T['ok'] ? Wallet::memo($T, $L) : null;
        $L->prefix = '';
        $ctx->tag = '';
        if (!$T['ok'] || !$memo) {
            return ['ok' => false, 'text' => 'The wallet could not be read: ' . (isset($T['error']) ? $T['error'] : 'no data'), 'section' => null];
        }
        return self::factsResult($L, $before, $T, $memo, 'Your wallet', 'wallet_xray', null);
    }

    // A trade the user asked for, recorded and waiting for their approval in the chat. The amount and the
    // tokens become facts of this run (from the request), so the answer can cite them.
    private static function prepared(Ctx $ctx, string $type, array $a, $wallet): array
    {
        $L = $ctx->L;
        $sell = strtoupper(trim((string) (isset($a['sell']) ? $a['sell'] : '')));
        $buy = strtoupper(trim((string) (isset($a['buy']) ? $a['buy'] : '')));
        $amount = (float) (isset($a['amount']) ? $a['amount'] : 0);
        $risk = isset($a['max_risk']) && $a['max_risk'] === 'Low' ? 'Low' : 'Moderate';
        if ($sell === '' || $buy === '' || $amount <= 0) {
            return ['ok' => false, 'text' => 'Need the token to sell, the token to buy and an amount above zero.', 'section' => null];
        }
        $src = $L->addSource('Your request in this chat', '/chat', ['sell' => $sell, 'buy' => $buy, 'amount' => $amount]);
        $e = $L->add($src, 'Amount of ' . $sell . ' to sell', $amount, 'amount', 'amount');
        $where = $type === 'demo_swap' ? 'your practice account (pretend money)' : 'your wallet ' . short_addr((string) $wallet) . ' (real funds)';
        $title = ($type === 'demo_swap' ? 'Practice trade: ' : 'Swap from your wallet: ') . rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.') . ' ' . $sell . ' to ' . $buy;
        $detail = $type === 'demo_swap'
            ? 'Pretend money in your practice account. When you approve, Proofhound checks ' . $buy . ', gets a real Jupiter quote and stops anything riskier than ' . $risk . ' risk.'
            : 'From ' . short_addr((string) $wallet) . '. When you approve, Proofhound checks ' . $buy . ', gets a real Jupiter quote and builds the transaction, stopping anything riskier than ' . $risk . ' risk. Your wallet then asks you to sign; Proofhound never holds your key.';
        return [
            'ok' => true,
            'text' => 'Prepared, not done: sell ' . $e . ' | Amount of ' . $sell . ' to sell | ' . $L->d($e) . ' ' . $sell . ' for ' . $buy . ' in ' . $where . '. It waits for the user to tap Approve in the chat. Nothing was traded or sent yet.',
            'section' => ['title' => 'Waiting for your approval', 'summary' => 'Prepared: ' . $title . '. It waits for you to tap Approve below.', 'md' => ''],
            'pending' => ['type' => $type, 'title' => $title, 'detail' => $detail, 'sell' => $sell, 'buy' => $buy, 'amount' => $amount, 'max_risk' => $risk] + ($wallet ? ['address' => $wallet] : []),
        ];
    }
}
