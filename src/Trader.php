<?php
namespace Proofhound;

use Proofhound\Skills\Trade;

// The trading agent. Every cycle it re-prices open positions and applies the
// exit rules, then screens candidates (trending pools, scout keeps, smart-money
// buys, hot narratives) and runs a full buy decision on the best ones.
//
// Paper mode (default): fills are Jupiter's real quotes, no transaction is sent.
// Live mode: the agent signs Jupiter swaps with its own trading key on Solana
// mainnet, with hard caps per trade and per day and a kill switch. Live mode
// needs TRADER_MODE=live, TRADER_SECRET and TRADER_LIVE_CONFIRM=I_UNDERSTAND.
class Trader
{
    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS trader_positions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mint TEXT, symbol TEXT, image TEXT, decimals INTEGER,
            status TEXT, mode TEXT, candidate TEXT,
            entry_run TEXT, exit_run TEXT, entry_at INTEGER, exit_at INTEGER,
            sol_in REAL, tokens REAL, tokens_raw TEXT,
            entry_price REAL, entry_liq REAL, peak_price REAL, last_price REAL, last_at INTEGER,
            exit_sol REAL, exit_price REAL, exit_reason TEXT,
            entry_sig TEXT, exit_sig TEXT
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS trader_pos_status ON trader_positions(status)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS trader_equity (t INTEGER PRIMARY KEY, sol REAL, usd REAL, sol_price REAL, cash REAL, open INTEGER)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS trader_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER, mint TEXT, symbol TEXT, action TEXT, run_id TEXT, note TEXT, candidate TEXT)');
        // Two books: 'rules' (the rule-based trader) and 'ai' (the language-model trader, always paper).
        foreach (["ALTER TABLE trader_positions ADD COLUMN book TEXT DEFAULT 'rules'", 'ALTER TABLE trader_positions ADD COLUMN thesis TEXT', "ALTER TABLE trader_log ADD COLUMN book TEXT DEFAULT 'rules'", 'ALTER TABLE trader_equity ADD COLUMN ai_sol REAL', 'ALTER TABLE trader_equity ADD COLUMN ai_usd REAL', 'ALTER TABLE trader_positions ADD COLUMN ai_run TEXT'] as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\Throwable $e) {
                // the column exists already
            }
        }
    }

    public static function cashKey(string $book): string
    {
        return $book === 'ai' ? 'trader_cash_ai' : 'trader_cash';
    }

    public static function enabled(): bool
    {
        return env('TRADER_ENABLED', '1') !== '0' && !is_file(PH_DATA . '/trader.stop');
    }

    public static function mode(): string
    {
        return env('TRADER_MODE') === 'live' && env('TRADER_LIVE_CONFIRM') === 'I_UNDERSTAND' && self::keypair() ? 'live' : 'paper';
    }

    public static function keypair()
    {
        $secret = Solana::parseSecret(env('TRADER_SECRET'));
        if (!$secret || strlen($secret) !== 64) {
            return null;
        }
        return ['secret' => $secret, 'pubkey' => b58_encode(substr($secret, 32, 32))];
    }

    public static function size(): float
    {
        $s = (float) env('TRADER_SIZE_SOL', 1);
        if (self::mode() === 'live') {
            $s = min($s, (float) env('TRADER_MAX_SOL_PER_TRADE', 0.05));
        }
        return max(0.001, $s);
    }

    public static function bankroll(): float
    {
        return (float) env('TRADER_BANKROLL_SOL', 10);
    }

    // Cash: paper cash is tracked here; live cash is the trading wallet's SOL minus a fee reserve.
    public static function cash(string $book = 'rules'): float
    {
        if ($book === 'rules' && self::mode() === 'live') {
            $kp = self::keypair();
            $r = (new Solana(null))->rpc('getBalance', [$kp['pubkey'], ['commitment' => 'confirmed']]);
            $bal = $r['ok'] ? (float) dig($r['result'], 'value', 0) / 1e9 : 0.0;
            $spent = (float) Db::one("SELECT COALESCE(SUM(sol_in), 0) AS s FROM trader_positions WHERE mode = 'live' AND entry_at > ?", [time() - 86400])['s'];
            $daily = (float) env('TRADER_DAILY_MAX_SOL', 0.25) - $spent;
            return max(0.0, min($bal - 0.02, $daily));
        }
        $c = Db::kvGet(self::cashKey($book));
        if ($c === null) {
            Db::kvSet(self::cashKey($book), self::bankroll());
            Db::kvSet($book === 'ai' ? 'trader_start_ai' : 'trader_start', time());
            return self::bankroll();
        }
        return (float) $c;
    }

    public static function state(string $book = 'rules'): array
    {
        $open = (int) Db::one("SELECT COUNT(*) AS n FROM trader_positions WHERE status = 'open' AND COALESCE(book, 'rules') = ?", [$book])['n'];
        return ['book' => $book, 'mode' => $book === 'ai' ? 'paper' : self::mode(), 'cash' => round(self::cash($book), 6), 'open' => $open, 'size' => $book === 'ai' ? max(0.05, (float) env('AI_TRADER_SIZE_SOL', 1)) : self::size(), 'at' => iso_time()];
    }

    // ---------- Fills ----------

    // Paper: the Jupiter quote is the fill. Live: sign and send Jupiter's swap, then read the real fill from the chain.
    public static function fillBuy(Ctx $ctx, string $mint, float $size, int $dec, $quote, bool $paper = false): array
    {
        $L = $ctx->L;
        $live = self::mode() === 'live' && !$paper;
        $s = $ctx->begin('execute', $live ? 'Sending the buy to Solana mainnet' : 'Recording the paper fill at the Jupiter quote');
        if (!$quote) {
            $lam = number_format(floor($size * 1e9), 0, '.', '');
            $q = $ctx->jup->quotes(['buy' => ['in' => Solana::WSOL, 'out' => $mint, 'amount' => $lam, 'label' => 'Jupiter quote: the fill']]);
            if (!$q['buy']['ok']) {
                $ctx->end($s, 'error', 'No route: ' . $q['buy']['error']);
                return ['ok' => false, 'error' => 'Jupiter returned no route (' . $q['buy']['error'] . ').'];
            }
            $quote = $q['buy']['json'];
            $qc = $q['buy']['call'];
        } else {
            $qc = null;
            foreach ($L->calls() as $c) {
                if ($c['source'] === 'jupiter' && $c['label'] === 'Jupiter quote: the order') {
                    $qc = $c['id'];
                }
            }
            if (!$qc) {
                foreach ($L->calls() as $c) {
                    if ($c['source'] === 'jupiter' && $c['label'] === 'Jupiter quote: buy with 1 SOL') {
                        $qc = $c['id'];
                    }
                }
            }
        }
        if (!$live) {
            $tokens = (float) $quote['outAmount'] / pow(10, $dec);
            $ctx->end($s, 'ok', 'Paper fill: ' . Format::amount($tokens) . ' tokens');
            return ['ok' => true, 'tokens' => $tokens, 'tokens_raw' => (string) $quote['outAmount'], 'sol' => $size, 'signature' => null,
                'e_tokens' => $L->add($qc, 'Tokens received (paper fill at the quote)', $tokens, 'amount', 'outAmount'),
                'e_sol' => $L->add($qc, 'SOL spent', $size, 'sol', 'inAmount')];
        }
        $kp = self::keypair();
        $res = self::swapLive($quote, $kp);
        if (!$res['ok']) {
            $ctx->end($s, 'error', $res['error']);
            return $res;
        }
        $tx = self::readFill($ctx, $res['signature'], $kp['pubkey'], $mint, 'Buy transaction');
        if (!$tx['ok']) {
            $ctx->end($s, 'warn', 'Sent ' . short_addr($res['signature'], 6, 6) . ' but the fill could not be read yet');
            return ['ok' => false, 'error' => 'The buy was sent (' . $res['signature'] . ') but its fill could not be read. Check the trading wallet.'];
        }
        $ctx->end($s, 'ok', 'Confirmed ' . short_addr($res['signature'], 6, 6));
        return ['ok' => true, 'tokens' => $tx['token_delta'], 'tokens_raw' => $tx['token_raw_delta'], 'sol' => -$tx['sol_delta'], 'signature' => $res['signature'],
            'e_tokens' => $L->add($tx['call'], 'Tokens received (onchain)', $tx['token_delta'], 'amount', 'meta.postTokenBalances - meta.preTokenBalances'),
            'e_sol' => $L->add($tx['call'], 'SOL spent including fees (onchain)', round(-$tx['sol_delta'], 6), 'sol', 'meta.preBalances[0] - meta.postBalances[0]')];
    }

    public static function fillSell(Ctx $ctx, array $pos): array
    {
        $L = $ctx->L;
        $live = $pos['mode'] === 'live';
        $s = $ctx->begin('execute', $live ? 'Sending the sale to Solana mainnet' : 'Recording the paper sale at the Jupiter quote');
        $raw = (string) $pos['tokens_raw'];
        if ($live) {
            $kp = self::keypair();
            if (!$kp) {
                $ctx->end($s, 'error', 'No trading key');
                return ['ok' => false, 'error' => 'The trading key is not configured.'];
            }
            $b = (new Solana(null))->rpc('getTokenAccountsByOwner', [$kp['pubkey'], ['mint' => $pos['mint']], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']]);
            $sum = '0';
            foreach ((array) dig($b, 'result.value', []) as $a) {
                $sum = (string) ((int) $sum + (int) dig($a, 'account.data.parsed.info.tokenAmount.amount', 0));
            }
            if ($sum !== '0') {
                $raw = $sum;
            }
        }
        $q = $ctx->jup->quotes(['sell' => ['in' => $pos['mint'], 'out' => Solana::WSOL, 'amount' => $raw, 'slippage' => 300, 'label' => 'Jupiter quote: selling the position']]);
        if (!$q['sell']['ok']) {
            $ctx->end($s, 'error', 'No route: ' . $q['sell']['error']);
            return ['ok' => false, 'error' => 'Jupiter returned no route to sell (' . $q['sell']['error'] . ').'];
        }
        $quote = $q['sell']['json'];
        if (!$live) {
            $sol = (float) $quote['outAmount'] / 1e9;
            $ctx->end($s, 'ok', 'Paper sale: ' . number_format($sol, 4) . ' SOL');
            return ['ok' => true, 'sol' => $sol, 'signature' => null, 'e_sol' => $L->add($q['sell']['call'], 'SOL received (paper fill at the quote)', round($sol, 6), 'sol', 'outAmount')];
        }
        $res = self::swapLive($quote, $kp);
        if (!$res['ok']) {
            $ctx->end($s, 'error', $res['error']);
            return $res;
        }
        $tx = self::readFill($ctx, $res['signature'], $kp['pubkey'], $pos['mint'], 'Sale transaction');
        if (!$tx['ok']) {
            $ctx->end($s, 'warn', 'Sent but not read yet');
            return ['ok' => false, 'error' => 'The sale was sent (' . $res['signature'] . ') but its fill could not be read.'];
        }
        $ctx->end($s, 'ok', 'Confirmed ' . short_addr($res['signature'], 6, 6));
        return ['ok' => true, 'sol' => $tx['sol_delta'], 'signature' => $res['signature'], 'e_sol' => $L->add($tx['call'], 'SOL received after fees (onchain)', round($tx['sol_delta'], 6), 'sol', 'meta.postBalances[0] - meta.preBalances[0]')];
    }

    // Signs Jupiter's versioned transaction as the fee payer, simulates it, sends it and waits for confirmation.
    public static function swapLive(array $quote, array $kp): array
    {
        $js = Jupiter::swapTx($quote, $kp['pubkey']);
        if (!$js['ok']) {
            return ['ok' => false, 'error' => 'Jupiter could not build the swap (' . $js['error'] . ').'];
        }
        $signed = self::signVersioned($js['tx'], $kp['secret']);
        $sol = new Solana(null);
        $sim = $sol->rpc('simulateTransaction', [$signed, ['encoding' => 'base64', 'sigVerify' => true, 'commitment' => 'processed']]);
        if (!$sim['ok'] || dig($sim['result'], 'value.err') !== null) {
            return ['ok' => false, 'error' => 'Simulation failed, nothing was sent: ' . json_encode($sim['ok'] ? dig($sim['result'], 'value.err') : $sim['error'])];
        }
        $send = $sol->rpc('sendTransaction', [$signed, ['encoding' => 'base64', 'skipPreflight' => true, 'maxRetries' => 3]]);
        if (!$send['ok']) {
            return ['ok' => false, 'error' => 'Send failed: ' . $send['error']];
        }
        $sig = (string) $send['result'];
        for ($i = 0; $i < 20; $i++) {
            usleep(1500000);
            $st = $sol->rpc('getSignatureStatuses', [[$sig], ['searchTransactionHistory' => false]]);
            $v = $st['ok'] ? dig($st['result'], 'value.0') : null;
            if ($v && in_array($v['confirmationStatus'], ['confirmed', 'finalized'], true)) {
                return $v['err'] === null ? ['ok' => true, 'signature' => $sig] : ['ok' => false, 'error' => 'The transaction failed on chain: ' . json_encode($v['err']), 'signature' => $sig];
            }
        }
        return ['ok' => false, 'error' => 'Not confirmed within 30 seconds: ' . $sig, 'signature' => $sig];
    }

    public static function signVersioned(string $txB64, string $secret): string
    {
        $raw = base64_decode($txB64);
        $n = ord($raw[0]);
        $msg = substr($raw, 1 + 64 * $n);
        $sig = sodium_crypto_sign_detached($msg, $secret);
        return base64_encode(chr($n) . $sig . substr($raw, 1 + 64, 64 * ($n - 1)) . $msg);
    }

    private static function readFill(Ctx $ctx, string $sig, string $owner, string $mint, string $label): array
    {
        for ($i = 0; $i < 6; $i++) {
            $t = $ctx->sol->rpc('getTransaction', [$sig, ['encoding' => 'jsonParsed', 'maxSupportedTransactionVersion' => 1, 'commitment' => 'confirmed']], $label);
            if ($t['ok'] && $t['result']) {
                $res = $t['result'];
                $tok = 0.0;
                $tokRaw = 0;
                foreach (['preTokenBalances' => -1, 'postTokenBalances' => 1] as $k => $sgn) {
                    foreach ((array) dig($res, 'meta.' . $k, []) as $b) {
                        if (($b['mint'] ?? '') === $mint && ($b['owner'] ?? '') === $owner) {
                            $tok += $sgn * (float) dig($b, 'uiTokenAmount.uiAmountString', 0);
                            $tokRaw += $sgn * (int) dig($b, 'uiTokenAmount.amount', 0);
                        }
                    }
                }
                $solDelta = ((float) dig($res, 'meta.postBalances.0', 0) - (float) dig($res, 'meta.preBalances.0', 0)) / 1e9;
                return ['ok' => true, 'call' => $t['call'], 'token_delta' => $tok, 'token_raw_delta' => (string) $tokRaw, 'sol_delta' => $solDelta];
            }
            usleep(1500000);
        }
        return ['ok' => false];
    }

    // ---------- The cycle ----------

    public static function cycle(): array
    {
        if (!self::enabled()) {
            return ['skipped' => 'disabled'];
        }
        $out = ['sold' => [], 'bought' => [], 'skipped' => [], 'marked' => 0];
        $open = Db::all("SELECT * FROM trader_positions WHERE status = 'open'");
        $px = self::prices(array_column($open, 'mint'));
        $now = time();
        $R = Trade::rules();
        foreach ($open as $pos) {
            $p = isset($px[$pos['mint']]) ? $px[$pos['mint']]['p'] : null;
            if ($p === null) {
                continue;
            }
            $peak = max((float) $pos['peak_price'], $p);
            Db::exec('UPDATE trader_positions SET last_price = ?, last_at = ?, peak_price = ? WHERE id = ?', [$p, $now, $peak, $pos['id']]);
            $pos['peak_price'] = $peak;
            $out['marked']++;
            $e = (float) $pos['entry_price'];
            $mv = $e > 0 ? ($p / $e - 1) * 100 : 0;
            $fromPeak = $peak > 0 ? ($p / $peak - 1) * 100 : 0;
            $liq = $px[$pos['mint']]['l'];
            $riskRep = Db::one("SELECT id, risk_level, risk_score FROM runs WHERE mint = ? AND kind IN ('token', 'trade') AND risk_level IN ('High', 'Critical') AND created_at > ? ORDER BY created_at DESC LIMIT 1", [$pos['mint'], (int) $pos['entry_at']]);
            $exit = $mv <= -$R['stop_loss'] || $mv >= $R['take_profit']
                || (($peak / max($e, 1e-18) - 1) * 100 >= $R['trail_arm'] && $fromPeak <= -$R['trail'])
                || $now - (int) $pos['entry_at'] >= $R['max_hold_h'] * 3600
                || ($liq !== null && (float) $pos['entry_liq'] > 0 && ($liq / (float) $pos['entry_liq'] - 1) * 100 <= -$R['liq_exit'])
                || $riskRep;
            if ($exit) {
                $res = self::sell($pos, $riskRep ?: null, false);
                $out['sold'][] = $res;
            }
        }
        // Entries for the rule-based book. The AI book decides its own entries (AiTrade); exits above apply to both.
        $st = self::state('rules');
        if ($st['open'] < $R['max_open'] && $st['cash'] >= $st['size']) {
            $cands = self::candidates();
            $out['screened'] = $cands['screened'];
            $tries = 0;
            foreach ($cands['list'] as $c) {
                if ($tries >= (int) env('TRADER_DECISIONS_PER_CYCLE', 2)) {
                    break;
                }
                $tries++;
                $res = self::buy($c['mint'], $c['source']);
                if ($res['ok'] && $res['decision'] === 'BUY') {
                    $out['bought'][] = $res;
                    $st = self::state('rules');
                    if ($st['open'] >= $R['max_open'] || $st['cash'] < $st['size']) {
                        break;
                    }
                } else {
                    $out['skipped'][] = $res;
                }
            }
        }
        self::snapshot();
        Db::kvSet('trader_last', $now);
        return $out;
    }

    public static function buy(string $mint, string $candidate = 'manual', string $book = 'rules', $size = null, $thesis = null, $aiRun = null): array
    {
        $st = self::state($book);
        $size = $size ? (float) min((float) $size, $st['size']) : $st['size'];
        $res = Agent::run('trade buy ' . $mint, null, ['kind' => 'trade', 'action' => 'buy', 'mint' => $mint, 'state' => $st, 'size' => $size, 'candidate' => $candidate, 'book' => $book, 'thesis' => $thesis, 'ai_run' => $aiRun, 'source' => 'trader', 'no_llm' => true]);
        if (!$res['ok']) {
            Db::exec('INSERT INTO trader_log (at, mint, symbol, action, run_id, note, candidate, book) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [time(), $mint, null, 'error', null, mb_substr((string) $res['error'], 0, 200), $candidate, $book]);
            return ['ok' => false, 'mint' => $mint, 'error' => $res['error']];
        }
        $rep = $res['report'];
        $d = $rep['data'];
        $sym = (string) $rep['subject']['symbol'];
        if ($d['decision'] === 'BUY' && !empty($d['fill'])) {
            $fl = $d['fill'];
            Db::exec('INSERT INTO trader_positions (mint, symbol, image, decimals, status, mode, candidate, entry_run, entry_at, sol_in, tokens, tokens_raw, entry_price, entry_liq, peak_price, last_price, last_at, entry_sig, book, thesis, ai_run) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $mint, $sym, $rep['subject']['image'], (int) $fl['decimals'], 'open', $d['mode'], $candidate, $rep['id'], time(), $fl['sol'], $fl['tokens'], $fl['tokens_raw'], $fl['entry'], $fl['liq'], $fl['entry'], $fl['entry'], time(), $fl['signature'], $book, $thesis, $aiRun,
            ]);
            if ($d['mode'] !== 'live') {
                Db::kvSet(self::cashKey($book), round(self::cash($book) - $fl['sol'], 9));
            }
            Notify::send('Proofhound ' . ($book === 'ai' ? 'AI robot' : 'rule robot') . ' bought ' . strtoupper($sym), Markdown::plain($rep['summary']), Agent::publicUrl('/r/' . $rep['id']));
        }
        $why = [];
        foreach ($rep['checks'] as $c) {
            if ($c['status'] === 'fail') {
                $why[] = $c['label'];
            }
        }
        Db::exec('INSERT INTO trader_log (at, mint, symbol, action, run_id, note, candidate, book) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [time(), $mint, $sym, strtolower($d['decision']), $rep['id'], $why ? 'Failed: ' . implode(', ', $why) : 'All entry rules passed', $candidate, $book]);
        return ['ok' => true, 'mint' => $mint, 'symbol' => $sym, 'decision' => $d['decision'], 'id' => $rep['id'], 'failed' => $why];
    }

    public static function sell(array $pos, $riskRep = null, bool $manual = false, $aiExit = null, $aiRun = null): array
    {
        $book = isset($pos['book']) && $pos['book'] ? $pos['book'] : 'rules';
        $res = Agent::run('trade sell ' . $pos['mint'], null, ['kind' => 'trade', 'action' => 'sell', 'position' => $pos, 'risk_report' => $riskRep, 'manual' => $manual, 'ai_exit' => $aiExit, 'ai_run' => $aiRun, 'book' => $book, 'source' => 'trader', 'no_llm' => true]);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $rep = $res['report'];
        $d = $rep['data'];
        if ($d['decision'] === 'SELL' && !empty($d['fill'])) {
            Db::exec("UPDATE trader_positions SET status = 'closed', exit_run = ?, exit_at = ?, exit_sol = ?, exit_price = ?, exit_reason = ?, exit_sig = ? WHERE id = ?", [$rep['id'], time(), $d['fill']['sol'], $d['fill']['price'], implode(', ', $d['exit_rules']), $d['fill']['signature'], $pos['id']]);
            if ($pos['mode'] !== 'live') {
                Db::kvSet(self::cashKey($book), round(self::cash($book) + $d['fill']['sol'], 9));
            }
            Notify::send('Proofhound ' . ($book === 'ai' ? 'AI robot' : 'rule robot') . ' sold ' . strtoupper((string) $pos['symbol']), Markdown::plain($rep['summary']), Agent::publicUrl('/r/' . $rep['id']));
        }
        Db::exec('INSERT INTO trader_log (at, mint, symbol, action, run_id, note, candidate, book) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [time(), $pos['mint'], $pos['symbol'], strtolower($d['decision']), $rep['id'], implode(', ', $d['exit_rules']) ?: 'No exit rule fired', $pos['candidate'], $book]);
        return ['ok' => true, 'decision' => $d['decision'], 'id' => $rep['id'], 'symbol' => $pos['symbol']];
    }

    // Current price and liquidity for a set of mints, from CoinGecko's onchain simple price.
    public static function prices(array $mints): array
    {
        $out = [];
        $mints = array_values(array_unique(array_filter($mints)));
        if (!$mints) {
            return $out;
        }
        $cg = new CoinGecko(null);
        foreach (array_chunk($mints, 30) as $chunk) {
            $r = $cg->get(['path' => '/onchain/simple/networks/solana/token_price/' . implode(',', $chunk), 'params' => ['include_total_reserve_in_usd' => 'true'], 'ttl' => 30, 'label' => 'Trader marks', 'docs' => 'onchain-simple-price', 'record' => false]);
            if (!$r['ok']) {
                continue;
            }
            foreach ($chunk as $m) {
                $out[$m] = ['p' => num(dig($r['json'], 'data.attributes.token_prices.' . $m)), 'l' => num(dig($r['json'], 'data.attributes.total_reserve_in_usd.' . $m))];
            }
        }
        return $out;
    }

    // Candidates from every part of the agent, pre-screened in one CoinGecko call per 30 mints.
    public static function candidates($ctx = null, string $book = 'rules'): array
    {
        $R = Trade::rules();
        $src = [];
        $cg = $ctx ? $ctx->cg : new CoinGecko(null);
        $tr = $cg->get(CoinGecko::sTrendingPools('6h'));
        if ($tr['ok']) {
            foreach (array_slice((array) dig($tr['json'], 'data', []), 0, 15) as $p) {
                $bid = (string) dig($p, 'relationships.base_token.data.id');
                if (strpos($bid, 'solana_') === 0) {
                    $src[substr($bid, 7)] = 'trending';
                }
            }
        }
        foreach (Db::all("SELECT mint FROM scout_seen WHERE verdict = 'keep' AND first_seen > ? ORDER BY first_seen DESC LIMIT 10", [time() - 6 * 3600]) as $r) {
            $src[$r['mint']] = isset($src[$r['mint']]) ? $src[$r['mint']] : 'scout';
        }
        try {
            foreach (Db::all('SELECT mint FROM smart_signals WHERE at > ? ORDER BY at DESC LIMIT 10', [time() - 6 * 3600]) as $r) {
                $src[$r['mint']] = 'smart money';
            }
        } catch (\Throwable $e) {
        }
        foreach ((array) json_decode((string) Db::kvGet('narrative_leaders', '[]'), true) as $m) {
            if (is_sol_address($m) && !isset($src[$m])) {
                $src[$m] = 'narrative';
            }
        }
        $skip = [Solana::WSOL, Solana::USDC, Solana::USDT];
        foreach (Db::all("SELECT mint FROM trader_positions WHERE (status = 'open' OR exit_at > ?) AND COALESCE(book, 'rules') = ?", [time() - 12 * 3600, $book]) as $r) {
            $skip[] = $r['mint'];
        }
        foreach (Db::all("SELECT mint FROM trader_log WHERE at > ? AND action IN ('skip', 'error') AND COALESCE(book, 'rules') = ?", [time() - 6 * 3600, $book]) as $r) {
            $skip[] = $r['mint'];
        }
        foreach ($skip as $m) {
            unset($src[$m]);
        }
        $list = [];
        $screened = count($src);
        foreach (array_chunk(array_keys($src), 30) as $chunk) {
            $r = $cg->get(['path' => '/onchain/networks/solana/tokens/multi/' . implode(',', $chunk), 'params' => ['include' => 'top_pools'], 'ttl' => 60, 'label' => 'Trader pre-screen', 'docs' => 'tokens-data-contract-addresses', 'record' => (bool) $ctx]);
            if (!$r['ok']) {
                continue;
            }
            $pools = [];
            foreach ((array) dig($r['json'], 'included', []) as $inc) {
                if (($inc['type'] ?? '') === 'pool') {
                    $pools[$inc['id']] = $inc['attributes'];
                }
            }
            foreach ((array) dig($r['json'], 'data', []) as $t) {
                $a = $t['attributes'];
                $pid = (string) dig($t, 'relationships.top_pools.data.0.id');
                $pa = isset($pools[$pid]) ? $pools[$pid] : null;
                if (!$pa) {
                    continue;
                }
                $liq = (float) num($a['total_reserve_in_usd']);
                $vol = (float) num(dig($a, 'volume_usd.h24'));
                $c1 = num(dig($pa, 'price_change_percentage.h1'));
                $c24 = num(dig($pa, 'price_change_percentage.h24'));
                $age = !empty($pa['pool_created_at']) ? (time() - strtotime($pa['pool_created_at'])) / 3600 : 0;
                if ($liq < $R['min_liq'] || $vol < $R['min_vol'] || $c1 === null || $c1 <= 0 || $c24 === null || $c24 < $R['min_chg24'] || $c24 > $R['max_chg24'] || $age < $R['min_age_h']) {
                    continue;
                }
                $list[] = ['mint' => $a['address'], 'symbol' => $a['symbol'], 'source' => $src[$a['address']], 'score' => $vol / max($liq, 1) + $c24 / 50, 'liq' => $liq, 'vol' => $vol, 'c1' => $c1, 'c24' => $c24, 'age' => $age, 'call' => $r['call']];
            }
        }
        usort($list, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        return ['screened' => $screened, 'list' => $list];
    }

    public static function snapshot(): void
    {
        $open = Db::all("SELECT mint, tokens, last_price, book FROM trader_positions WHERE status = 'open'");
        $cg = new CoinGecko(null);
        $sp = $cg->get(['path' => '/simple/price', 'params' => ['ids' => 'solana', 'vs_currencies' => 'usd'], 'ttl' => 60, 'label' => 'SOL price', 'record' => false]);
        $solUsd = $sp['ok'] ? (float) dig($sp['json'], 'solana.usd', 0) : 0.0;
        if ($solUsd <= 0) {
            return;
        }
        $cash = self::mode() === 'live' ? self::cash() : (float) Db::kvGet('trader_cash', self::bankroll());
        $cashAi = (float) Db::kvGet('trader_cash_ai', self::bankroll());
        $pv = 0.0;
        $pvAi = 0.0;
        $n = 0;
        foreach ($open as $o) {
            $v = (float) $o['tokens'] * (float) $o['last_price'] / $solUsd;
            if (($o['book'] ?: 'rules') === 'ai') {
                $pvAi += $v;
            } else {
                $pv += $v;
                $n++;
            }
        }
        $eq = $cash + $pv;
        $eqAi = $cashAi + $pvAi;
        Db::exec('INSERT OR REPLACE INTO trader_equity (t, sol, usd, sol_price, cash, open, ai_sol, ai_usd) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [time(), round($eq, 6), round($eq * $solUsd, 2), $solUsd, round($cash, 6), $n, round($eqAi, 6), round($eqAi * $solUsd, 2)]);
    }

    public static function stats(string $book = 'rules'): array
    {
        $closed = Db::all("SELECT * FROM trader_positions WHERE status = 'closed' AND COALESCE(book, 'rules') = ? ORDER BY exit_at DESC", [$book]);
        $open = Db::all("SELECT * FROM trader_positions WHERE status = 'open' AND COALESCE(book, 'rules') = ? ORDER BY entry_at DESC", [$book]);
        $col = $book === 'ai' ? 'ai_sol' : 'sol';
        $ucol = $book === 'ai' ? 'ai_usd' : 'usd';
        $eq = Db::all('SELECT t, ' . $col . ' AS sol, ' . $ucol . ' AS usd, sol_price FROM trader_equity WHERE ' . $col . ' IS NOT NULL ORDER BY t');
        $live = $book === 'rules' && self::mode() === 'live';
        $wins = 0;
        $pnl = 0.0;
        foreach ($closed as $c) {
            $r = (float) $c['exit_sol'] - (float) $c['sol_in'];
            $pnl += $r;
            $wins += $r > 0 ? 1 : 0;
        }
        $start = (int) Db::kvGet($book === 'ai' ? 'trader_start_ai' : 'trader_start', 0);
        $first = $eq ? $eq[0] : null;
        $last = $eq ? $eq[count($eq) - 1] : null;
        return [
            'book' => $book,
            'mode' => $book === 'ai' ? 'paper' : self::mode(),
            'enabled' => self::enabled(),
            'start' => $start ?: ($first ? (int) $first['t'] : null),
            'bankroll' => $live ? null : self::bankroll(),
            'equity' => $last ? (float) $last['sol'] : ($live ? null : self::bankroll()),
            'equity_usd' => $last ? (float) $last['usd'] : null,
            'sol_then' => $first ? (float) $first['sol_price'] : null,
            'sol_now' => $last ? (float) $last['sol_price'] : null,
            'usd_then' => $first ? (float) $first['usd'] : null,
            'series' => array_map(function ($r) {
                return [(int) $r['t'], (float) $r['sol']];
            }, $eq),
            'closed' => $closed,
            'open' => $open,
            'wins' => $wins,
            'realized' => $pnl,
            'cash' => $live ? null : (float) Db::kvGet(self::cashKey($book), self::bankroll()),
            'log' => Db::all("SELECT * FROM trader_log WHERE COALESCE(book, 'rules') = ? ORDER BY at DESC LIMIT 30", [$book]),
            'last' => (int) Db::kvGet($book === 'ai' ? 'last_ai_trader' : 'trader_last', 0),
            'every' => $book === 'ai' ? (int) env('AI_TRADER_INTERVAL_MIN', 60) : (int) env('TRADER_INTERVAL_MIN', 15),
            'rules' => Trade::rules(),
            'size' => self::state($book)['size'],
            'wallet' => $live ? self::keypair()['pubkey'] : null,
        ];
    }
}
