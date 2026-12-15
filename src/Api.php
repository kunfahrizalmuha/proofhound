<?php
namespace Proofhound;

// Interfaces for other software: a Solana Action (Blink) that only builds a
// swap the Guard allows, an MCP server so other AI agents can call Proofhound
// as a tool, and a plain JSON guard endpoint.
class Api
{
    const SOLANA_MAINNET = 'solana:5eykt4UsFv8P8NJdTREpY1vzqKqZKvdp';

    // ---------- Solana Actions ----------

    public static function actionHeaders(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, Content-Encoding, Accept-Encoding, X-Action-Version, X-Blockchain-Ids');
        header('Access-Control-Expose-Headers: X-Action-Version, X-Blockchain-Ids');
        header('X-Action-Version: 2.4');
        header('X-Blockchain-Ids: ' . self::SOLANA_MAINNET);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }

    public static function actionsJson(): void
    {
        self::actionHeaders();
        echo json_enc(['rules' => [
            ['pathPattern' => '/guard', 'apiPath' => '/api/actions/guarded-swap'],
            ['pathPattern' => '/exit', 'apiPath' => '/api/actions/exit'],
            ['pathPattern' => '/api/actions/**', 'apiPath' => '/api/actions/**'],
        ]]);
    }

    public static function guardedSwap(string $method): void
    {
        self::actionHeaders();
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : null;
        $base = base_url();
        $self = $base . '/api/actions/guarded-swap';
        if ($method === 'GET') {
            $title = 'Check before you buy, with Proofhound';
            $icon = $base . '/assets/img/blink-icon.png';
            $desc = 'Proofhound checks this buy before it builds it: the price Jupiter gives you against the CoinGecko price, whether the creator can still print new tokens or freeze yours (read on Solana), the honeypot test, the money in its trading pools and whether you could sell it back. If the answer is Do not buy, no transaction is created.';
            $actions = [];
            if ($mint) {
                $cg = new CoinGecko(null);
                $t = $cg->get(CoinGecko::sToken($mint));
                $sym = $t['ok'] ? (string) dig($t['json'], 'data.attributes.symbol') : short_addr($mint);
                $img = $t['ok'] ? (string) dig($t['json'], 'data.attributes.image_url') : '';
                if ($img && strpos($img, 'https://') === 0 && strpos($img, 'missing') === false) {
                    $icon = $img;
                }
                $title = 'Check before you buy: ' . $sym;
                $last = Db::one("SELECT id, title, created_at FROM runs WHERE kind = 'guard' AND mint = ? ORDER BY created_at DESC LIMIT 1", [$mint]);
                if ($last) {
                    $desc .= ' Last checked ' . ago($last['created_at']) . ': ' . preg_replace(['/^(Swap guard|Check before you buy): /', '/^ALLOW buying /', '/^WARN buying /', '/^BLOCK buying /'], ['', 'looks OK to buy ', 'be careful buying ', 'do not buy '], $last['title']) . '.';
                }
                foreach (['0.1', '0.5', '1'] as $a) {
                    $actions[] = ['type' => 'transaction', 'label' => 'Buy with ' . $a . ' SOL', 'href' => $self . '?mint=' . $mint . '&amount=' . $a];
                }
                $actions[] = ['type' => 'transaction', 'label' => 'Check and buy', 'href' => $self . '?mint=' . $mint . '&amount={amount}', 'parameters' => [['name' => 'amount', 'label' => 'SOL to spend', 'type' => 'number', 'required' => true, 'min' => 0.01, 'max' => 100]]];
            } else {
                $actions[] = ['type' => 'transaction', 'label' => 'Check and buy', 'href' => $self . '?mint={mint}&amount={amount}', 'parameters' => [
                    ['name' => 'mint', 'label' => 'Token address (mint)', 'required' => true],
                    ['name' => 'amount', 'label' => 'SOL to spend', 'type' => 'number', 'required' => true, 'min' => 0.01, 'max' => 100],
                ]];
            }
            echo json_enc(['type' => 'action', 'icon' => $icon, 'title' => $title, 'description' => $desc, 'label' => 'Check and buy', 'links' => ['actions' => $actions]]);
            return;
        }
        if ($method !== 'POST') {
            http_response_code(405);
            echo json_enc(['message' => 'Use GET or POST.']);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $account = isset($in['account']) ? (string) $in['account'] : '';
        $amount = isset($_GET['amount']) ? (float) $_GET['amount'] : 0;
        if (!$mint || !is_sol_address($account) || $amount <= 0 || $amount > 100) {
            http_response_code(400);
            echo json_enc(['message' => 'Add a token address, your wallet and an amount between 0.01 and 100 SOL.']);
            return;
        }
        if (!Db::allow('blink', 20, 600)) {
            http_response_code(429);
            echo json_enc(['message' => 'Too many buy checks from your network. Wait a few minutes and try again.']);
            return;
        }
        @set_time_limit(60);
        $res = Agent::run('guard ' . $amount . ' SOL ' . $mint, null, ['kind' => 'guard', 'mint' => $mint, 'amount' => $amount, 'source' => 'blink', 'no_llm' => true]);
        if (!$res['ok']) {
            http_response_code(422);
            echo json_enc(['message' => 'Proofhound could not check this trade: ' . (isset($res['error']) ? $res['error'] : 'unknown error')]);
            return;
        }
        $rep = $res['report'];
        $url = $base . '/r/' . $rep['id'];
        $decision = $rep['data']['decision'];
        if ($decision === 'BLOCK') {
            $why = [];
            foreach ($rep['checks'] as $c) {
                if ($c['status'] === 'fail') {
                    $why[] = label_lc($c['label']);
                }
            }
            http_response_code(422);
            echo json_enc(['message' => 'Do not buy. Proofhound found a problem (' . implode(', ', $why) . '), so no transaction was built. Report: ' . $url]);
            return;
        }
        $tx = self::jupiterSwap($mint, $amount, $account);
        if (!$tx['ok']) {
            // A failed test run is about the wallet (its SOL, its balance), so it is the caller's to fix: 422.
            http_response_code(!empty($tx['preflight']) ? 422 : 502);
            echo json_enc(['message' => !empty($tx['preflight']) ? 'The buy passed the check. ' . $tx['error'] : 'The buy passed the check, but Jupiter could not build it: ' . $tx['error'] . '. Nothing was sent.']);
            return;
        }
        echo json_enc([
            'type' => 'transaction',
            'transaction' => $tx['tx'],
            'message' => 'Proofhound says: ' . ($decision === 'WARN' ? 'Be careful. Read the warnings in the report before you sign. ' : 'Looks OK to buy. ') . 'Report: ' . $url,
            'report_id' => $rep['id'],
            'decision' => $decision,
        ]);
    }

    // One-tap exit: sell 25, 50 or 100 percent of a token balance for SOL.
    public static function exitAction(string $method): void
    {
        self::actionHeaders();
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : null;
        $pct = isset($_GET['pct']) && in_array((int) $_GET['pct'], [25, 50, 100], true) ? (int) $_GET['pct'] : 100;
        $base = base_url();
        $self = $base . '/api/actions/exit';
        if (!$mint) {
            http_response_code(400);
            echo json_enc(['message' => 'Add ?mint= with the address of the token to sell.']);
            return;
        }
        if ($method === 'GET') {
            $cg = new CoinGecko(null);
            $t = $cg->get(CoinGecko::sToken($mint));
            $sym = $t['ok'] ? (string) dig($t['json'], 'data.attributes.symbol') : short_addr($mint);
            $img = $t['ok'] ? (string) dig($t['json'], 'data.attributes.image_url') : '';
            $v = Orders::verdict($mint);
            $desc = 'Sell your ' . $sym . ' for SOL on Jupiter with one signature. Proofhound prices the sale first and tells you what you will get.' . ($v ? ' Latest Proofhound report, ' . ago($v['created_at']) . ': ' . preg_replace('/ due diligence$/', ' token check', $v['title']) .($v['risk_level'] ? ' (' . $v['risk_level'] . ' risk)' : '') . '.' : '');
            $actions = [];
            foreach ([100, 50, 25] as $p) {
                $actions[] = ['type' => 'transaction', 'label' => 'Sell ' . $p . '%', 'href' => $self . '?mint=' . $mint . '&pct=' . $p];
            }
            echo json_enc(['type' => 'action', 'icon' => $img && strpos($img, 'https://') === 0 && strpos($img, 'missing') === false ? $img : $base . '/assets/img/blink-icon.png', 'title' => 'Sell ' . $sym, 'description' => $desc, 'label' => 'Sell', 'links' => ['actions' => $actions]]);
            return;
        }
        if ($method !== 'POST') {
            http_response_code(405);
            echo json_enc(['message' => 'Use GET or POST.']);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $account = isset($in['account']) ? (string) $in['account'] : '';
        if (!is_sol_address($account)) {
            http_response_code(400);
            echo json_enc(['message' => 'Add your wallet address.']);
            return;
        }
        if (!Db::allow('exit', 20, 600)) {
            http_response_code(429);
            echo json_enc(['message' => 'Too many requests from your network. Wait a few minutes and try again.']);
            return;
        }
        @set_time_limit(40);
        $r = Orders::exitTx($account, $mint, $pct);
        if (!$r['ok']) {
            http_response_code(422);
            echo json_enc(['message' => $r['error']]);
            return;
        }
        Db::activity('exit', 'Built a one-tap sale of ' . $pct . '% for ' . short_addr($account), null, ['mint' => $mint]);
        echo json_enc(['type' => 'transaction', 'transaction' => $r['tx'], 'message' => $r['message']]);
    }

    public static function jupiterSwap(string $mint, float $amountSol, string $account): array
    {
        $j = new Jupiter(null);
        $lamports = number_format(floor($amountSol * 1e9), 0, '.', '');
        $q = $j->quotes(['q' => ['in' => Solana::WSOL, 'out' => $mint, 'amount' => $lamports, 'slippage' => 100]]);
        if (!$q['q']['ok']) {
            return ['ok' => false, 'error' => $q['q']['error']];
        }
        $js = Jupiter::swapFor($q['q']['json'], $account);
        if (!$js['ok']) {
            return ['ok' => false, 'error' => $js['error'], 'preflight' => !empty($js['preflight'])];
        }
        return ['ok' => true, 'tx' => $js['tx'], 'quote' => $q['q']['json']];
    }

    // ---------- Ask this report: answers only from a saved report's ledger ----------

    public static function askReport(string $id): void
    {
        $rep = Store::report($id);
        if (!$rep) {
            Web::json(['ok' => false, 'error' => 'No such report.'], 404);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $q = trim(mb_substr((string) (isset($in['question']) ? $in['question'] : ''), 0, 300));
        if (mb_strlen($q) < 3) {
            Web::json(['ok' => false, 'error' => 'Type a question about this report.'], 422);
            return;
        }
        if (!Db::allow('ask', 30, 600)) {
            Web::json(['ok' => false, 'error' => 'Too many questions from your network. Wait a few minutes.'], 429);
            return;
        }
        @set_time_limit(60);
        $res = self::answerQuestion($rep, $q);
        Web::json(['ok' => true, 'question' => $q, 'mode' => $res['mode'], 'model' => $res['model'], 'html' => Markdown::render($res['answer']), 'grounding' => $res['grounding']]);
    }

    public static function answerQuestion(array $rep, string $q): array
    {
        $L = Ledger::restore($rep['evidence'], $rep['calls']);
        $answer = null;
        $mode = 'ledger';
        $model = null;
        if (Llm::available()) {
            $facts = [];
            foreach ($rep['evidence'] as $e) {
                if ($e['unit'] !== 'text' || mb_strlen($e['display']) <= 120) {
                    $facts[] = $e['id'] . ' | ' . $e['label'] . ' | ' . $e['display'];
                }
            }
            $checks = [];
            foreach ($rep['checks'] as $c) {
                $checks[] = $c['label'] . ': ' . strtoupper($c['status']) . '. ' . Markdown::plain($c['detail']);
            }
            $sys = "You answer questions about one Proofhound report using only its facts. Every number must be copied exactly as shown and followed by its tag, like \$1.26M [E4]. If the facts do not answer the question, say what the report does not cover. Give readings, not signals: never call the token or its chart bullish or bearish, or a buy or sell signal. 30 to 110 words, plain English, no em dashes, no advice.";
            $user = 'Report: ' . $rep['title'] . "\nSummary: " . Markdown::plain($rep['summary'])
                . "\nFacts (TAG | label | value):\n" . implode("\n", array_slice($facts, 0, 160))
                . "\nChecks:\n" . implode("\n", $checks) . "\n\nQuestion: " . $q;
            $msgs = [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $user]];
            for ($i = 0; $i < 2 && $answer === null; $i++) {
                $r = Llm::chat($msgs, ['max_tokens' => 400, 'temperature' => 0.1]);
                if (!$r['ok']) {
                    break;
                }
                $txt = Llm::tidy($r['text']);
                $v = Verifier::check($txt, $L);
                $dir = Verifier::directional($txt);
                if ($v['ok'] && !$dir) {
                    $answer = $txt;
                    $mode = 'llm';
                    $model = $r['model'];
                } else {
                    $msgs[] = ['role' => 'assistant', 'content' => $txt];
                    $msgs[] = ['role' => 'user', 'content' => ($v['ok'] ? '' : 'These figures are not in the facts: ' . implode(', ', array_slice(array_column($v['flagged'], 'figure'), 0, 5)) . '. ') . ($dir ? 'Do not call it ' . implode(', ', $dir) . ': give readings, not signals. ' : '') . 'Rewrite using only tagged facts.'];
                }
            }
        }
        if ($answer === null) {
            $answer = self::ledgerAnswer($q, $rep);
        }
        $v = Verifier::check($answer, $L);
        return ['answer' => $answer, 'mode' => $mode, 'model' => $model, 'grounding' => ['total' => $v['total'], 'grounded' => $v['grounded']]];
    }

    // Without a model: find the evidence and checks whose labels best match the question.
    public static function ledgerAnswer(string $q, array $rep): string
    {
        $syn = [
            'liquid' => ['liquidity', 'pool', 'depth'], 'holder' => ['holder', 'top 10', 'wallet', 'concentration', 'deployer'],
            'mint' => ['mint authority', 'freeze authority', 'program', 'extension'], 'freeze' => ['freeze authority'],
            'rug' => ['mint authority', 'freeze authority', 'liquidity', 'honeypot', 'sell'], 'safe' => ['risk score', 'checks'],
            'risk' => ['risk score', 'failed checks', 'caution'], 'price' => ['price', 'change'], 'volume' => ['volume', 'turnover', 'trades'],
            'sell' => ['sold', 'sell', 'round-trip', 'honeypot'], 'buy' => ['buy', 'quote', 'impact', 'fill'], 'bot' => ['wallets', 'volume share', 'trades'],
            'wash' => ['volume share', 'wallets'], 'copy' => ['other solana tokens', 'ticker'], 'fake' => ['other solana tokens', 'ticker'],
            'whale' => ['largest', 'top 10', 'holder'], 'dev' => ['developer', 'deployer'], 'trust' => ['trust score'], 'market cap' => ['market cap', 'fully diluted'],
        ];
        $ql = strtolower($q);
        $terms = preg_split('/[^a-z0-9]+/', $ql, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($syn as $k => $extra) {
            if (strpos($ql, $k) !== false) {
                $terms = array_merge($terms, $extra);
            }
        }
        $stop = ['the', 'a', 'is', 'it', 'of', 'what', 'how', 'does', 'do', 'this', 'that', 'token', 'and', 'or', 'are', 'to', 'in', 'for', 'there', 'any', 'can', 'i'];
        $terms = array_values(array_diff(array_unique($terms), $stop));
        $scored = [];
        foreach ($rep['evidence'] as $e) {
            $label = strtolower($e['label']);
            $score = 0;
            foreach ($terms as $t) {
                if (strlen($t) >= 3 && strpos($label, $t) !== false) {
                    $score += strlen($t);
                }
            }
            if ($score > 0 && !preg_match('/^previous:/i', $e['label'])) {
                $scored[] = [$score, $e];
            }
        }
        usort($scored, function ($a, $b) {
            return $b[0] <=> $a[0];
        });
        $lines = [];
        foreach (array_slice($scored, 0, 5) as $x) {
            $lines[] = '- ' . $x[1]['label'] . ': ' . $x[1]['display'] . ' [' . $x[1]['id'] . ']';
        }
        foreach ($rep['checks'] as $c) {
            $hit = false;
            foreach ($terms as $t) {
                if (strlen($t) >= 4 && strpos(strtolower($c['label'] . ' ' . $c['detail']), $t) !== false) {
                    $hit = true;
                }
            }
            if ($hit && count($lines) < 8) {
                $lines[] = '- **' . $c['label'] . '** (' . $c['status'] . '): ' . $c['detail'];
            }
        }
        if (!$lines) {
            return 'This report does not cover that question. The list of sources below shows everything it does cover.';
        }
        return "From this report's sources:\n\n" . implode("\n", $lines);
    }

    // ---------- Plain JSON guard for bots ----------

    public static function guardJson(): void
    {
        header('Access-Control-Allow-Origin: *');
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : null;
        $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
        $amount = isset($_GET['amount']) ? (float) $_GET['amount'] : 1;
        if (!$mint && $q === '') {
            Web::json(['ok' => false, 'error' => 'Pass mint=<address> or q=<ticker>, and amount=<SOL>.'], 422);
            return;
        }
        if (!Db::allow('api', 30, 600)) {
            Web::json(['ok' => false, 'error' => 'Rate limit reached. Wait a few minutes.'], 429);
            return;
        }
        @set_time_limit(60);
        $opt = ['kind' => 'guard', 'amount' => $amount, 'source' => 'api', 'no_llm' => true];
        if ($mint) {
            $opt['mint'] = $mint;
        }
        $res = Agent::run('guard ' . $amount . ' SOL ' . ($mint ?: $q), null, $opt);
        if (!$res['ok']) {
            Web::json(['ok' => false, 'error' => isset($res['error']) ? $res['error'] : 'More than one token matches; pass the token address (mint).', 'options' => isset($res['choose']) ? $res['choose']['options'] : null], 422);
            return;
        }
        $rep = $res['report'];
        Web::json([
            'ok' => true,
            'decision' => $rep['data']['decision'],
            'token' => ['mint' => $rep['subject']['mint'], 'symbol' => $rep['subject']['symbol']],
            'amount_sol' => $rep['data']['amount_sol'],
            'checks' => array_map(function ($c) {
                return ['check' => $c['label'], 'status' => $c['status'], 'detail' => Markdown::plain($c['detail'])];
            }, $rep['checks']),
            'grounding' => ['figures' => $rep['grounding']['total'], 'traced' => $rep['grounding']['grounded']],
            'report' => base_url() . '/r/' . $rep['id'],
            'blink' => 'https://dial.to/?action=solana-action:' . rawurlencode(base_url() . '/api/actions/guarded-swap?mint=' . $rep['subject']['mint']),
        ]);
    }

    // ---------- MCP server (streamable HTTP, stateless, JSON responses) ----------

    public static function tools(): array
    {
        $str = function ($d) {
            return ['type' => 'string', 'description' => $d];
        };
        $num = function ($d) {
            return ['type' => 'number', 'description' => $d];
        };
        $tools = [
            ['name' => 'investigate_token', 'title' => 'Token check: is this token safe?', 'description' => 'A full safety check of one Solana token: price and trading from CoinGecko, the money in its trading pools (liquidity), who holds it, whether its creator can still print new tokens or freeze yours (read on Solana), a honeypot test, a real Jupiter buy and sale back, copycat tickers, real or fake trading and, for young tokens, the first buyers at launch. Returns a risk level (Low, Moderate, High or Critical, with a score from 0 to 100 where higher is riskier), every check, and a summary where each number carries an evidence tag.', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Ticker, name, mint address, pool address or DEX link')], 'required' => ['query']]],
            ['name' => 'explain_move', 'title' => 'Why it moved', 'description' => 'Explains why a Solana token\'s price went up or down lately, from hourly prices, real trades, new trading pools, SOL, its sector, trending lists and CoinGecko news (Insights), with the likely causes ranked.', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Ticker, name or mint address')], 'required' => ['query']]],
            ['name' => 'compare_tokens', 'title' => 'Compare tokens', 'description' => 'Two or three Solana tokens side by side on ten measures, such as risk score, the money in their trading pools, trading, big holders and the cost of buying and selling, with the safer or stronger value marked for each measure.', 'inputSchema' => ['type' => 'object', 'properties' => ['tokens' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2, 'maxItems' => 3, 'description' => 'Tickers or mint addresses']], 'required' => ['tokens']]],
            ['name' => 'guard_swap', 'title' => 'Check before you buy', 'description' => 'Checks a buy of a Solana token with SOL before it is made. Quotes the exact trade on Jupiter, compares what you would get with the CoinGecko price, reads the token on Solana for traps and tests that you could sell it back. Returns ALLOW (looks OK to buy), WARN (be careful) or BLOCK (do not buy), with the reasons. Call this before any swap an agent makes.', 'inputSchema' => ['type' => 'object', 'properties' => ['token' => $str('Ticker or mint address of the token to buy'), 'amount_sol' => $num('SOL to spend, default 1')], 'required' => ['token']]],
            ['name' => 'xray_wallet', 'title' => 'Wallet scan', 'description' => 'Scans a Solana wallet against simple rules: what it holds, the share in stablecoins, too much in one token, positions too big to sell against the money in their trading pools, risky tokens, profit and loss, and a suggested rebalance priced on Jupiter.', 'inputSchema' => ['type' => 'object', 'properties' => ['address' => $str('Solana wallet address'), 'stable_min' => $num('Stablecoin floor in percent, default 20'), 'single_max' => $num('Single-token cap in percent, default 40'), 'exit_max' => $num('Largest position as percent of its DEX liquidity, default 2')], 'required' => ['address']]],
            ['name' => 'solana_market_brief', 'title' => 'Today\'s summary of the Solana market', 'description' => 'A summary of the Solana market right now: SOL, the biggest movers among large Solana coins, sector moves, trending pools checked on Solana, and Solana news from CoinGecko Insights.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'scout_new_pools', 'title' => 'New tokens, checked', 'description' => 'Checks the tokens in the newest Solana trading pools, found with the CoinGecko megafilter, and keeps or drops each one with its reasons and their sources.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'ask_proofhound', 'title' => 'Ask a question', 'description' => 'Ask anything about Solana tokens or wallets in plain English. Proofhound picks which of its tools to use and answers from evidence where every number has a source. Without an AI model set up on the server, it runs the agent that matches the question.', 'inputSchema' => ['type' => 'object', 'properties' => ['question' => $str('The question, in plain English')], 'required' => ['question']]],
            ['name' => 'read_attestation', 'title' => 'Verdict saved on Solana', 'description' => 'Reads the latest Proofhound verdict for a Solana token straight from the blockchain, where it is saved with the Solana Attestation Service: risk level, score, figures traced, report ID and hash.', 'inputSchema' => ['type' => 'object', 'properties' => ['mint' => $str('Token mint address')], 'required' => ['mint']]],
            ['name' => 'backtest_token', 'title' => 'Test the robot\'s rules', 'description' => 'Replays the rule robot\'s price rules on a Solana token\'s last 1,000 hourly prices from CoinGecko, with the cost of buying and selling right away measured on Jupiter. Returns the trades, the return after costs, the result of simply holding, and the worst fall along the way (drawdown).', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Ticker or mint address')], 'required' => ['query']]],
            ['name' => 'post_mortem', 'title' => 'Why it crashed', 'description' => 'What happened to a Solana token that collapsed: a timeline from hourly prices, the money in its trading pools and its price against Proofhound\'s earlier report, and the biggest sellers.', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Ticker or mint address')], 'required' => ['query']]],
            ['name' => 'narrative_radar', 'title' => 'Hot themes', 'description' => 'Which themes are getting popular on Solana, by the change in trading over 24 hours, plus wider CoinGecko sector moves and the leading Solana tokens of the hottest themes, with whether their creators can still print or freeze tokens, read on Solana.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'peg_check', 'title' => 'Stablecoin check', 'description' => 'Are stablecoins and liquid staking tokens still worth what they should be? USDC, USDT, PYUSD, USDS and four liquid staking tokens priced three ways (CoinGecko, Pyth read on Solana, a real Jupiter sale) against one dollar, or against the stake pool rate read on Solana.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'trader_status', 'title' => 'Rule robot and AI robot', 'description' => 'One of Proofhound\'s two practice robots. "rules" is the rule robot, which follows fixed buy and sell rules. "ai" is the AI robot: a language model reads CoinGecko through tools and suggests trades with its reasons (a thesis), checked number by number, and every buy must still pass the buy rules. Returns the mode, the book\'s value (equity), open positions with the buy price and the current price (and the thesis for the AI robot), closed trades, the rules, the AI robot\'s latest market view, and a link to every decision report.', 'inputSchema' => ['type' => 'object', 'properties' => ['book' => ['type' => 'string', 'enum' => ['rules', 'ai'], 'description' => 'Which book, rules (default) or ai']]]],
            ['name' => 'market_news', 'title' => 'News that moves prices', 'description' => 'The latest CoinGecko news matched to the coins that are trending or moving most, with how far each coin moved since its headline. Pass a Solana wallet to match the news to the tokens in that wallet instead.', 'inputSchema' => ['type' => 'object', 'properties' => ['wallet' => ['type' => 'string', 'description' => 'Optional Solana wallet address']]]],
            ['name' => 'smart_money', 'title' => 'Smart money', 'description' => 'Smart money: Solana wallets with a good record, which Proofhound follows after checking their past profit and loss with CoinGecko, and the new positions they opened lately.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'verify_receipt', 'title' => 'Check a receipt', 'description' => 'Was a report changed? Checks a Proofhound report against its receipt on Solana: the SHA-256 fingerprint the agent wrote there.', 'inputSchema' => ['type' => 'object', 'properties' => ['signature' => $str('Solana transaction signature')], 'required' => ['signature']]],
            ['name' => 'signed_price', 'title' => 'Signed price', 'description' => 'A CoinGecko price in US dollars signed by the Proofhound agent key (ed25519), with the endpoint and the time it was read, valid for five minutes. Comes with the exact signed message and a ready instruction for Solana\'s Ed25519 signature program, so another agent or a Solana program can check it. Pass a Solana token address as mint, or a CoinGecko coin ID or ticker as coin.', 'inputSchema' => ['type' => 'object', 'properties' => ['mint' => $str('Solana token address'), 'coin' => $str('CoinGecko coin ID or ticker, for example solana')], 'required' => []]],
        ];
        // Every registry skill is an MCP tool too, described by its own meta.
        foreach (Skills\Registry::all() as $m) {
            if (empty($m['hidden'])) {
                $tools[] = ['name' => $m['mcp'], 'title' => $m['label'], 'description' => $m['blurb'] . ' Answers with a report where every number comes with its source.', 'inputSchema' => Skills\Registry::schema($m)];
            }
        }
        return $tools;
    }

    public static function mcp(string $method): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS, DELETE');
        header('Access-Control-Allow-Headers: Content-Type, Accept, Mcp-Session-Id, Mcp-Protocol-Version, Authorization');
        header('Access-Control-Expose-Headers: Mcp-Session-Id');
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        if ($method !== 'POST') {
            Web::json(['jsonrpc' => '2.0', 'error' => ['code' => -32000, 'message' => 'This MCP server is stateless: send JSON-RPC 2.0 requests with POST.']], 405);
            return;
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($body)) {
            Web::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
            return;
        }
        $batch = isset($body[0]);
        // A batch is capped, so one request cannot carry thousands of calls.
        if ($batch && count($body) > 20) {
            Web::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'At most 20 messages per batch.']], 400);
            return;
        }
        $out = [];
        foreach ($batch ? $body : [$body] as $req) {
            $r = self::rpc($req);
            if ($r !== null) {
                $out[] = $r;
            }
        }
        if (!$out) {
            http_response_code(202);
            return;
        }
        Web::json($batch ? $out : $out[0]);
    }

    private static function rpc($req)
    {
        if (!is_array($req) || !isset($req['method'])) {
            return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']];
        }
        $id = array_key_exists('id', $req) ? $req['id'] : null;
        $params = isset($req['params']) && is_array($req['params']) ? $req['params'] : [];
        if ($id === null && strpos($req['method'], 'notifications/') === 0) {
            return null;
        }
        $ok = function ($result) use ($id) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        };
        switch ($req['method']) {
            case 'initialize':
                return $ok([
                    'protocolVersion' => isset($params['protocolVersion']) ? $params['protocolVersion'] : '2025-06-18',
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'proofhound', 'title' => 'Proofhound', 'version' => PH_VERSION],
                    'instructions' => 'Proofhound checks Solana tokens and wallets with live CoinGecko and Solana data, in plain words. Every number it returns carries an evidence tag such as [E4]; the Evidence list maps each tag to its endpoint and JSON path. Call guard_swap (Check before you buy) before buying any token.',
                ]);
            case 'ping':
                return $ok(new \stdClass());
            case 'tools/list':
                return $ok(['tools' => self::tools()]);
            case 'tools/call':
                return $ok(self::callTool(isset($params['name']) ? (string) $params['name'] : '', isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : []));
            default:
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: ' . $req['method']]];
        }
    }

    private static function toolError(string $msg): array
    {
        return ['content' => [['type' => 'text', 'text' => $msg]], 'isError' => true];
    }

    public static function callTool(string $name, array $a): array
    {
        if (!Db::allow('mcp', (int) env('RATE_MCP_PER_10MIN', 30), 600)) {
            return self::toolError('Rate limit reached for this network. Wait a few minutes.');
        }
        @set_time_limit(120);
        $base = ['source' => 'mcp', 'no_llm' => true];
        switch ($name) {
            case 'investigate_token':
                $res = Agent::run((string) (isset($a['query']) ? $a['query'] : ''), null, $base + ['kind' => 'token']);
                break;
            case 'explain_move':
                $res = Agent::run('why did ' . (isset($a['query']) ? $a['query'] : '') . ' move', null, $base + ['kind' => 'move']);
                break;
            case 'compare_tokens':
                $tokens = isset($a['tokens']) && is_array($a['tokens']) ? array_slice(array_map('strval', $a['tokens']), 0, 3) : [];
                $res = Agent::run(implode(' vs ', $tokens), null, $base + ['kind' => 'compare', 'mints' => $tokens]);
                break;
            case 'guard_swap':
                $tok = (string) (isset($a['token']) ? $a['token'] : '');
                $opt = $base + ['kind' => 'guard', 'amount' => isset($a['amount_sol']) ? (float) $a['amount_sol'] : 1.0];
                if (is_sol_address($tok)) {
                    $opt['mint'] = $tok;
                }
                $res = Agent::run('guard ' . $tok, null, $opt);
                break;
            case 'xray_wallet':
                $addr = (string) (isset($a['address']) ? $a['address'] : '');
                if (!is_sol_address($addr)) {
                    return self::toolError('address must be a Solana address.');
                }
                $res = Agent::run('wallet ' . $addr, null, $base + ['kind' => 'wallet', 'address' => $addr, 'policy' => $a]);
                break;
            case 'ask_proofhound':
                $res = Agent::run((string) (isset($a['question']) ? $a['question'] : ''), null, ['source' => 'mcp']);
                break;
            case 'solana_market_brief':
                $res = Agent::run('solana market brief', null, $base + ['kind' => 'brief']);
                break;
            case 'scout_new_pools':
                $res = Agent::run('scout new Solana pools', null, $base + ['kind' => 'scout', 'only_new' => false]);
                break;
            case 'backtest_token':
                $res = Agent::run('backtest ' . (isset($a['query']) ? $a['query'] : ''), null, $base + ['kind' => 'backtest']);
                break;
            case 'post_mortem':
                $res = Agent::run('post-mortem ' . (isset($a['query']) ? $a['query'] : ''), null, $base + ['kind' => 'postmortem']);
                break;
            case 'narrative_radar':
                $res = Agent::run('solana narrative radar', null, $base + ['kind' => 'narrative']);
                break;
            case 'peg_check':
                $res = Agent::run('stablecoin and LST peg check', null, $base + ['kind' => 'depeg']);
                break;
            case 'market_news':
                $w = isset($a['wallet']) ? trim((string) $a['wallet']) : '';
                if ($w !== '' && !is_sol_address($w)) {
                    return self::toolError('wallet must be a Solana address.');
                }
                $res = Agent::run($w !== '' ? 'news for wallet ' . $w : 'crypto news brief', null, $base + ['kind' => 'news'] + ($w !== '' ? ['address' => $w] : []));
                break;
            case 'trader_status':
                $book = isset($a['book']) && $a['book'] === 'ai' ? 'ai' : 'rules';
                $st = Trader::stats($book);
                $other = Trader::stats($book === 'ai' ? 'rules' : 'ai');
                $view = $book === 'ai' ? json_decode((string) Db::kvGet('ai_trader_view', ''), true) : null;
                $v = ['book' => $book, 'mode' => $st['mode'], 'equity_sol' => $st['equity'], 'equity_usd' => $st['equity_usd'], 'cash_sol' => $st['cash'], 'realized_sol' => round($st['realized'], 6), 'wins' => $st['wins'], 'closed' => count($st['closed']), 'rules' => $st['rules'],
                    'page' => base_url() . ($book === 'ai' ? '/trader?book=ai' : '/trader'),
                    'other_book' => ['book' => $book === 'ai' ? 'rules' : 'ai', 'equity_sol' => $other['equity'], 'open' => count($other['open']), 'closed' => count($other['closed'])],
                    'ai_view' => $view ? ['text' => $view['view'], 'at' => iso_time($view['at']), 'report' => base_url() . '/r/' . $view['run']] : null,
                    'open' => array_map(function ($p) {
                        return ['symbol' => $p['symbol'], 'mint' => $p['mint'], 'entry_price' => (float) $p['entry_price'], 'last_price' => (float) $p['last_price'], 'sol_in' => (float) $p['sol_in'], 'since' => iso_time($p['entry_at']), 'decision' => base_url() . '/r/' . $p['entry_run'], 'thesis' => isset($p['thesis']) ? $p['thesis'] : null, 'ai_decision' => !empty($p['ai_run']) ? base_url() . '/r/' . $p['ai_run'] : null];
                    }, $st['open']),
                    'recent_closed' => array_map(function ($p) {
                        return ['symbol' => $p['symbol'], 'result_sol' => round($p['exit_sol'] - $p['sol_in'], 6), 'exit_reason' => $p['exit_reason'], 'buy' => base_url() . '/r/' . $p['entry_run'], 'sell' => base_url() . '/r/' . $p['exit_run']];
                    }, array_slice($st['closed'], 0, 10))];
                return ['content' => [['type' => 'text', 'text' => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $v, 'isError' => false];
            case 'smart_money':
                $v = ['wallets' => Db::all('SELECT address, realized, win_rate, tokens, found_via FROM smart_wallets WHERE active = 1 ORDER BY realized DESC LIMIT 20'), 'signals' => Db::all('SELECT at, wallet, mint, symbol, value_usd FROM smart_signals ORDER BY at DESC LIMIT 20'), 'page' => base_url() . '/smart'];
                return ['content' => [['type' => 'text', 'text' => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $v, 'isError' => false];
            case 'read_attestation':
                $v = Attest::read((string) (isset($a['mint']) ? $a['mint'] : ''));
                return ['content' => [['type' => 'text', 'text' => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $v, 'isError' => !$v['ok']];
            case 'verify_receipt':
                $v = Anchor::verify((string) (isset($a['signature']) ? $a['signature'] : ''));
                return ['content' => [['type' => 'text', 'text' => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $v, 'isError' => !$v['ok']];
            case 'signed_price':
                // Fresh price reads share the lookup budget with the website's /api/oracle.
                if (!Db::allow('lookup', (int) env('RATE_LOOKUP_PER_10MIN', 60), 600)) {
                    return self::toolError('Too many lookups in ten minutes. Wait a few minutes.');
                }
                $v = Oracle::quote((string) (isset($a['mint']) ? $a['mint'] : ''), (string) (isset($a['coin']) ? $a['coin'] : ''));
                return ['content' => [['type' => 'text', 'text' => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $v, 'isError' => !$v['ok']];
            default:
                $rg = Skills\Registry::byField('mcp', $name);
                if (!$rg || !empty($rg['hidden'])) {
                    return self::toolError('Unknown tool: ' . $name);
                }
                $an = Skills\Registry::argName($rg);
                $arg = $an && isset($a[$an]) ? trim((string) $a[$an]) : '';
                $res = Agent::run(trim(strtolower($rg['label']) . ' ' . $arg), null, $base + ['kind' => $rg['kind'], 'arg' => $arg]);
        }
        if (!$res['ok']) {
            if (isset($res['choose'])) {
                $lines = [];
                foreach ($res['choose']['options'] as $o) {
                    $lines[] = '- ' . $o['symbol'] . ' (' . $o['name'] . '): ' . $o['mint'] . ', liquidity ' . Format::usd($o['liq'], true) . ($o['listed'] ? ', CoinGecko-listed' : '');
                }
                return self::toolError($res['choose']['note'] . " Call again with one of these mint addresses:\n" . implode("\n", $lines));
            }
            return self::toolError(isset($res['error']) ? $res['error'] : 'The agent could not complete this request.');
        }
        return self::toolResult($res['report']);
    }

    public static function toolResult(array $rep): array
    {
        $url = base_url() . '/r/' . $rep['id'];
        $parts = ['# ' . $rep['title'], '', $rep['summary']];
        foreach ($rep['sections'] as $s) {
            $parts[] = '';
            $parts[] = '## ' . $s['title'];
            $parts[] = $s['md'];
        }
        if ($rep['checks']) {
            $parts[] = '';
            $parts[] = '## Checks';
            foreach ($rep['checks'] as $c) {
                $parts[] = '- ' . $c['label'] . ': ' . strtoupper($c['status']) . '. ' . $c['detail'];
            }
        }
        $text = implode("\n", $parts);
        $text = str_replace(['⟦', '⟧', '⟪', '⟫'], ['', ' (rule)', '', ''], $text);
        preg_match_all('/\[(E\d+)\]/', $text, $m);
        $cited = array_unique($m[1]);
        $ev = [];
        $calls = [];
        foreach ($rep['calls'] as $c) {
            $calls[$c['id']] = $c;
        }
        foreach ($rep['evidence'] as $e) {
            if (in_array($e['id'], $cited, true)) {
                $c = $e['call'] && isset($calls[$e['call']]) ? $calls[$e['call']] : null;
                $ev[] = $e['id'] . ' ' . $e['label'] . ' = ' . $e['display'] . ' <- ' . ($c ? $c['source'] . ' ' . $c['endpoint'] . ($e['path'] ? ' ' . $e['path'] : '') : 'derived: ' . $e['formula']);
            }
        }
        $text .= "\n\n## Evidence\n" . implode("\n", $ev);
        $text .= "\n\nGrounding: " . $rep['grounding']['grounded'] . ' of ' . $rep['grounding']['total'] . " figures traced to evidence.\nFull report with raw API responses: " . $url . "\nData by CoinGecko API.";
        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'structuredContent' => [
                'report_id' => $rep['id'],
                'url' => $url,
                'kind' => $rep['kind'],
                'risk_level' => isset($rep['risk']['level']) ? $rep['risk']['level'] : null,
                'risk_score' => isset($rep['risk']['score']) ? $rep['risk']['score'] : null,
                'decision' => isset($rep['data']['decision']) ? $rep['data']['decision'] : null,
                'figures' => $rep['grounding']['total'],
                'traced' => $rep['grounding']['grounded'],
            ],
            'isError' => false,
        ];
    }
}
