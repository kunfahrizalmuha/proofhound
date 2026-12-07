<?php
namespace Proofhound;

use Proofhound\Skills\Token;

// Smart money. Discovery: the largest buyers of trending Solana tokens are
// vetted with CoinGecko's wallet PnL; wallets with a real record are followed.
// Follow: their balances are re-read every hour, and a new position worth
// $1,000 or more becomes a signal that the trading agent screens like any other.
class Smart
{
    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS smart_wallets (address TEXT PRIMARY KEY, realized REAL, unrealized REAL, tokens INTEGER, win_rate REAL, found_at INTEGER, found_via TEXT, found_run TEXT, last_checked INTEGER, snapshot TEXT, active INTEGER DEFAULT 1)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS smart_signals (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER, wallet TEXT, mint TEXT, symbol TEXT, name TEXT, image TEXT, value_usd REAL, price REAL)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS smart_signals_at ON smart_signals(at)');
    }

    public static function rules(): array
    {
        return ['min_realized' => (float) env('SMART_MIN_PNL', 25000), 'max_realized' => (float) env('SMART_MAX_PNL', 20000000), 'min_win' => (float) env('SMART_MIN_WIN', 50), 'min_tokens' => 5, 'max_tokens' => 2000, 'min_signal' => (float) env('SMART_MIN_SIGNAL', 1000)];
    }

    // Discovery as a verified report (kind 'smart').
    public static function collect(Ctx $ctx): array
    {
        $L = $ctx->L;
        $R = self::rules();
        $s = $ctx->begin('fetch', 'Finding the largest recent buyers of trending Solana tokens');
        $tr = $ctx->cg->get(CoinGecko::sTrendingPools('24h'));
        $tokens = [];
        foreach (array_slice((array) dig($tr['json'], 'data', []), 0, 10) as $p) {
            $bid = (string) dig($p, 'relationships.base_token.data.id');
            $mint = strpos($bid, 'solana_') === 0 ? substr($bid, 7) : null;
            if ($mint && !in_array($mint, [Solana::WSOL, Solana::USDC, Solana::USDT], true) && !isset($tokens[$mint])) {
                $tokens[$mint] = explode(' / ', (string) dig($p, 'attributes.name'))[0];
            }
            if (count($tokens) >= 5) {
                break;
            }
        }
        $specs = [];
        foreach (array_keys($tokens) as $i => $m) {
            $specs['t' . $i] = CoinGecko::sTrades($m, 2000);
        }
        $tr = $specs ? $ctx->cg->batch($specs) : [];
        $known = array_flip(array_column(Db::all('SELECT address FROM smart_wallets'), 'address'));
        $cands = [];
        foreach (array_keys($tokens) as $i => $m) {
            $x = $tr['t' . $i];
            if (!$x['ok']) {
                continue;
            }
            $by = [];
            foreach ((array) dig($x['json'], 'data', []) as $t) {
                $a = $t['attributes'];
                if ($a['kind'] === 'buy' && empty($a['is_anomalous'])) {
                    $by[$a['tx_from_address']] = (isset($by[$a['tx_from_address']]) ? $by[$a['tx_from_address']] : 0) + (float) num($a['volume_in_usd']);
                }
            }
            arsort($by);
            foreach (array_slice($by, 0, 4, true) as $w => $v) {
                if (!isset($known[$w]) && !isset($cands[$w])) {
                    $cands[$w] = ['via' => $tokens[$m], 'mint' => $m, 'bought' => $v];
                }
            }
        }
        $cands = array_slice($cands, 0, 12, true);
        $ctx->end($s, 'ok', count($cands) . ' new wallets to vet from ' . count($tokens) . ' trending tokens');

        $s = $ctx->begin('fetch', 'Vetting each wallet with CoinGecko wallet PnL');
        $specs = [];
        foreach (array_keys($cands) as $i => $w) {
            $specs['w' . $i] = CoinGecko::sWalletPnl($w);
        }
        $pr = $specs ? $ctx->cg->batch($specs) : [];
        $f = [];
        $rows = [];
        $kept = 0;
        foreach (array_keys($cands) as $i => $w) {
            $x = $pr['w' . $i];
            if (!$x['ok']) {
                continue;
            }
            $at = dig($x['json'], 'data.attributes', []);
            $realized = (float) num($at['total_realized_pnl_usd']);
            $nTok = (int) $at['total_tokens'];
            $closed = 0;
            $won = 0;
            foreach ((array) dig($at, 'token_stats', []) as $ts) {
                if ((int) $ts['total_sell_count'] > 0 && $ts['realized_pnl_usd'] !== null && $ts['address'] !== Solana::WSOL) {
                    $closed++;
                    $won += (float) $ts['realized_pnl_usd'] > 0 ? 1 : 0;
                }
            }
            $win = $closed ? round(100 * $won / $closed, 1) : null;
            $label = short_addr($w);
            $e = [
                'pnl' => $L->add($x['call'], $label . ' realized PnL', round($realized, 2), 'usd_c', 'data.attributes.total_realized_pnl_usd'),
                'tok' => $L->add($x['call'], $label . ' tokens traded', $nTok, 'count', 'data.attributes.total_tokens'),
                'win' => $win !== null ? $L->derive($label . ' share of closed tokens in profit', $win, 'pct_abs', 'Tokens with sells and a positive realized PnL, divided by tokens with sells (SOL excluded)', [], ['call' => $x['call'], 'path' => 'data.attributes.token_stats[*].realized_pnl_usd']) : null,
            ];
            $ok = $realized >= $R['min_realized'] && $realized <= $R['max_realized'] && $nTok >= $R['min_tokens'] && $nTok <= $R['max_tokens'] && $win !== null && $win >= $R['min_win'];
            $cands[$w]['e'] = $e;
            $cands[$w]['ok'] = $ok;
            if ($ok) {
                $kept++;
                Db::exec('INSERT OR REPLACE INTO smart_wallets (address, realized, unrealized, tokens, win_rate, found_at, found_via, found_run, last_checked, snapshot, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, 1)', [$w, $realized, (float) num($at['total_unrealized_pnl_usd']), $nTok, $win, time(), $cands[$w]['via'], null]);
            }
            $rows[] = [['addr' => $w], $cands[$w]['via'], ['e' => $e['pnl']], $e['win'] ? ['e' => $e['win']] : 'n/a', ['e' => $e['tok']], $ok ? ['badge' => 'pass', 't' => 'Following'] : ['badge' => 'unknown', 't' => 'Not followed']];
        }
        $f['vetted'] = $L->derive('Wallets vetted', count($rows), 'count', 'Largest buyers of trending tokens checked with wallet PnL', []);
        $f['kept'] = $L->derive('Wallets added to the follow list', $kept, 'count', 'Wallets meeting the realized PnL, trade count and win share rules', []);
        $f['following'] = $L->derive('Wallets followed in total', (int) Db::one('SELECT COUNT(*) AS n FROM smart_wallets WHERE active = 1')['n'], 'count', 'Active rows in the follow list', []);
        $ctx->end($s, 'ok', $kept . ' of ' . count($rows) . ' wallets pass');
        $data = ['cands' => $cands, 'rules' => $R, 'tables' => [[
            'title' => 'Wallets vetted', 'sub' => 'Each wallet\'s record across all Solana tokens it traded, from CoinGecko wallet PnL.',
            'cols' => ['Wallet', 'Found buying', ['t' => 'Realized PnL', 'num' => true], ['t' => 'Closed in profit', 'num' => true], ['t' => 'Tokens', 'num' => true, 'hide' => true], 'Status'],
            'rows' => $rows,
        ]]];
        return ['ok' => true, 'subject' => ['name' => 'Smart money', 'symbol' => 'SMART', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $R = $T['data']['rules'];
        $good = [];
        foreach ($T['data']['cands'] as $w => $c) {
            if (!empty($c['ok'])) {
                $good[] = '- ' . short_addr($w) . ', found buying ' . Token::stripNums((string) $c['via']) . ': realized PnL ' . $L->t($c['e']['pnl']) . ', ' . $L->t($c['e']['win']) . ' of closed tokens in profit across ' . $L->t($c['e']['tok']) . ' tokens.';
            }
        }
        $sum = 'Proofhound vetted ' . $L->t($f['vetted']) . ' of the largest recent buyers of trending Solana tokens and added ' . $L->t($f['kept']) . ' to its follow list, now ' . $L->t($f['following']) . ' wallets. A wallet qualifies with ⟦' . Format::usd($R['min_realized'], true) . '⟧ to ⟦' . Format::usd($R['max_realized'], true) . '⟧ of realized profit (more usually means a market maker) and ⟦' . $R['min_win'] . '%⟧ of closed tokens in profit.';
        $sections = [];
        if ($good) {
            $sections[] = ['title' => 'Added to the follow list', 'md' => implode("\n", $good)];
        }
        $sections[] = ['title' => 'How following works', 'md' => "- Every hour the agent re-reads these wallets' balances from CoinGecko. A new position worth at least ⟦" . Format::usd($R['min_signal'], true) . "⟧ becomes a signal.\n- Signals are candidates for the trading agent, which still runs full due diligence and its entry rules before buying. Past profit does not make a wallet right about the next token."];
        return ['summary' => $sum, 'sections' => $sections];
    }

    // Follow: diff balances against the last snapshot.
    public static function follow(int $max = 10): array
    {
        $R = self::rules();
        $cg = new CoinGecko(null);
        $ws = Db::all('SELECT * FROM smart_wallets WHERE active = 1 ORDER BY COALESCE(last_checked, 0) LIMIT ' . (int) $max);
        $signals = 0;
        foreach ($ws as $w) {
            $r = $cg->get(['path' => '/onchain/wallets/' . $w['address'] . '/balances', 'params' => ['networks' => 'solana', 'per_page' => 50], 'ttl' => 300, 'label' => 'Smart wallet balances', 'docs' => 'wallet-token-balances', 'record' => false]);
            if (!$r['ok']) {
                continue;
            }
            $snap = [];
            $meta = [];
            foreach ((array) dig($r['json'], 'data.attributes.balances', []) as $b) {
                $v = (float) num($b['value_usd']);
                if ($v >= 100 && $b['address'] && !in_array($b['address'], [Solana::WSOL, Solana::USDC, Solana::USDT], true)) {
                    $snap[$b['address']] = round($v, 2);
                    $meta[$b['address']] = $b;
                }
            }
            $prev = $w['snapshot'] !== null ? (array) json_decode($w['snapshot'], true) : null;
            if ($prev !== null) {
                foreach ($snap as $m => $v) {
                    if (!isset($prev[$m]) && $v >= $R['min_signal']) {
                        $b = $meta[$m];
                        Db::exec('INSERT INTO smart_signals (at, wallet, mint, symbol, name, image, value_usd, price) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [time(), $w['address'], $m, $b['symbol'], $b['name'], isset($b['image_url']) ? $b['image_url'] : null, $v, num($b['price_usd'])]);
                        $signals++;
                        $n = (int) Db::one('SELECT COUNT(DISTINCT wallet) AS n FROM smart_signals WHERE mint = ? AND at > ?', [$m, time() - 6 * 3600])['n'];
                        if ($n === 2) {
                            Notify::send('Proofhound: two smart wallets bought ' . strtoupper((string) $b['symbol']), 'Two followed wallets opened positions in ' . $b['name'] . ' within 6 hours. The trading agent will screen it like any other candidate.', Agent::publicUrl('/smart'));
                        }
                    }
                }
            }
            Db::exec('UPDATE smart_wallets SET snapshot = ?, last_checked = ? WHERE address = ?', [json_enc($snap), time(), $w['address']]);
        }
        return ['checked' => count($ws), 'signals' => $signals];
    }

    public static function cycle(): array
    {
        $out = [];
        $active = (int) Db::one('SELECT COUNT(*) AS n FROM smart_wallets WHERE active = 1')['n'];
        $last = (int) Db::kvGet('last_smart_discovery', 0);
        if ($active < (int) env('SMART_TARGET_WALLETS', 15) && $last < time() - 6 * 3600 || $last < time() - 24 * 3600) {
            Db::kvSet('last_smart_discovery', time());
            $res = Agent::run('smart money discovery', null, ['kind' => 'smart', 'source' => 'cron', 'no_llm' => true]);
            $out['discovery'] = $res['ok'] ? $res['id'] : (isset($res['error']) ? $res['error'] : 'failed');
            if ($res['ok']) {
                Db::exec('UPDATE smart_wallets SET found_run = ? WHERE found_run IS NULL', [$res['id']]);
            }
        }
        $out['follow'] = self::follow();
        return $out;
    }
}
