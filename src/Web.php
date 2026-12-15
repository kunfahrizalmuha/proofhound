<?php
namespace Proofhound;

// Front controller: pages, JSON API and the streaming agent endpoint.
class Web
{
    public static function handle(): void
    {
        $path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH) ?: '/';
        $path = '/' . trim(rawurldecode($path), '/');
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        self::headers();
        self::onFatal($path);
        self::rememberPublicUrl();

        // Pages that make a fresh CoinGecko or Solana call for any address someone types share one budget per visitor.
        $lookup = (bool) preg_match('#^/(?:receipt/|api/verify/|api/attestation/|api/oracle(?:/verify)?$|api/actions/(?:guarded-swap|exit)$)#', $path)
            || ($path === '/exit' && !empty($_GET['mint']));
        if ($lookup && $method !== 'OPTIONS' && !Db::allow('lookup', (int) env('RATE_LOOKUP_PER_10MIN', 60), 600)) {
            self::json(['ok' => false, 'error' => 'Too many lookups in ten minutes. Wait a few minutes.', 'message' => 'Too many lookups in ten minutes. Wait a few minutes.'], 429);
            return;
        }

        try {
            if ($path === '/') {
                self::home();
            } elseif (preg_match('#^/r/([a-z0-9]{6,16})$#', $path, $m)) {
                self::report($m[1]);
            } elseif (preg_match('#^/r/([a-z0-9]{6,16})/canonical$#', $path, $m)) {
                self::canonical($m[1]);
            } elseif (preg_match('#^/r/([a-z0-9]{6,16})/raw/(C\d{1,4})$#', $path, $m)) {
                self::raw($m[1], $m[2]);
            } elseif (preg_match('#^/t/([A-Za-z0-9$._-]{1,64})$#', $path, $m)) {
                self::dossier($m[1]);
            } elseif ($path === '/market') {
                View::page('market', [], ['title' => 'Market now: Solana prices, trending pools and insights | Proofhound', 'description' => 'Live Solana prices, the trending pools on Solana DEXes and the latest CoinGecko insights. Tap any token to check it.', 'path' => '/market']);
            } elseif ($path === '/auto') {
                View::page('auto', ['auto' => self::autoData(), 'stats' => Store::stats()], ['title' => 'Running on its own: what the Proofhound agent does on a schedule | Proofhound', 'description' => 'The robots, the scans, the alerts and the checks Proofhound runs with nobody watching, and what each one last did.', 'path' => '/auto']);
            } elseif ($path === '/reports') {
                $rk = isset($_GET['kind']) && in_array($_GET['kind'], ['token', 'move', 'scout', 'trade', 'brief'], true) ? (string) $_GET['kind'] : '';
                View::page('reports', ['rows' => Store::recent(60, $rk !== '' ? $rk : null), 'filter' => $rk], ['title' => 'Reports: every report the agent wrote | Proofhound', 'description' => 'Every Proofhound report, newest first: token checks, price moves, new tokens, robot decisions and market summaries, each with its figures traced.', 'path' => '/reports', 'noindex' => $rk !== '']);
            } elseif ($path === '/words') {
                View::page('words', [], ['title' => 'Words explained: crypto terms in plain English | Proofhound', 'description' => 'Liquidity, honeypot, mint authority, rug pull, whale, market cap and the other words Proofhound uses, each explained in one plain sentence.', 'path' => '/words']);
            } elseif ($path === '/menu') {
                View::page('menu', [], ['title' => 'Every feature of Proofhound, in plain words | Proofhound', 'description' => 'Everything Proofhound can do, grouped by what you want to do: check a token, buy and sell with a check first, wallets, the market, alerts, robots and more.', 'path' => '/menu']);
            } elseif ($path === '/scout') {
                self::scout();
            } elseif ($path === '/watch') {
                View::page('watch', [], ['title' => 'Alerts: Solana tokens checked for you on a schedule | Proofhound', 'description' => 'Get an alert when a Solana token moves, its trading pools lose money, or its creator can print more tokens. Proofhound checks on a schedule and investigates by itself when a rule trips.', 'path' => '/watch']);
            } elseif ($path === '/wallet') {
                View::page('wallet', [], ['title' => 'Wallet scan: what any Solana wallet holds and what looks risky | Proofhound', 'description' => 'Scan a Solana wallet: what it holds and what it is worth, simple safety rules (a cash buffer, not too much in one token, easy to sell), every token checked for traps, and a rebalance priced on Jupiter.', 'path' => '/wallet']);
            } elseif ($path === '/receipts') {
                self::receipts();
            } elseif (preg_match('#^/receipt/([1-9A-HJ-NP-Za-km-z]{64,90})$#', $path, $m)) {
                self::receipt($m[1]);
            } elseif ($path === '/method') {
                View::page('method', [], ['title' => 'Method: data sources, rules and verification | Proofhound', 'description' => 'How Proofhound gathers CoinGecko and Solana data, scores tokens, verifies every figure against an evidence ledger and anchors reports on Solana.', 'path' => '/method']);
            } elseif ($path === '/robots.txt') {
                header('Content-Type: text/plain; charset=utf-8');
                echo "User-agent: *\nAllow: /\nDisallow: /api/\nSitemap: " . base_url() . "/sitemap.xml\n";
            } elseif ($path === '/sitemap.xml') {
                self::sitemap();
            } elseif ($path === '/api/agent') {
                self::agentStream();
            } elseif ($path === '/actions.json' || $path === '/.well-known/actions.json') {
                Api::actionsJson();
            } elseif ($path === '/api/actions/guarded-swap') {
                Api::guardedSwap($method);
            } elseif ($path === '/eval') {
                View::page('eval', ['verifier' => (array) json_decode((string) Db::kvGet('eval_verifier', '{}'), true), 'llm' => (array) json_decode((string) Db::kvGet('eval_llm', '{}'), true)], [
                    'title' => 'Honesty test: can Proofhound be made to invent a number? | Proofhound',
                    'description' => 'The verifier attacked with altered, miscited, untagged and invented figures built from a real report, and the language model asked trap questions. Results, including failures.',
                    'path' => '/eval',
                ]);
            } elseif ($path === '/api/paid/report') {
                Paywall::handle($method);
            } elseif ($path === '/pay') {
                View::page('pay', ['price' => Paywall::price(), 'payTo' => Paywall::payTo(), 'network' => Paywall::network(), 'rows' => Db::all("SELECT reference, q, lamports, signature, payer, run_id, paid_at FROM payments WHERE status = 'spent' ORDER BY paid_at DESC LIMIT 20")], [
                    'title' => 'Pay per report: Proofhound for other agents (x402) | Proofhound',
                    'description' => 'Other AI agents can buy a Proofhound report per request: HTTP 402 with x402-style requirements, a Solana Pay reference, payment checked on Solana, report delivered with its evidence ledger.',
                    'path' => '/pay',
                ]);
            } elseif ($path === '/api/actions/exit') {
                Api::exitAction($method);
            } elseif (preg_match('#^/api/orders/(limit|dca|cancel)$#', $path, $m) && $method === 'POST') {
                self::orderApi($m[1]);
            } elseif ($path === '/exit') {
                $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : '';
                $tok = null;
                if ($mint) {
                    $cg = new CoinGecko(null);
                    $t = $cg->get(CoinGecko::sToken($mint));
                    $tok = $t['ok'] ? dig($t['json'], 'data.attributes', []) : null;
                }
                View::page('exit', ['mint' => $mint, 'tok' => $tok, 'verdict' => $mint ? Orders::verdict($mint) : null], [
                    'title' => 'Sell a token: one signature, with the quote shown first | Proofhound',
                    'description' => 'Sell all or part of a Solana token for SOL through Jupiter in one signature, with the quote shown first. Also a Blink for alerts on X and Telegram.',
                    'path' => '/exit',
                ]);
            } elseif ($path === '/orders') {
                $acct = isset($_GET['account']) && is_sol_address($_GET['account']) ? $_GET['account'] : '';
                View::page('orders', ['account' => $acct, 'list' => $acct ? Orders::list($acct) : null, 'mine' => $acct ? Db::all('SELECT * FROM orders WHERE account = ? ORDER BY created_at DESC LIMIT 30', [$acct]) : []], [
                    'title' => 'Your limit and DCA orders, checked before you buy | Proofhound',
                    'description' => 'Limit and DCA orders on Jupiter that Proofhound checked before building, with its latest view of each token and a one-tap cancel.',
                    'path' => '/orders',
                    'noindex' => true,
                ]);
            } elseif ($path === '/api/guard') {
                Api::guardJson();
            } elseif ($path === '/mcp') {
                Api::mcp($method);
            } elseif ($path === '/guard') {
                self::guardPage();
            } elseif ($path === '/agent') {
                self::agentLog();
            } elseif ($path === '/tour') {
                $risky = Db::one("SELECT s.mint, s.first_seen, o.symbol FROM scout_seen s LEFT JOIN outcomes o ON o.mint = s.mint WHERE s.verdict = 'drop' AND o.symbol IS NOT NULL ORDER BY s.first_seen DESC LIMIT 1");
                View::page('tour', ['risky' => $risky], [
                    'title' => 'Take the tour: Proofhound in 3 minutes',
                    'description' => 'Eight live steps: a token check where every number comes with its source, a buy stopped by Check before you buy, a comparison, an open question, the rule robot, the jobs that run on their own and the Blink, MCP and x402 interfaces.',
                    'path' => '/tour',
                ]);
            } elseif (in_array($path, ['/narratives', '/peg', '/brief', '/pulse'], true)) {
                // Shortcuts: the latest scheduled report of that kind, or a fresh run when it is stale.
                $kind = ['/narratives' => 'narrative', '/peg' => 'depeg', '/brief' => 'brief', '/pulse' => null][$path];
                $fresh = $kind ? Db::one('SELECT id FROM runs WHERE kind = ? AND created_at > ? AND ' . Store::NOT_CHAT . ' ORDER BY created_at DESC LIMIT 1', [$kind, time() - 6 * 3600]) : null;
                header('Location: ' . ($kind === null ? '/#pulse' : ($fresh ? '/r/' . $fresh['id'] : '/?kind=' . $kind)), true, 302);
            } elseif ($path === '/telegram') {
                header('Location: ' . Telegram::link(), true, 302);
            } elseif (preg_match('#^/api/account(?:/(open|fund|swap|reset|autopilot|autopilot-run))?$#', $path, $m)) {
                AccountApi::handle(isset($m[1]) ? $m[1] : '', $method, self::client());
            } elseif ($path === '/api/suggest') {
                Suggest::handle();
            } elseif (preg_match('#^/api/chat(?:/(.+))?$#', $path, $m)) {
                Chat::handle(isset($m[1]) ? $m[1] : '', $method, self::client());
            } elseif ($path === '/chat') {
                View::page('chat', [], [
                    'title' => 'Chat with Proofhound: ask about any Solana token or wallet | Proofhound',
                    'description' => 'Ask in your own words. Proofhound checks Solana tokens and wallets with live CoinGecko and Solana data, every number comes with its source, and nothing is traded until you approve it.',
                    'path' => '/chat',
                ]);
            } elseif ($path === '/api/wallet/portfolio') {
                AccountApi::handle('wallet', $method, '');
            } elseif ($path === '/api/tx/send' && $method === 'POST') {
                AccountApi::handle('send', $method, '');
            } elseif ($path === '/account') {
                View::page('account', [], [
                    'title' => 'Your account: a practice account or your own wallet | Proofhound',
                    'description' => 'Practise with pretend SOL and USDC at real Jupiter prices, or connect or create a Solana wallet. Every trade is checked first: CoinGecko prices, a token check and the exact quote. The autopilot, a robot, can trade your practice account within limits you set.',
                    'path' => '/account',
                ]);
            } elseif ($path === '/skills') {
                $lastRuns = [];
                foreach (Db::all('SELECT r.kind, r.id, r.title, r.created_at FROM runs r JOIN (SELECT kind, MAX(created_at) AS m FROM runs WHERE ' . Store::NOT_CHAT . ' GROUP BY kind) x ON x.kind = r.kind AND x.m = r.created_at WHERE COALESCE(r.source, \'\') != \'chat\'') as $lr) {
                    $lastRuns[$lr['kind']] = $lr;
                }
                View::page('skills', ['entries' => Catalog::all(), 'last_runs' => $lastRuns], [
                    'title' => 'Every Proofhound agent and feature, A to Z, with guides | Proofhound',
                    'description' => 'Every agent and feature in one list, A to Z, each with a guide: token check, check before you buy, the practice robots, the autopilot, market mood, futures bets, new coins, best place to sell, stocks on Solana, companies holding SOL, whale watch, NFT check, portfolio coach, what if I had bought and more.',
                    'path' => '/skills',
                ]);
            } elseif (preg_match('#^/skills/([a-z0-9-]{2,40})$#', $path, $m)) {
                $ge = Catalog::get($m[1]);
                if (!$ge) {
                    self::notFound();
                    return;
                }
                $related = array_values(array_filter(Catalog::all(), function ($x) use ($ge) {
                    return $x['cat'] === $ge['cat'] && $x['slug'] !== $ge['slug'];
                }));
                View::page('guide', ['e' => $ge, 'src' => Catalog::sources($ge['classes']), 'runs' => $ge['kind'] ? Db::all('SELECT id, title, created_at FROM runs WHERE kind = ? AND ' . Store::NOT_CHAT . ' ORDER BY created_at DESC LIMIT 5', [$ge['kind']]) : [], 'related' => $related], [
                    'title' => $ge['label'] . ': how to use it | Proofhound',
                    'description' => $ge['does'],
                    'path' => '/skills/' . $ge['slug'],
                    'guide_self' => true,
                ]);
            } elseif (preg_match('#^/s/([a-z]{3,20})$#', $path, $m) && Skills\Registry::get($m[1])) {
                $fresh = Db::one('SELECT id FROM runs WHERE kind = ? AND created_at > ? AND ' . Store::NOT_CHAT . ' ORDER BY created_at DESC LIMIT 1', [$m[1], time() - 1800]);
                header('Location: ' . ($fresh ? '/r/' . $fresh['id'] : '/?kind=' . $m[1]), true, 302);
            } elseif ($path === '/trader') {
                $book = isset($_GET['book']) && $_GET['book'] === 'ai' ? 'ai' : 'rules';
                $ai = null;
                if ($book === 'ai') {
                    $ai = ['view' => json_decode((string) Db::kvGet('ai_trader_view', ''), true), 'llm' => Llm::available(), 'runs' => []];
                    foreach (Db::all("SELECT id, created_at, report FROM runs WHERE kind = 'aitrade' ORDER BY created_at DESC LIMIT 12") as $row) {
                        $rd = (array) dig(Store::decode($row['report']), 'data', []);
                        $ai['runs'][] = ['id' => $row['id'], 'at' => (int) $row['created_at'], 'out' => isset($rd['out']) ? $rd['out'] : [], 'model' => isset($rd['model']) ? $rd['model'] : null, 'decisions' => isset($rd['decisions']) ? $rd['decisions'] : []];
                    }
                }
                $o = Trader::stats($book === 'ai' ? 'rules' : 'ai');
                View::page('trader', ['stats' => Trader::stats($book), 'book' => $book, 'ai' => $ai, 'other' => ['equity' => $o['equity'], 'bankroll' => $o['bankroll'], 'open' => count($o['open']), 'closed' => count($o['closed']), 'mode' => $o['mode']]], $book === 'ai' ? [
                    'title' => 'AI robot: an AI that trades only on numbers it can source | Proofhound',
                    'description' => 'An AI reads CoinGecko market data, news and token checks through tools and writes its reason for every trade. A reason with a number it cannot source is thrown out, and every buy must pass the buy rules. Practice money only, every decision published.',
                    'path' => '/trader?book=ai',
                    'guide' => 'ai-trader',
                ] : [
                    'title' => 'Rule robot: a Solana trader that shows its work | Proofhound',
                    'description' => 'A Solana trading robot that buys only after a token check and an exact Jupiter quote, sells on fixed rules (loss limit, profit target, drop from the peak), and publishes every decision with its sources.',
                    'path' => '/trader',
                ]);
            } elseif ($path === '/smart') {
                $run = Db::one("SELECT id FROM runs WHERE kind = 'smart' ORDER BY created_at DESC LIMIT 1");
                View::page('smart', ['wallets' => Db::all('SELECT * FROM smart_wallets WHERE active = 1 ORDER BY realized DESC LIMIT 50'), 'signals' => Db::all('SELECT * FROM smart_signals ORDER BY at DESC LIMIT 30'), 'last' => (int) Db::kvGet('last_smart', 0), 'run' => $run ? $run['id'] : null], [
                    'title' => 'Smart money: Solana wallets with a real record | Proofhound',
                    'description' => 'Smart money: Solana wallets with a good record in CoinGecko profit and loss data, followed every hour. Their new positions become ideas that the rule robot checks in full before any buy.',
                    'path' => '/smart',
                ]);
            } elseif ($path === '/api/trader') {
                $st = Trader::stats(isset($_GET['book']) && $_GET['book'] === 'ai' ? 'ai' : 'rules');
                unset($st['log']);
                self::json(['ok' => true] + $st, 200, 30);
            } elseif ($path === '/track') {
                View::page('track', ['stats' => Outcomes::stats(), 'pending' => Outcomes::pending(), 'last' => (int) Db::kvGet('last_outcomes', 0), 'cal' => Calibrate::measure(), 'mult' => Calibrate::multipliers(), 'callog' => Db::all('SELECT * FROM calibration_log ORDER BY at DESC LIMIT 12')], [
                    'title' => 'Track record: how the calls turned out | Proofhound',
                    'description' => 'Every token Proofhound kept or dropped, and every buy it said looks OK, be careful or do not buy, is priced again from CoinGecko after 1 hour, 24 hours and 7 days. See how the calls turned out.',
                    'path' => '/track',
                ]);
            } elseif (preg_match('#^/api/ask/([a-z0-9]{6,16})$#', $path, $m) && $method === 'POST') {
                Api::askReport($m[1]);
            } elseif (preg_match('#^/api/stream/(targets|hit|beat)$#', $path, $m)) {
                self::stream($m[1]);
            } elseif (preg_match('#^/api/attestation/([1-9A-HJ-NP-Za-km-z]{32,44})$#', $path, $m)) {
                header('Access-Control-Allow-Origin: *');
                self::json(Attest::read($m[1]), 200, 30);
            } elseif ($path === '/api/squads/propose' && $method === 'POST') {
                self::squadsPropose();
            } elseif ($path === '/api/telegram' && $method === 'POST') {
                self::telegramWebhook();
            } elseif ($path === '/api/run') {
                self::runStart();
            } elseif (preg_match('#^/api/run/([a-z0-9]{16})$#', $path, $m)) {
                self::runPoll($m[1]);
            } elseif ($path === '/api/pulse') {
                self::json(Agent::pulse(), 200, 60);
            } elseif ($path === '/api/recent') {
                self::json(['items' => self::recentPublic(isset($_GET['kind']) ? (string) $_GET['kind'] : null)], 200, 15);
            } elseif ($path === '/api/watch') {
                self::watchApi($method);
            } elseif (preg_match('#^/api/watch/(\d+)$#', $path, $m) && $method === 'DELETE') {
                self::watchDelete((int) $m[1]);
            } elseif ($path === '/api/watch-wallet' && $method === 'POST') {
                self::watchWallet();
            } elseif (preg_match('#^/api/watch-wallet/(\d+)$#', $path, $m) && $method === 'DELETE') {
                $client = self::client();
                self::json(['ok' => $client && Watcher::removeWallet($client, (int) $m[1])]);
            } elseif (preg_match('#^/api/copy-watch(?:/(\d+))?$#', $path, $m)) {
                CopyWatch::api($method, isset($m[1]) ? (int) $m[1] : 0, self::client());
            } elseif ($path === '/api/agent-wallet') {
                self::json(Anchor::status(), 200, 20);
            } elseif (preg_match('#^/api/verify/([1-9A-HJ-NP-Za-km-z]{64,90})$#', $path, $m)) {
                self::json(Anchor::verify($m[1]));
            } elseif (preg_match('#^/api/post/([a-z0-9]{6,16})$#', $path, $m)) {
                // A post for X built from a report, with every figure checked against the report's sources.
                $rep = Store::report($m[1]);
                if (!$rep) {
                    self::json(['ok' => false, 'error' => 'No report with this ID.'], 404);
                } else {
                    $p = Post::forReport($rep);
                    self::json($p, $p['ok'] ? 200 : 422, $p['ok'] ? 300 : 0);
                }
            } elseif ($path === '/api/oracle' && $method === 'GET') {
                // A CoinGecko price signed by the agent key, for other agents and programs.
                $q = Oracle::quote(isset($_GET['mint']) ? (string) $_GET['mint'] : '', isset($_GET['coin']) ? (string) $_GET['coin'] : '');
                header('Access-Control-Allow-Origin: *');
                self::json($q, $q['ok'] ? 200 : 422);
            } elseif ($path === '/api/oracle/verify' && $method === 'POST') {
                $in = json_decode((string) file_get_contents('php://input'), true);
                header('Access-Control-Allow-Origin: *');
                self::json(Oracle::verify(is_array($in) && isset($in['statement']) ? $in['statement'] : null, is_array($in) && isset($in['signature']) ? (string) $in['signature'] : ''));
            } elseif ($path === '/oracle') {
                View::page('oracle', ['signer' => ($kp = Anchor::keypair()) ? $kp['pubkey'] : null], ['title' => 'Signed prices for agents: CoinGecko prices signed on Solana terms | Proofhound', 'description' => 'Get a CoinGecko price signed by the Proofhound agent key, and check it offline or on Solana with the Ed25519 signature program.', 'path' => '/oracle']);
            } elseif ($path === '/api/cron') {
                self::cron();
            } elseif ($path === '/api/tick' && $method === 'POST') {
                self::tick();
            } elseif ($path === '/api/health') {
                self::health();
            } else {
                self::notFound();
            }
        } catch (\Throwable $e) {
            error_log('web: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            if (strpos($path, '/api/') === 0) {
                self::json(['ok' => false, 'error' => 'Server error. The request was logged.'], 500);
            } else {
                http_response_code(500);
                View::page('error', ['code' => 500, 'message' => 'Something broke on our side. The error was logged; try again in a minute.'], ['title' => 'Server error | Proofhound', 'path' => $path, 'noindex' => true]);
            }
        }
    }

    // A fatal error (the time limit, memory) skips the catch above and would leave an empty answer, which a
    // browser reports as "Unexpected end of JSON input". This answers in the same shape as any other error.
    private static function onFatal(string $path): void
    {
        register_shutdown_function(function () use ($path) {
            $e = error_get_last();
            if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) || headers_sent()) {
                return;
            }
            $slow = stripos((string) $e['message'], 'Maximum execution time') !== false;
            $msg = $slow
                ? 'This took too long and was stopped. Try again: a second try is usually faster because the data is saved.'
                : 'Something broke on our side. The error was logged; try again in a minute.';
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            http_response_code($slow ? 504 : 500);
            header('Cache-Control: no-store');
            if (strpos($path, '/api/') === 0 || $path === '/mcp' || $path === '/actions.json') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_enc(['ok' => false, 'error' => $msg, 'message' => $msg]);
                return;
            }
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Server error | Proofhound</title><link rel="stylesheet" href="/assets/css/app.css"></head>'
                . '<body><main class="wrap page-head"><h1 class="page-title">Something went wrong</h1><p class="lead">' . e($msg) . '</p><p><a class="link-arrow" href="/">Back to the home page</a></p></main></body></html>';
        });
    }

    private static function headers(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Frame-Options: DENY');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
        if (strpos(base_url(), 'https://') === 0) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    // Notifications sent by the background loop need the public address of the site.
    private static function rememberPublicUrl(): void
    {
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        if ($host && !preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) && !env('APP_URL')) {
            $u = base_url();
            if (Db::kvGet('public_url') !== $u) {
                Db::kvSet('public_url', $u);
            }
        }
    }

    public static function json($data, int $code = 200, int $maxAge = 0): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header($maxAge > 0 ? 'Cache-Control: public, max-age=' . $maxAge : 'Cache-Control: no-store');
        echo json_enc($data);
    }

    private static function notFound(): void
    {
        // A script calling an address under /api/ expects JSON, even when the address or the method is wrong.
        $p = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
        if (strpos($p, '/api/') === 0) {
            self::json(['ok' => false, 'error' => 'There is no API at this address for a ' . (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET') . ' request.', 'message' => 'There is no API at this address.'], 404);
            return;
        }
        http_response_code(404);
        View::page('error', ['code' => 404, 'message' => 'There is nothing at this address. Reports use links like /r/abc123.'], ['title' => 'Not found | Proofhound', 'path' => '/404', 'noindex' => true]);
    }

    // Send the response now and keep working afterwards (Apache mod_php has no fastcgi_finish_request).
    public static function finishEarly(array $data): void
    {
        ignore_user_abort(true);
        @set_time_limit(280);
        $body = json_enc($data);
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Connection: close');
        header('Content-Length: ' . strlen($body));
        echo $body;
        @flush();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    // Called by the browser with sendBeacon when the page says the loop is due.
    private static function tick(): void
    {
        // Where a scheduler runs the agent loop (the container sets PH_SCHEDULER=1), a page visit never starts agent work.
        if (env('PH_SCHEDULER') === '1') {
            self::json(['ok' => true, 'due' => false, 'scheduler' => true]);
            return;
        }
        if (!Agent::cronDue()) {
            self::json(['ok' => true, 'due' => false]);
            return;
        }
        self::finishEarly(['ok' => true, 'due' => true]);
        Agent::cron(false);
    }

    // ---- Pages ----

    private static function home(): void
    {
        $recent = Store::recent(5);
        // The newest token check or price-move report, even when scheduled runs have filled the recent list.
        $lr = Db::one("SELECT id FROM runs WHERE kind IN ('token', 'move') AND " . Store::NOT_CHAT . ' ORDER BY created_at DESC LIMIT 1');
        $latest = $lr ? Store::report($lr['id']) : null;
        $auto = self::autoData();
        View::page('home', ['recent' => $recent, 'latest' => $latest, 'stats' => Store::stats(), 'auto' => $auto, 'q' => isset($_GET['q']) ? mb_substr((string) $_GET['q'], 0, 200) : ''], [
            'title' => 'Proofhound: Solana research agents with a receipt for every number',
            'description' => 'AI research agents for Solana: they check tokens and wallets, keep watch on new launches, rug pull signs and the wallets you follow on their own, and trace every number to live CoinGecko and Solana data.',
            'path' => '/',
        ]);
    }

    // What runs on a schedule and what each job last did, for the home page and /auto.
    private static function autoData(): array
    {
        return [
            'scout' => ($scoutRow = Store::recent(1, 'scout')) ? $scoutRow[0] : null,
            'scout_every' => (int) env('SCOUT_INTERVAL_MIN', 20),
            'watch_every' => (int) env('WATCH_INTERVAL_MIN', 10),
            'watching' => (int) Db::one('SELECT COUNT(DISTINCT mint) AS n FROM watch')['n'],
            'alerts24' => (int) Db::one('SELECT COUNT(*) AS n FROM alerts WHERE created_at > ?', [time() - 86400])['n'],
            'last_watch' => (int) Db::kvGet('last_watch', 0),
            'brief' => ($br = Store::recent(1, 'brief')) ? $br[0] : null,
            'brief_every' => (int) env('BRIEF_INTERVAL_MIN', 360),
            'wallet_every' => (int) env('WALLET_WATCH_INTERVAL_MIN', 60),
            'wallets' => (int) Db::one('SELECT COUNT(*) AS n FROM wallet_watch')['n'],
            'tracked' => array_map('intval', Db::one('SELECT COUNT(*) AS n, COALESCE(SUM(p_1h IS NOT NULL), 0) AS h1 FROM outcomes')),
            'trader' => ['mode' => Trader::mode(), 'open' => (int) Db::one("SELECT COUNT(*) AS n FROM trader_positions WHERE status = 'open' AND COALESCE(book, 'rules') = 'rules'")['n'], 'closed' => (int) Db::one("SELECT COUNT(*) AS n FROM trader_positions WHERE status = 'closed' AND COALESCE(book, 'rules') = 'rules'")['n'], 'equity' => ($eq = Db::one('SELECT sol FROM trader_equity ORDER BY t DESC LIMIT 1')) ? (float) $eq['sol'] : null],
            'ai' => Llm::available() ? ['open' => (int) Db::one("SELECT COUNT(*) AS n FROM trader_positions WHERE status = 'open' AND book = 'ai'")['n'], 'equity' => ($eq = Db::one('SELECT ai_sol FROM trader_equity WHERE ai_sol IS NOT NULL ORDER BY t DESC LIMIT 1')) ? (float) $eq['ai_sol'] : null, 'last' => ($ar = Db::one("SELECT id FROM runs WHERE kind = 'aitrade' ORDER BY created_at DESC LIMIT 1")) ? $ar['id'] : null] : null,
            'smart' => (int) Db::one('SELECT COUNT(*) AS n FROM smart_wallets WHERE active = 1')['n'],
            'peg' => ($pg = Db::one("SELECT id, report FROM runs WHERE kind = 'depeg' ORDER BY created_at DESC LIMIT 1")) ? ['id' => $pg['id'], 'summary' => ['pass' => 'every peg holds', 'warn' => 'an asset is drifting', 'fail' => 'an asset is off its peg'][Store::decode($pg['report'])['data']['worst']]] : null,
            'stream' => ($beat = json_decode((string) Db::kvGet('stream_beat', ''), true)) && $beat['at'] > time() - 120 && $beat['connected'] ? $beat : null,
        ];
    }

    // The exact bytes a receipt commits to: their SHA-256 is the hash in the report's memo on Solana, so anyone can
    // check a receipt without trusting this server's verify page (curl -s .../canonical | sha256sum).
    private static function canonical(string $id): void
    {
        $rep = Store::report($id);
        if (!$rep) {
            self::json(['ok' => false, 'error' => 'No such report.'], 404);
            return;
        }
        $body = Anchor::canonical($rep);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=86400');
        header('X-Content-SHA256: ' . hash('sha256', $body));
        header('Content-Disposition: inline; filename="proofhound-' . $id . '-canonical.json"');
        echo $body;
    }

    private static function report(string $id): void
    {
        $rep = Store::report($id);
        if (!$rep) {
            self::notFound();
            return;
        }
        $desc = mb_substr(Markdown::plain((string) $rep['summary']), 0, 155);
        if (isset($_GET['fragment'])) {
            header('Cache-Control: no-store');
            View::partial('report', ['rep' => $rep, 'fragment' => true]);
            return;
        }
        View::page('report', ['rep' => $rep], [
            'title' => title_plain($rep['title']) . ' | Proofhound',
            'description' => $desc,
            'path' => '/r/' . $id,
            'type' => 'article',
            'image' => isset($rep['subject']['image']) ? $rep['subject']['image'] : null,
            // Wallet scans and chat answers are reachable by link only, so search engines skip them.
            'noindex' => in_array($rep['kind'], Store::WALLET_KINDS, true) || (($srow = Db::one('SELECT source FROM runs WHERE id = ?', [$id])) && $srow['source'] === 'chat'),
            'guide' => Catalog::slugForKind((string) $rep['kind']),
        ]);
    }

    private static function dossier(string $x): void
    {
        $mint = null;
        if (is_sol_address($x)) {
            $mint = $x;
        } else {
            $r = Db::one("SELECT mint, COUNT(*) AS n FROM runs WHERE UPPER(symbol) = ? AND mint IS NOT NULL AND kind IN ('token', 'move', 'guard', 'trade', 'postmortem', 'backtest') GROUP BY mint ORDER BY n DESC LIMIT 1", [strtoupper(ltrim($x, '$'))]);
            $mint = $r ? $r['mint'] : null;
        }
        $runs = $mint ? Db::all("SELECT id, kind, title, symbol, image, risk_level, risk_score, figures, grounded, source, created_at FROM runs WHERE mint = ? AND kind != 'wallet' AND " . Store::NOT_CHAT . " ORDER BY created_at DESC LIMIT 60", [$mint]) : [];
        if (!$runs) {
            http_response_code(404);
            View::page('error', ['code' => 404, 'message' => 'Proofhound has no reports on this token yet. Check it from the home page and its history will start.'], ['title' => 'No token history yet | Proofhound', 'path' => '/t/' . $x, 'noindex' => true]);
            return;
        }
        $latest = null;
        $series = [];
        $traced = [0, 0];
        foreach ($runs as $r) {
            $traced[0] += (int) $r['grounded'];
            $traced[1] += (int) $r['figures'];
            if (!$latest && $r['kind'] === 'token') {
                $latest = Store::report($r['id']);
            }
            if (in_array($r['kind'], ['token', 'trade'], true) && $r['risk_score'] !== null) {
                $series[] = [(int) $r['created_at'], (float) $r['risk_score']];
            }
        }
        $head = ['symbol' => '', 'name' => '', 'image' => null];
        foreach ($runs as $r) {
            if ($r['symbol']) {
                $head['symbol'] = $r['symbol'];
                $head['image'] = $head['image'] ?: $r['image'];
            }
        }
        if ($latest) {
            $head['name'] = $latest['subject']['name'];
        }
        try {
            $att = Attest::read($mint);
        } catch (\Throwable $e) {
            $att = ['ok' => false];
        }
        $sym = strtoupper((string) $head['symbol']);
        View::page('dossier', [
            'mint' => $mint, 'runs' => $runs, 'latest' => $latest, 'series' => array_reverse($series), 'traced' => $traced, 'head' => $head, 'att' => $att,
            'outcomes' => Db::all('SELECT * FROM outcomes WHERE mint = ? ORDER BY t0 DESC LIMIT 20', [$mint]),
            'positions' => Db::all('SELECT * FROM trader_positions WHERE mint = ? ORDER BY entry_at DESC LIMIT 10', [$mint]),
        ], [
            'title' => 'Is ' . $sym . ' safe? Risk history and every report | Proofhound',
            'description' => $latest ? mb_substr(Markdown::plain($latest['summary']), 0, 155) : 'Every Proofhound report on ' . $sym . ' with its sources, the risk score over time and what happened after each decision.',
            'path' => '/t/' . $mint,
            'image' => $head['image'],
        ]);
    }

    private static function raw(string $id, string $call): void
    {
        $json = Store::raw($id, $call);
        if ($json === null) {
            $run = Db::one('SELECT source, created_at FROM runs WHERE id = ?', [$id]);
            $pruned = $run && in_array($run['source'], Store::AUTO_SOURCES, true);
            self::json(['ok' => false, 'error' => $pruned
                ? 'The raw response of ' . $call . ' was removed to save space, as for every automatic report after a few days. The report still shows each figure with this call\'s URL, status and time.'
                : 'No stored response for ' . $call . ' in report ' . $id . '.'], 404);
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=86400');
        header('X-Robots-Tag: noindex');
        $data = json_decode($json, true);
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function scout(): void
    {
        $runs = Store::recent(12, 'scout');
        $latest = $runs ? Store::report($runs[0]['id']) : null;
        View::page('scout', ['runs' => $runs, 'latest' => $latest, 'rules' => Skills\Scout::rules(), 'notify' => Notify::enabled(),
            'last' => (int) Db::kvGet('last_scout', 0)], [
            'title' => 'New tokens, checked: the newest Solana pools every 20 minutes | Proofhound',
            'description' => 'Proofhound checks the newest Solana trading pools on a schedule, drops tokens whose creator can still print more, with little money in their pools or a few big holders, and explains every decision.',
            'path' => '/scout',
        ]);
    }

    private static function guardPage(): void
    {
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : '';
        View::page('guard', ['mint' => $mint, 'amount' => isset($_GET['amount']) && is_numeric($_GET['amount']) ? (float) $_GET['amount'] : 1, 'recent' => Store::recent(8, 'guard')], [
            'title' => 'Check before you buy: a Solana trade checked before you sign | Proofhound',
            'description' => 'Before you buy a Solana token, Proofhound gets the exact price on Jupiter, compares it with CoinGecko, checks the token on Solana for traps and answers: looks OK to buy, be careful, or do not buy. Also as a Blink and an MCP tool.',
            'path' => '/guard',
        ]);
    }

    private static function agentLog(): void
    {
        $rows = Db::all("SELECT a.kind, a.message, a.run_id, a.data, a.created_at, r.source, r.grounded, r.figures, r.anchor_status FROM activity a LEFT JOIN runs r ON r.id = a.run_id WHERE COALESCE(r.source, '') != 'chat' ORDER BY a.created_at DESC LIMIT 80");
        $by = Db::all("SELECT COALESCE(source, 'web') AS source, COUNT(*) AS n, SUM(figures) AS figures, SUM(grounded) AS grounded FROM runs GROUP BY COALESCE(source, 'web')");
        // Token alerts only: alerts about a wallet (wallet alerts, rug alarms, followed buys) belong to the person who set them.
        $alerts = Db::all("SELECT symbol, kind, message, run_id, created_at FROM alerts WHERE kind NOT IN ('wallet', 'rug', 'copy') ORDER BY created_at DESC LIMIT 12");
        View::page('agent', ['rows' => $rows, 'by' => $by, 'alerts' => $alerts, 'kv' => [
            'scout' => (int) Db::kvGet('last_scout', 0),
            'watch' => (int) Db::kvGet('last_watch', 0),
            'brief' => (int) Db::kvGet('last_brief', 0),
            'wallets' => (int) Db::kvGet('last_wallet_watch', 0),
            'trader' => (int) Db::kvGet('last_trader', 0),
            'smart' => (int) Db::kvGet('last_smart', 0),
            'narrative' => (int) Db::kvGet('last_narrative', 0),
            'depeg' => (int) Db::kvGet('last_depeg', 0),
            'eval' => (int) Db::kvGet('last_eval', 0),
        ]], [
            'title' => 'Agent log: what the agent did on its own | Proofhound',
            'description' => 'Every run of the Proofhound agent: new token checks, market summaries, alert checks, wallet scans, buy checks and receipts, with the source of each.',
            'path' => '/agent',
        ]);
    }

    private static function receipts(): void
    {
        $sig = isset($_GET['sig']) ? trim((string) $_GET['sig']) : '';
        if ($sig !== '' && preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $sig)) {
            header('Location: /receipt/' . $sig, true, 303);
            return;
        }
        View::page('receipts', ['rows' => Store::anchored(40), 'stats' => Store::stats()], [
            'title' => 'Receipts on Solana: check that a Proofhound report was not changed | Proofhound',
            'description' => 'Every Proofhound report is hashed and the hash is written to Solana in a Memo transaction signed by the agent. Paste a signature to check a report has not changed.',
            'path' => '/receipts',
        ]);
    }

    private static function receipt(string $sig): void
    {
        $res = Anchor::verify($sig);
        View::page('receipt', ['res' => $res, 'sig' => $sig], ['title' => 'Receipt ' . short_addr($sig, 6, 6) . ' | Proofhound', 'description' => 'A Proofhound report checked against its receipt on Solana.', 'path' => '/receipt/' . $sig, 'noindex' => true]);
    }

    private static function sitemap(): void
    {
        header('Content-Type: application/xml; charset=utf-8');
        $b = base_url();
        $urls = array_merge(['/', '/skills', '/account', '/menu', '/market', '/reports', '/auto', '/words'], array_map(function ($x) {
            return '/skills/' . $x;
        }, array_keys(Catalog::all())), [ '/trader', '/trader?book=ai', '/guard', '/scout', '/watch', '/wallet', '/smart', '/receipts', '/agent', '/track', '/eval', '/pay', '/tour', '/method', '/oracle']);
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $u) {
            echo '<url><loc>' . e($b . $u) . '</loc><changefreq>hourly</changefreq></url>' . "\n";
        }
        foreach (Db::all("SELECT mint, MAX(created_at) AS t FROM runs WHERE kind = 'token' AND mint IS NOT NULL GROUP BY mint ORDER BY t DESC LIMIT 100") as $r) {
            echo '<url><loc>' . e($b . '/t/' . $r['mint']) . '</loc><lastmod>' . gmdate('Y-m-d', (int) $r['t']) . '</lastmod></url>' . "\n";
        }
        foreach (Db::all("SELECT id, created_at FROM runs WHERE kind IN ('token','move','compare','brief','narrative','backtest','postmortem') ORDER BY created_at DESC LIMIT 200") as $r) {
            echo '<url><loc>' . e($b . '/r/' . $r['id']) . '</loc><lastmod>' . gmdate('Y-m-d', (int) $r['created_at']) . '</lastmod></url>' . "\n";
        }
        echo '</urlset>';
    }

    private static function recentPublic($kind = null): array
    {
        $out = [];
        foreach (Store::recent(12, in_array($kind, ['token', 'move', 'scout', 'compare', 'guard', 'brief'], true) ? $kind : null) as $r) {
            $out[] = [
                'id' => $r['id'], 'kind' => $r['kind'], 'title' => $r['title'], 'symbol' => $r['symbol'], 'image' => $r['image'],
                'risk_level' => $r['risk_level'], 'risk_score' => $r['risk_score'], 'figures' => (int) $r['figures'], 'grounded' => (int) $r['grounded'],
                'created_at' => (int) $r['created_at'], 'anchored' => $r['anchor_status'] === 'sent',
            ];
        }
        return $out;
    }

    // ---- Streaming agent run (Server-Sent Events over GET) ----

    private static function agentStream(): void
    {
        ignore_user_abort(true);
        @set_time_limit(150);
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', 'off');
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-store, no-transform');
        header('X-Accel-Buffering: no');
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @ob_implicit_flush(true);
        $send = function ($type, $data) {
            echo 'event: ' . $type . "\n" . 'data: ' . json_enc($data) . "\n\n";
            @flush();
        };
        echo ':' . str_repeat(' ', 2048) . "\n\n";
        @flush();

        $q = trim(mb_substr((string) (isset($_GET['q']) ? $_GET['q'] : ''), 0, 300));
        $kind = isset($_GET['kind']) && in_array($_GET['kind'], ['token', 'move', 'wallet', 'scout'], true) ? $_GET['kind'] : null;
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : null;
        $address = isset($_GET['address']) && is_sol_address($_GET['address']) ? $_GET['address'] : null;
        if ($q === '' && !$mint && !$address && !in_array($kind, ['scout', 'brief'], true)) {
            $send('error', ['message' => 'Type a token name, ticker, mint address or wallet.']);
            return;
        }
        if (!CoinGecko::configured()) {
            $send('error', ['message' => 'This server has no CoinGecko API key. Set CG_API_KEY in .env.']);
            return;
        }
        $bucket = $kind === 'scout' ? 'scout' : 'agent';
        $allowed = ($kind === 'scout' ? Db::allow('scout', 3, 600) : Db::allow('agent', (int) env('RATE_AGENT_PER_10MIN', 20), 600))
            // and one hard stop for everyone together, so many addresses cannot spend the API keys without limit
            && Db::allowKey('agent-global', (int) env('RATE_AGENT_GLOBAL_PER_HOUR', 240), 3600);
        if (!$allowed) {
            $send('error', ['message' => 'Rate limit reached for ' . $bucket . ' runs from your network. Wait a few minutes, or open a recent report below.']);
            return;
        }
        $opt = ['source' => 'web', 'ip' => ip_hash()];
        if ($kind) {
            $opt['kind'] = $kind;
        }
        if ($mint) {
            $opt['mint'] = $mint;
        }
        if ($address) {
            $opt['address'] = $address;
        }
        if ($kind === 'scout') {
            $opt['only_new'] = false;
        }
        if ($kind === 'wallet') {
            $opt['policy'] = [
                'stable_min' => isset($_GET['stable_min']) ? (float) $_GET['stable_min'] : 20,
                'single_max' => isset($_GET['single_max']) ? (float) $_GET['single_max'] : 40,
                'exit_max' => isset($_GET['exit_max']) ? (float) $_GET['exit_max'] : 2,
            ];
        }
        $send('start', ['q' => $q, 'kind' => $kind, 'llm' => Llm::available()]);
        try {
            Agent::run($q !== '' ? $q : ($kind === 'scout' ? 'scout new Solana pools' : (string) ($mint ?: $address)), $send, $opt);
        } catch (\Throwable $e) {
            error_log('agent: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $send('error', ['message' => 'The agent hit an internal error and stopped. The error was logged.']);
        }
    }

    // ---- Job + poll runs: work through any proxy, including Cloudflare quick tunnels that buffer SSE ----

    private static function runParams(): array
    {
        $q = trim(mb_substr((string) (isset($_GET['q']) ? $_GET['q'] : ''), 0, 300));
        $kind = isset($_GET['kind']) && in_array($_GET['kind'], ['token', 'move', 'wallet', 'scout', 'compare', 'guard', 'brief', 'ask', 'backtest', 'postmortem', 'narrative', 'depeg', 'news', 'aitrade'], true) ? $_GET['kind'] : null;
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : null;
        $address = isset($_GET['address']) && is_sol_address($_GET['address']) ? $_GET['address'] : null;
        $opt = ['source' => 'web', 'ip' => ip_hash()];
        $client = self::client();
        if ($client !== '') {
            $opt['client'] = $client;
        }
        $reg = $kind === null && isset($_GET['kind']) ? Skills\Registry::get((string) $_GET['kind']) : null;
        if ($reg && empty($reg['hidden'])) {
            $kind = $reg['kind'];
            $opt['arg'] = $mint ?: ($address ?: Skills\Registry::cleanArg($q, $reg));
        }
        // From the account page, a free-text instruction goes to the operator agent.
        if ($kind === null && !empty($_GET['acct']) && $q !== '' && Llm::available()) {
            $kind = 'ask';
        }
        if (isset($_GET['amount']) && is_numeric($_GET['amount'])) {
            $opt['amount'] = (float) clamp((float) $_GET['amount'], 0.001, 100);
        }
        if ($kind) {
            $opt['kind'] = $kind;
        }
        if ($mint) {
            $opt['mint'] = $mint;
        }
        if ($address) {
            $opt['address'] = $address;
        }
        if ($kind === 'scout') {
            $opt['only_new'] = false;
        }
        if ($kind === 'wallet') {
            $opt['policy'] = [
                'stable_min' => isset($_GET['stable_min']) ? (float) $_GET['stable_min'] : 20,
                'single_max' => isset($_GET['single_max']) ? (float) $_GET['single_max'] : 40,
                'exit_max' => isset($_GET['exit_max']) ? (float) $_GET['exit_max'] : 2,
            ];
        }
        $error = null;
        $noArg = $reg && ($reg['needs'] === 'none' || !empty($reg['optional']) || ($reg['needs'] === 'wallet' && $client !== '' && Demo::has($client)));
        if ($q === '' && !$mint && !$address && !$noArg && !in_array($kind, ['scout', 'brief', 'narrative', 'depeg', 'news', 'aitrade'], true)) {
            $error = 'Type a token name, ticker, mint address or wallet.';
        } elseif (!CoinGecko::configured()) {
            $error = 'This server has no CoinGecko API key. Set CG_API_KEY in .env.';
        } elseif ($kind === 'aitrade') {
            // One shared paper book: a visitor may trigger a decision, but not more than a few an hour across everyone.
            $why = Agent::heavyRefusal('aitrade');
            if ($why !== null) {
                $error = $why;
            } else {
                $opt['guarded'] = true;
            }
        }
        $fixed = ['scout' => 'scout new Solana pools', 'brief' => 'solana market brief', 'narrative' => 'solana narrative radar', 'depeg' => 'stablecoin and LST peg check', 'news' => 'crypto news brief', 'aitrade' => 'ai trader decision'];
        if ($reg) {
            $fixed[$kind] = strtolower($reg['label']);
        }
        $text = $q !== '' ? $q : (isset($fixed[$kind]) ? $fixed[$kind] : (string) ($mint ?: $address));
        return [$text, $opt, $error, $kind];
    }

    private static function runStart(): void
    {
        list($text, $opt, $error, $kind) = self::runParams();
        if ($error) {
            self::json(['ok' => false, 'error' => $error], 422);
            return;
        }
        $allowed = ($kind === 'scout' ? Db::allow('scout', 3, 600) : Db::allow('agent', (int) env('RATE_AGENT_PER_10MIN', 20), 600))
            // and one hard stop for everyone together, so many addresses cannot spend the API keys without limit
            && Db::allowKey('agent-global', (int) env('RATE_AGENT_GLOBAL_PER_HOUR', 240), 3600);
        if (!$allowed) {
            self::json(['ok' => false, 'error' => 'Rate limit reached for ' . ($kind === 'scout' ? 'scout' : 'agent') . ' runs from your network. Wait a few minutes, or open a recent report below.'], 429);
            return;
        }
        $token = rid(8);
        if (mt_rand(1, 50) === 1) {
            Db::exec('DELETE FROM job_events WHERE created_at < ?', [time() - 86400]);
        }
        $seq = 0;
        $emit = function ($type, $data) use ($token, &$seq) {
            $seq++;
            Db::exec('INSERT INTO job_events (token, seq, type, data, created_at) VALUES (?, ?, ?, ?, ?)', [$token, $seq, $type, json_enc($data), time()]);
        };
        $emit('start', ['q' => $text, 'kind' => $kind, 'llm' => Llm::available()]);
        self::finishEarly(['ok' => true, 'token' => $token]);
        try {
            Agent::run($text, $emit, $opt);
        } catch (\Throwable $e) {
            error_log('agent job: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $emit('error', ['message' => 'The agent hit an internal error and stopped. The error was logged.']);
        }
    }

    private static function runPoll(string $token): void
    {
        $since = isset($_GET['since']) ? max(0, (int) $_GET['since']) : 0;
        $rows = Db::all('SELECT seq, type, data FROM job_events WHERE token = ? AND seq > ? ORDER BY seq LIMIT 200', [$token, $since]);
        $events = [];
        foreach ($rows as $r) {
            $events[] = ['seq' => (int) $r['seq'], 'type' => $r['type'], 'data' => json_decode($r['data'], true)];
        }
        if (!$events && $since === 0 && !Db::one('SELECT seq FROM job_events WHERE token = ? LIMIT 1', [$token])) {
            self::json(['ok' => false, 'error' => 'Unknown or expired run.'], 404);
            return;
        }
        self::json(['ok' => true, 'events' => $events]);
    }

    // ---- Watchlist API ----

    private static function client(): string
    {
        $c = isset($_SERVER['HTTP_X_CLIENT_ID']) ? strtolower((string) $_SERVER['HTTP_X_CLIENT_ID']) : '';
        return Watcher::validClient($c) ? $c : '';
    }

    private static function watchApi(string $method): void
    {
        $client = self::client();
        if (!$client) {
            self::json(['ok' => false, 'error' => 'Missing client ID. Reload the page.'], 400);
            return;
        }
        if ($method === 'POST') {
            if (!Db::allow('watch', 20, 600)) {
                self::json(['ok' => false, 'error' => 'Too many changes. Wait a few minutes.'], 429);
                return;
            }
            $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
            $q = trim((string) (isset($in['q']) ? $in['q'] : ''));
            if ($q !== '' && (strpos($q, '%') !== false || preg_match('/\b(drops?|falls?|rises?|pumps?|dumps?|liquidity|when|alert)\b/i', $q))) {
                $rule = Watcher::parseRule($q);
                $q = $rule['q'];
                $in = array_merge($in, $rule);
            }
            if ($q === '') {
                self::json(['ok' => false, 'error' => 'Enter a token ticker or mint address.'], 422);
                return;
            }
            $r = Watcher::add($client, $q, $in);
            self::json($r, $r['ok'] ? 200 : 422);
            return;
        }
        self::json(['ok' => true] + Watcher::listFor($client) + ['interval_min' => (int) env('WATCH_INTERVAL_MIN', 10)]);
    }

    // Endpoints for the CoinGecko WebSocket worker (bin/stream.mjs), protected by CRON_SECRET.
    // The cron and stream endpoints take CRON_SECRET in the X-Cron-Secret header, never in the URL, where it would
    // end up in access logs. A secret shorter than 16 characters is treated as unset.
    private static function cronAuthorized(): bool
    {
        $secret = (string) env('CRON_SECRET', '');
        $hdr = isset($_SERVER['HTTP_X_CRON_SECRET']) ? (string) $_SERVER['HTTP_X_CRON_SECRET'] : '';
        return strlen($secret) >= 16 && $hdr !== '' && hash_equals($secret, $hdr);
    }

    private static function stream(string $what): void
    {
        if (!self::cronAuthorized()) {
            self::json(['ok' => false], 403);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        if ($what === 'targets') {
            // The worker reads the CoinGecko key from its own settings; the server never hands a key out.
            self::json(['ok' => true, 'targets' => Watcher::streamTargets(), 'plan' => CoinGecko::plan()]);
        } elseif ($what === 'hit') {
            $mint = isset($in['mint']) ? (string) $in['mint'] : '';
            if (!is_sol_address($mint)) {
                self::json(['ok' => false, 'error' => 'bad mint'], 422);
                return;
            }
            @set_time_limit(90);
            self::json(['ok' => true] + Watcher::streamHit($mint, isset($in['price']) ? $in['price'] : null, isset($in['liq']) ? $in['liq'] : null));
        } else {
            Db::kvSet('stream_beat', json_enc(['at' => time(), 'ticks' => (int) (isset($in['ticks']) ? $in['ticks'] : 0), 'mints' => (int) (isset($in['mints']) ? $in['mints'] : 0), 'connected' => !empty($in['connected'])]));
            self::json(['ok' => true]);
        }
    }

    private static function orderApi(string $what): void
    {
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $account = isset($in['account']) ? (string) $in['account'] : '';
        $mint = isset($_GET['mint']) && is_sol_address($_GET['mint']) ? $_GET['mint'] : '';
        if (!is_sol_address($account) || ($what !== 'cancel' && !$mint)) {
            self::json(['message' => 'Need a token and a connected wallet.'], 422);
            return;
        }
        if (!Db::allow('orders', 12, 600)) {
            self::json(['message' => 'Too many order requests. Wait a few minutes.'], 429);
            return;
        }
        @set_time_limit(90);
        if ($what === 'limit') {
            $r = Orders::limit($account, $mint, (float) (isset($_GET['amount']) ? $_GET['amount'] : 0), (float) (isset($_GET['price']) ? $_GET['price'] : 0));
        } elseif ($what === 'dca') {
            $every = ['hour' => 3600, 'day' => 86400, 'week' => 604800];
            $r = Orders::dca($account, $mint, (float) (isset($_GET['total']) ? $_GET['total'] : 0), (int) (isset($_GET['n']) ? $_GET['n'] : 0), isset($_GET['every']) && isset($every[$_GET['every']]) ? $every[$_GET['every']] : 86400);
        } else {
            $order = isset($_GET['order']) ? (string) $_GET['order'] : '';
            $r = is_sol_address($order) ? Orders::cancel($account, isset($_GET['kind']) && $_GET['kind'] === 'dca' ? 'dca' : 'limit', $order) : ['ok' => false, 'error' => 'Unknown order.'];
        }
        if (!$r['ok']) {
            self::json(['message' => $r['error']], 422);
            return;
        }
        self::json(['transaction' => $r['tx'], 'message' => $r['message'], 'decision' => isset($r['decision']) ? $r['decision'] : null, 'report' => isset($r['report']) ? $r['report'] : null]);
    }

    private static function squadsPropose(): void
    {
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $ms = isset($in['multisig']) ? trim((string) $in['multisig']) : '';
        $member = isset($in['member']) ? trim((string) $in['member']) : '';
        $rep = Store::report(isset($in['report']) ? (string) $in['report'] : '');
        if (!is_sol_address($ms) || !is_sol_address($member) || !$rep || $rep['kind'] !== 'wallet' || empty($rep['data']['proposal']['amount_raw'])) {
            self::json(['ok' => false, 'error' => 'Need a multisig address, a member wallet and a wallet scan with a draft rebalance.'], 422);
            return;
        }
        if (!Db::allow('squads', 10, 600)) {
            self::json(['ok' => false, 'error' => 'Too many requests. Wait a few minutes.'], 429);
            return;
        }
        @set_time_limit(60);
        $p = $rep['data']['proposal'];
        $r = Squads::buildProposal($ms, $member, $p['in_mint'] === 'native' ? Solana::WSOL : $p['in_mint'], $p['out_mint'], (string) $p['amount_raw'], 'Proofhound rebalance, report ' . $rep['id']);
        if ($r['ok']) {
            $r['vault_matches'] = isset($rep['subject']['address']) && $rep['subject']['address'] === $r['vault'];
            $r['squads_url'] = 'https://app.squads.so/squads/' . $ms . '/transactions';
        }
        self::json($r, $r['ok'] ? 200 : 422);
    }

    private static function telegramWebhook(): void
    {
        $hdr = isset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']) ? (string) $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] : '';
        if (!Telegram::enabled() || $hdr === '' || !hash_equals(Telegram::secret(), $hdr)) {
            self::json(['ok' => false], 403);
            return;
        }
        $u = json_decode((string) file_get_contents('php://input'), true);
        self::finishEarly(['ok' => true]);
        if (is_array($u)) {
            Telegram::handleUpdate($u);
        }
    }

    private static function watchWallet(): void
    {
        $client = self::client();
        if (!$client) {
            self::json(['ok' => false, 'error' => 'Missing client ID. Reload the page.'], 400);
            return;
        }
        if (!Db::allow('watch', 20, 600)) {
            self::json(['ok' => false, 'error' => 'Too many changes. Wait a few minutes.'], 429);
            return;
        }
        @set_time_limit(90);
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $r = Watcher::addWallet($client, trim((string) (isset($in['address']) ? $in['address'] : '')), $in);
        self::json($r, $r['ok'] ? 200 : 422);
    }

    private static function watchDelete(int $id): void
    {
        $client = self::client();
        self::json(['ok' => $client && Watcher::remove($client, $id)]);
    }

    private static function cron(): void
    {
        if (!self::cronAuthorized()) {
            self::json(['ok' => false, 'error' => 'Forbidden'], 403);
            return;
        }
        ignore_user_abort(true);
        @set_time_limit(280);
        self::json(Agent::cron(isset($_GET['force'])));
    }

    private static function health(): void
    {
        $cg = new CoinGecko(null);
        $p = $cg->get(['path' => '/ping', 'ttl' => 30, 'label' => 'ping']);
        self::json([
            'ok' => $p['ok'],
            'coingecko' => $p['ok'],
            'plan' => CoinGecko::plan(),
            'llm' => Llm::available(),
            'anchor_cluster' => Solana::anchorCluster(),
            'notify' => Notify::enabled(),
            'last_scout' => (int) Db::kvGet('last_scout', 0),
            'last_watch' => (int) Db::kvGet('last_watch', 0),
            'php' => PHP_VERSION,
        ], 200, 10);
    }
}
