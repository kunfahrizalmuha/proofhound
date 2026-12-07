<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Launch forensics for young tokens, read straight from Solana:
// who deployed the mint, who bought in the first slots (bundles and snipers),
// whether those buyers were freshly made wallets, and what else the deployer's
// wallet holds token accounts for and how those tokens are doing on CoinGecko.
class Launch
{
    const MAX_AGE_H = 336;   // 14 days: older launches are out of reach of a few RPC pages
    const EARLY_SLOTS = 3;   // the launch slot plus the next two
    const METAPLEX = 'metaqbxxUerdq28cj1RbAWkYQm3ybzjb6a8bt518x1s';
    const ATA = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';
    const FIRST_BUYERS = 70;
    const PUMP = '6EF8rrecthR5Dkzon8Nwu78hRvfCKubJ14M5uBEwF6P';

    public static function rules(): array
    {
        return [
            'bundle_fail_pct' => (float) env('LAUNCH_BUNDLE_FAIL_PCT', 20),
            'bundle_warn_pct' => (float) env('LAUNCH_BUNDLE_WARN_PCT', 10),
            'bundle_min_wallets' => (int) env('LAUNCH_BUNDLE_MIN_WALLETS', 4),
            'fresh_warn' => (int) env('LAUNCH_FRESH_WARN', 3),
            'dead_fail' => (int) env('LAUNCH_DEAD_FAIL', 10),
            'dead_warn' => (int) env('LAUNCH_DEAD_WARN', 3),
            'dead_share' => (float) env('LAUNCH_DEAD_SHARE', 60),
            'hold_warn' => (float) env('LAUNCH_DEV_HOLD_WARN', 10),
            'hold_fail' => (float) env('LAUNCH_DEV_HOLD_FAIL', 30),
        ];
    }

    // $known: supply (normalized), decimals. $pages caps the history walk.
    public static function collect(Ctx $ctx, string $mint, array $known, int $pages = 4): array
    {
        $L = $ctx->L;
        $sym = isset($known['symbol']) ? strtoupper((string) $known['symbol']) : '';
        $s = $ctx->begin('launch', 'Finding the launch transaction on Solana');
        $total = null;
        $lastCall = null;
        $createSig = null;
        $createSlot = null;
        // 0. An RPC that can list an address's history oldest first (Helius) gives the launch in one call.
        $r0 = $ctx->sol->rpc('getTransactionsForAddress', [$mint, ['transactionDetails' => 'signatures', 'sortOrder' => 'asc', 'limit' => 5]], 'Mint history, oldest first', 3600);
        if ($r0['ok']) {
            foreach ((array) dig($r0['result'], 'data', []) as $o) {
                if (empty($o['err']) && !empty($o['signature'])) {
                    $createSig = $o['signature'];
                    $createSlot = (int) $o['slot'];
                    $lastCall = $r0['call'];
                    break;
                }
            }
        }
        // 1. The Metaplex metadata account is created with the mint and is rarely touched again,
        //    so its oldest signature is the launch, however busy the token is now.
        if (!$createSig && function_exists('gmp_init')) {
            $meta = \Proofhound\Pda::find(['metadata', b58_decode(self::METAPLEX), b58_decode($mint)], self::METAPLEX)[0];
            $r = $ctx->sol->rpc('getSignaturesForAddress', [$meta, ['limit' => 1000, 'commitment' => 'confirmed']], 'Metadata account history', 3600);
            $list = $r['ok'] ? (array) $r['result'] : [];
            if ($list && count($list) < 1000) {
                $ok = array_values(array_filter($list, function ($x) {
                    return empty($x['err']);
                }));
                if ($ok) {
                    $o = $ok[count($ok) - 1];
                    $createSig = $o['signature'];
                    $createSlot = (int) $o['slot'];
                    $lastCall = $r['call'];
                }
            }
        }
        // 1b. Pump.fun tokens keep their metadata in the mint (Token-2022). Their bonding curve account is
        //     created in the launch transaction and goes quiet at graduation, so its oldest signature is the launch.
        if (!$createSig && function_exists('gmp_init')) {
            try {
                $curve = \Proofhound\Pda::find(['bonding-curve', b58_decode($mint)], self::PUMP)[0];
            } catch (\Throwable $e) {
                $curve = null;
            }
            $before = null;
            for ($p = 0; $curve && $p < 2; $p++) {
                $params = ['limit' => 1000, 'commitment' => 'confirmed'];
                if ($before) {
                    $params['before'] = $before;
                }
                $r = $ctx->sol->rpc('getSignaturesForAddress', [$curve, $params], 'Pump.fun bonding curve history, page ' . ($p + 1), 3600);
                $page = $r['ok'] ? (array) $r['result'] : [];
                if (!$page) {
                    break;
                }
                $before = $page[count($page) - 1]['signature'];
                if (count($page) < 1000) {
                    $ok = array_values(array_filter($page, function ($x) {
                        return empty($x['err']);
                    }));
                    if ($ok) {
                        $o = $ok[count($ok) - 1];
                        $createSig = $o['signature'];
                        $createSlot = (int) $o['slot'];
                        $lastCall = $r['call'];
                    }
                    break;
                }
            }
        }
        // 2. No metadata account (Token-2022 metadata lives in the mint): walk the mint's own history.
        if (!$createSig) {
            $before = null;
            $total = 0;
            for ($p = 0; $p < $pages; $p++) {
                $params = ['limit' => 1000, 'commitment' => 'confirmed'];
                if ($before) {
                    $params['before'] = $before;
                }
                $r = $ctx->sol->rpc('getSignaturesForAddress', [$mint, $params], 'Mint transaction history, page ' . ($p + 1), 600);
                if (!$r['ok']) {
                    $ctx->end($s, 'warn', 'Solana RPC error: ' . $r['error']);
                    return ['ok' => false, 'reason' => 'The Solana RPC did not return the mint history (' . $r['error'] . ').'];
                }
                $page = (array) $r['result'];
                $total += count($page);
                if ($page) {
                    $before = $page[count($page) - 1]['signature'];
                }
                if (count($page) < 1000) {
                    $ok = array_values(array_filter($page, function ($x) {
                        return empty($x['err']);
                    }));
                    if ($ok) {
                        $o = $ok[count($ok) - 1];
                        $createSig = $o['signature'];
                        $createSlot = (int) $o['slot'];
                        $lastCall = $r['call'];
                    }
                    break;
                }
            }
            if (!$createSig) {
                $ctx->end($s, 'warn', 'More than ' . number_format($total) . ' transactions touch this mint and it has no metadata account, so the launch is out of reach');
                return ['ok' => false, 'reason' => 'More than ' . number_format($total) . ' transactions touch this mint and it has no metadata account, so the launch could not be reached.'];
            }
        }
        // 3. The launch slot and the next two, read as whole blocks: every wallet whose balance of the mint rose.
        $specs = [];
        for ($k = 0; $k < self::EARLY_SLOTS; $k++) {
            $specs['b' . $k] = ['method' => 'getBlock', 'params' => [$createSlot + $k, ['encoding' => 'json', 'transactionDetails' => 'accounts', 'rewards' => false, 'maxSupportedTransactionVersion' => 1, 'commitment' => 'confirmed']], 'label' => 'Block ' . ($createSlot + $k), 'ttl' => 86400, 'record' => false];
        }
        $blocks = $ctx->sol->batch($specs);
        $parsed = [];
        $launch = null;
        $blockCalls = [];
        for ($k = 0; $k < self::EARLY_SLOTS; $k++) {
            $b = $blocks['b' . $k];
            if (!$b['ok'] || !$b['result']) {
                continue; // skipped slot
            }
            $kept = [];
            foreach ((array) dig($b['result'], 'transactions', []) as $tx) {
                if (dig($tx, 'meta.err') !== null) {
                    continue;
                }
                $deltas = [];
                foreach (['preTokenBalances' => -1, 'postTokenBalances' => 1] as $key => $sign) {
                    foreach ((array) dig($tx, 'meta.' . $key, []) as $tb) {
                        if (($tb['mint'] ?? '') !== $mint || empty($tb['owner'])) {
                            continue;
                        }
                        $deltas[$tb['owner']] = (isset($deltas[$tb['owner']]) ? $deltas[$tb['owner']] : 0) + $sign * (float) dig($tb, 'uiTokenAmount.uiAmountString', 0);
                    }
                }
                if (!$deltas) {
                    continue;
                }
                $sig = (string) dig($tx, 'transaction.signatures.0');
                $payer = (string) dig($tx, 'transaction.accountKeys.0.pubkey');
                $kept[] = ['signature' => $sig, 'payer' => $payer, 'deltas' => $deltas];
                $row = ['sig' => $sig, 'slot' => $createSlot + $k, 'time' => (int) $b['result']['blockTime'], 'payer' => $payer, 'deltas' => $deltas];
                if ($sig === $createSig) {
                    $launch = $row;
                }
                $parsed[] = $row;
            }
            // Store only the transactions that touch the mint, not the whole block.
            $blockCalls[$k] = $L->addCall(['source' => 'solana-rpc', 'label' => 'Block ' . ($createSlot + $k) . ', transactions touching the mint', 'method' => 'POST', 'endpoint' => 'getBlock', 'url' => Solana::publicHost(Solana::mainnetUrl()) . ' (mainnet-beta)', 'docs' => 'https://solana.com/docs/rpc/http/getblock', 'status' => 200, 'ok' => true, 'error' => null, 'ms' => 0, 'cached' => false, 'fetched_at' => iso_time(), 'age' => 0], ['slot' => $createSlot + $k, 'blockTime' => $b['result']['blockTime'], 'transactions' => $kept]);
        }
        if (!$launch || !$launch['payer']) {
            $ctx->end($s, 'warn', 'The launch block could not be read');
            return ['ok' => false, 'reason' => 'The launch block could not be read from the Solana RPC.'];
        }
        $launch['call'] = $blockCalls[0];
        $supply = isset($known['supply']) ? (float) $known['supply'] : 0.0;
        $creator = $launch['payer'];
        $early = [];
        foreach ($parsed as $row) {
            foreach ($row['deltas'] as $owner => $d) {
                // The pool or bonding curve receives most of the supply at creation: not a buyer.
                if ($d <= 0 || ($supply > 0 && $d >= 0.5 * $supply)) {
                    continue;
                }
                if (!isset($early[$owner])) {
                    $early[$owner] = ['wallet' => $owner, 'tokens' => 0.0, 'slot' => $row['slot'] - $launch['slot'], 'creator' => $owner === $creator, 'fresh' => null];
                }
                $early[$owner]['tokens'] += $d;
            }
        }
        uasort($early, function ($a, $b) {
            return $b['tokens'] <=> $a['tokens'];
        });
        $early = array_values($early);
        $ctx->end($s, 'ok', 'Launched in slot ' . $launch['slot'] . ' by ' . short_addr($creator) . '; ' . count($early) . ' wallets bought in the first ' . self::EARLY_SLOTS . ' slots');

        $s = $ctx->begin('launch', 'Profiling the deployer and the first buyers');
        $specs = [
            'bal' => ['method' => 'getBalance', 'params' => [$creator, ['commitment' => 'confirmed']], 'label' => 'Deployer SOL balance', 'ttl' => 300],
            'hold' => ['method' => 'getTokenAccountsByOwner', 'params' => [$creator, ['mint' => $mint], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'label' => 'Deployer holding of this token', 'ttl' => 300],
            'accts' => ['method' => 'getTokenAccountsByOwner', 'params' => [$creator, ['programId' => Solana::TOKEN], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'label' => 'Deployer token accounts', 'ttl' => 600],
            'hist' => ['method' => 'getSignaturesForAddress', 'params' => [$creator, ['limit' => 1000, 'commitment' => 'confirmed']], 'label' => 'Deployer transaction history', 'ttl' => 600],
        ];
        $buyers = array_slice(array_values(array_filter($early, function ($e) {
            return !$e['creator'];
        })), 0, 8);
        foreach ($buyers as $i => $b) {
            $specs['w' . $i] = ['method' => 'getSignaturesForAddress', 'params' => [$b['wallet'], ['limit' => 25, 'commitment' => 'confirmed']], 'label' => 'Early buyer history ' . short_addr($b['wallet']), 'ttl' => 3600];
        }
        $rr = $ctx->sol->batch($specs);

        $f = [];
        $lc = $launch['call'];
        $f['creator'] = $L->add($lc, 'Deployer wallet (fee payer of the first transaction)', $creator, 'text', 'transactions[launch].payer', ['display' => short_addr($creator, 5, 5)]);
        $f['launch_age'] = $L->derive('Time since launch', round((time() - $launch['time']) / 3600, 3), 'hours', 'Now minus blockTime of the first transaction that touched the mint', [], ['call' => $lc, 'path' => 'blockTime']);
        $f['history_n'] = $L->derive('Transactions on the mint since launch', $total, 'count', 'Signatures returned while walking the mint history to its first transaction', [], ['call' => $lastCall, 'path' => '[*].signature']);
        $earlyTok = 0.0;
        foreach ($early as $e) {
            $earlyTok += $e['tokens'];
        }
        $opts = ['call' => $lc, 'path' => 'transactions[*].deltas (launch block and the next two)'];
        $f['early_wallets'] = $L->derive('Wallets that bought in the first ' . self::EARLY_SLOTS . ' slots', count($early), 'count', 'Owners whose balance of the mint rose in the launch slot or the next two, excluding the pool', [], $opts);
        if ($supply > 0) {
            $f['early_pct'] = $L->derive('Supply bought in the first ' . self::EARLY_SLOTS . ' slots', round(100 * $earlyTok / $supply, 2), 'pct_abs', 'Tokens those wallets received, divided by total supply', [$f['early_wallets']], $opts);
            foreach ($early as $k => $e) {
                $early[$k]['pct'] = round(100 * $e['tokens'] / $supply, 3);
            }
        }
        $creatorEarly = 0.0;
        foreach ($early as $e) {
            if ($e['creator']) {
                $creatorEarly = $e['tokens'];
            }
        }
        // Fresh wallets: fewer than 25 transactions in total and the first one less than a day before launch.
        $fresh = 0;
        foreach ($buyers as $i => $b) {
            $w = $rr['w' . $i];
            if (!$w['ok']) {
                continue;
            }
            $hist = (array) $w['result'];
            $isFresh = count($hist) < 25 && $hist && (int) $hist[count($hist) - 1]['blockTime'] >= $launch['time'] - 86400;
            foreach ($early as $k => $e) {
                if ($e['wallet'] === $b['wallet']) {
                    $early[$k]['fresh'] = $isFresh;
                }
            }
            $fresh += $isFresh ? 1 : 0;
        }
        $checked = 0;
        foreach ($buyers as $i => $b) {
            $checked += $rr['w' . $i]['ok'] ? 1 : 0;
        }
        if ($checked) {
            $f['fresh'] = $L->derive('First buyers that were fresh wallets', $fresh, 'count', 'Early buyers with fewer than 25 transactions in total whose first transaction came less than a day before the launch', [], ['call' => $rr['w0']['call'], 'path' => '[*].blockTime']);
            $f['fresh_checked'] = $L->derive('First buyers checked for wallet age', $checked, 'count', 'Early buyers (deployer excluded) whose history was read', []);
        }

        if ($rr['bal']['ok']) {
            $f['creator_sol'] = $L->add($rr['bal']['call'], 'Deployer SOL balance', round((float) dig($rr['bal']['result'], 'value', 0) / 1e9, 4), 'sol', 'value');
        }
        if ($rr['hold']['ok']) {
            $now = 0.0;
            foreach ((array) dig($rr['hold']['result'], 'value', []) as $a) {
                $now += (float) dig($a, 'account.data.parsed.info.tokenAmount.uiAmountString', 0);
            }
            if ($supply > 0) {
                $f['creator_now'] = $L->add($rr['hold']['call'], 'Deployer holding now', round(100 * $now / $supply, 3), 'pct_abs', 'value[*].account.data.parsed.info.tokenAmount', ['note' => 'Share of total supply']);
            }
            if ($creatorEarly > 0 && $supply > 0) {
                $f['creator_bought'] = $L->derive('Deployer buy at launch', round(100 * $creatorEarly / $supply, 3), 'pct_abs', 'Tokens the deployer received in the first slots, divided by total supply', [], $opts);
            }
        }
        if ($rr['hist']['ok']) {
            $h = (array) $rr['hist']['result'];
            $f['creator_tx'] = $L->derive('Deployer transactions', count($h), 'count', 'Signatures for the deployer wallet, capped at 1,000', [], ['call' => $rr['hist']['call'], 'path' => '[*]', 'display' => count($h) >= 1000 ? '1,000+' : number_format(count($h))]);
            if (count($h) < 1000 && $h) {
                $f['creator_age'] = $L->derive('Deployer wallet age', round((time() - (int) $h[count($h) - 1]['blockTime']) / 3600, 2), 'hours', 'Now minus the blockTime of the wallet\'s first transaction', [], ['call' => $rr['hist']['call'], 'path' => '[last].blockTime']);
            }
        }
        // Other tokens the deployer holds or held accounts for, and how they are doing on CoinGecko.
        $others = [];
        if ($rr['accts']['ok']) {
            foreach ((array) dig($rr['accts']['result'], 'value', []) as $a) {
                $m = (string) dig($a, 'account.data.parsed.info.mint');
                if ($m && $m !== $mint && !in_array($m, [Solana::WSOL, Solana::USDC, Solana::USDT], true)) {
                    $others[$m] = true;
                }
            }
            $others = array_slice(array_keys($others), 0, 30);
            $f['other_tokens'] = $L->derive('Other tokens in the deployer wallet', count($others), 'count', 'Distinct mints with an SPL token account owned by the deployer, stablecoins and SOL excluded, first 30', [], ['call' => $rr['accts']['call'], 'path' => 'value[*].account.data.parsed.info.mint']);
        }
        $deadList = [];
        if ($others) {
            $mt = $ctx->cg->get(['path' => '/onchain/networks/solana/tokens/multi/' . implode(',', $others), 'ttl' => 600, 'label' => 'Deployer\'s other tokens on CoinGecko', 'docs' => 'tokens-data-contract-addresses']);
            if ($mt['ok']) {
                $seen = [];
                foreach ((array) dig($mt['json'], 'data', []) as $t) {
                    $addr = (string) dig($t, 'attributes.address');
                    $seen[$addr] = (float) num(dig($t, 'attributes.total_reserve_in_usd'));
                }
                foreach ($others as $m) {
                    $liq = isset($seen[$m]) ? $seen[$m] : 0.0;
                    if ($liq < 1000) {
                        $deadList[] = $m;
                    }
                }
                $f['dead'] = $L->derive('Deployer\'s other tokens with under $1K liquidity', count($deadList), 'count', 'Of the deployer\'s other tokens, those CoinGecko returns no pools for or less than 1,000 USD of liquidity', [$f['other_tokens']], ['call' => $mt['call'], 'path' => 'data[*].attributes.total_reserve_in_usd']);
                if (count($others)) {
                    $f['dead_share'] = $L->derive('Share of the deployer\'s other tokens that are dead', round(100 * count($deadList) / count($others), 1), 'pct_abs', 'Dead tokens divided by other tokens', [$f['dead'], $f['other_tokens']]);
                }
            }
        }
        $ctx->end($s, 'ok', $fresh . ' fresh wallets among ' . $checked . ' first buyers checked; deployer has ' . count($others) . ' other tokens, ' . count($deadList) . ' dead');

        // Where the first buyers are now: each one's associated token account, read in one call.
        // The first buyers come from the mint's first transactions when the RPC lists them oldest first,
        // otherwise from the launch slot and the next two.
        $fb = null;
        $ft = self::firstBuyers($ctx, $mint, $creator, $supply, (int) $launch['slot']);
        if ($ft && count($ft['list']) >= 3) {
            $first = $ft['list'];
            $boughtOpts = ['call' => $ft['call'], 'path' => '[*].deltas (the mint\'s first transactions, oldest first)'];
        } else {
            $first = array_values(array_filter($early, function ($e) {
                return !$e['creator'];
            }));
            usort($first, function ($a, $b) {
                return $a['slot'] === $b['slot'] ? $b['tokens'] <=> $a['tokens'] : $a['slot'] <=> $b['slot'];
            });
            $boughtOpts = $opts;
        }
        $first = array_slice($first, 0, self::FIRST_BUYERS);
        if (count($first) >= 3) {
            $s = $ctx->begin('launch', 'Reading where the first ' . count($first) . ' buyers are now');
            $prog = isset($known['program_id']) ? $known['program_id'] : Solana::TOKEN;
            $atas = [];
            foreach ($first as $i => $b) {
                try {
                    $atas[$i] = \Proofhound\Pda::find([b58_decode($b['wallet']), b58_decode($prog), b58_decode($mint)], self::ATA)[0];
                } catch (\Throwable $e) {
                    // an address that does not decode is skipped
                }
            }
            $now = [];
            $call = null;
            foreach (array_chunk($atas, 100, true) as $chunk) {
                $ga = $ctx->sol->rpc('getMultipleAccounts', [array_values($chunk), ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'First buyers\' token accounts now', 120);
                if (!$ga['ok']) {
                    continue;
                }
                $call = $ga['call'];
                $keys = array_keys($chunk);
                foreach ((array) dig($ga['result'], 'value', []) as $j => $acc) {
                    $now[$keys[$j]] = $acc ? (float) dig($acc, 'data.parsed.info.tokenAmount.uiAmountString', 0) : 0.0;
                }
            }
            if ($call && $now) {
                $cnt = ['hold' => 0, 'add' => 0, 'part' => 0, 'out' => 0];
                $grid = [];
                $list = [];
                $bought = 0.0;
                $held = 0.0;
                $snipers = 0;
                foreach ($first as $i => $b) {
                    if (!isset($now[$i])) {
                        continue;
                    }
                    $x = $now[$i];
                    $st = $x <= $b['tokens'] * 0.01 ? 'out' : ($x < $b['tokens'] * 0.9 ? 'part' : ($x > $b['tokens'] * 1.1 ? 'add' : 'hold'));
                    $cnt[$st]++;
                    $grid[] = $st;
                    $list[] = ['wallet' => $b['wallet'], 'bought' => round($b['tokens'], 6), 'now' => round($x, 6), 'status' => $st, 'slot' => (int) $b['slot'], 'pct_bought' => $supply > 0 ? round(100 * $b['tokens'] / $supply, 4) : null, 'pct_now' => $supply > 0 ? round(100 * $x / $supply, 4) : null];
                    $bought += $b['tokens'];
                    $held += $x;
                    $snipers += $b['slot'] === 0 ? 1 : 0;
                }
                $o = ['call' => $call, 'path' => 'value[*].data.parsed.info.tokenAmount (each first buyer\'s associated token account)'];
                $f['fb_n'] = $L->derive('First buyers tracked now', count($grid), 'count', 'The first wallets to buy after launch (deployer excluded, up to ' . self::FIRST_BUYERS . ' in buy order) whose token account was read', [], $o);
                $f['fb_snipers'] = $L->derive('First buyers who bought in the launch slot', $snipers, 'count', 'Tracked first buyers whose buy landed in the same slot as the launch', [], $o);
                $f['fb_hold'] = $L->derive('First buyers holding what they bought', $cnt['hold'], 'count', 'Balance now within ten percent of what they bought', [], $o);
                $f['fb_add'] = $L->derive('First buyers who added', $cnt['add'], 'count', 'Balance now more than ten percent above what they bought', [], $o);
                $f['fb_part'] = $L->derive('First buyers who sold part', $cnt['part'], 'count', 'Balance now between one and ninety percent of what they bought', [], $o);
                $f['fb_out'] = $L->derive('First buyers who sold everything', $cnt['out'], 'count', 'Balance now under one percent of what they bought', [], $o);
                if ($supply > 0) {
                    $f['fb_bought_pct'] = $L->derive('Supply the first buyers bought', round(100 * $bought / $supply, 2), 'pct_abs', 'Tokens the tracked first buyers received in their first buys, divided by total supply', [], $boughtOpts);
                    $f['fb_now_pct'] = $L->derive('Supply the first buyers hold now', round(100 * $held / $supply, 2), 'pct_abs', 'Their token account balances now, divided by total supply', [], $o);
                }
                $fb = ['grid' => $grid, 'counts' => $cnt, 'snipers' => $snipers, 'list' => $list];
                $ctx->end($s, 'ok', $cnt['hold'] . ' hold, ' . $cnt['add'] . ' added, ' . $cnt['part'] . ' sold part, ' . $cnt['out'] . ' sold everything');
            } else {
                $ctx->end($s, 'warn', 'The token accounts could not be read');
            }
        }
        return [
            'ok' => true,
            'f' => $f,
            'data' => [
                'creator' => $creator,
                'launch_slot' => $launch['slot'],
                'launch_time' => $launch['time'],
                'launch_sig' => $launch['sig'],
                'early' => array_slice($early, 0, 12),
                'first_buyers' => $fb,
                'dead' => array_slice($deadList, 0, 8),
                'symbol' => $sym,
            ],
        ];
    }

    public static function checks(Ledger $L, array $f, array $data): array
    {
        $R = self::rules();
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $c = [];
        $pct = $L->v($g('early_pct'));
        $n = (int) $L->v($g('early_wallets'));
        $fresh = $L->v($g('fresh'));
        if ($pct !== null) {
            $st = $pct >= $R['bundle_fail_pct'] && $n >= $R['bundle_min_wallets'] ? 'fail' : (($pct >= $R['bundle_warn_pct'] || ($fresh !== null && $fresh >= $R['fresh_warn'])) ? 'warn' : 'pass');
            $txt = $L->t($g('early_wallets')) . ' wallets bought ' . $L->t($g('early_pct')) . ' of all tokens in the first ⟦' . self::EARLY_SLOTS . ' blocks⟧ after launch, a second or two';
            if ($fresh !== null) {
                $txt .= '; ' . $L->t($g('fresh')) . ' of the ' . $L->t($g('fresh_checked')) . ' first buyers checked were brand-new wallets';
            }
            $txt .= $st === 'fail' ? '. That looks like a bundled launch: one person or group probably controls a big share of the tokens.' : ($st === 'warn' ? '. Watch these wallets: early buyers working together often sell into the first rise.' : '.');
            $c[] = Risk::check('bundle', 'Bought up at launch', $st, $txt, [$g('early_wallets'), $g('early_pct'), $g('fresh'), $g('fresh_checked')]);
        }
        // Deployer: dead earlier tokens, a large stake still held, a wallet made just before launch.
        $dead = $L->v($g('dead'));
        $now = $L->v($g('creator_now'));
        $ageAt = null;
        if ($L->has($g('creator_age')) && $L->has($g('launch_age'))) {
            $ageAt = (float) $L->v($g('creator_age')) - (float) $L->v($g('launch_age'));
        }
        if ($dead !== null || $now !== null) {
            $sev = 0;
            $bits = [];
            $ev = [];
            if ($dead !== null) {
                $share = (float) $L->v($g('dead_share'));
                $sev = max($sev, $dead >= $R['dead_fail'] && $share >= $R['dead_share'] ? 2 : ($dead >= $R['dead_warn'] && $share >= $R['dead_share'] ? 1 : 0));
                $bits[] = 'its wallet holds ' . $L->t($g('other_tokens')) . ' other token' . ((int) $L->v($g('other_tokens')) === 1 ? '' : 's') . ', and ' . $L->t($g('dead')) . ' of them have under ⟦$1K⟧ left in their pools';
                $ev = array_merge($ev, [$g('other_tokens'), $g('dead'), $g('dead_share')]);
            }
            if ($now !== null) {
                $sev = max($sev, $now >= $R['hold_fail'] ? 2 : ($now >= $R['hold_warn'] ? 1 : 0));
                $bits[] = 'it still holds ' . $L->t($g('creator_now')) . ' of all tokens' . ($now >= $R['hold_warn'] ? ', more than ⟦' . ($now >= $R['hold_fail'] ? $R['hold_fail'] : $R['hold_warn']) . '%⟧' : '');
                $ev[] = $g('creator_now');
            }
            if ($ageAt !== null && $ageAt < 24 && (int) $L->v($g('creator_tx')) < 1000) {
                $sev = max($sev, 1);
                $bits[] = 'the wallet is ' . $L->t($g('creator_age')) . ' old and the token ' . $L->t($g('launch_age')) . ', so the wallet was made just for this launch';
                $ev = array_merge($ev, [$g('creator_age'), $g('launch_age')]);
            }
            $st = ['pass', 'warn', 'fail'][$sev];
            $txt = 'The creator, ' . short_addr((string) $data['creator']) . ': ' . implode('; ', $bits) . '.';
            $txt .= $sev === 2 ? ' The creator can still move this market, or has made tokens before that died.' : '';
            $c[] = Risk::check('deployer', 'The creator\'s record', $st, $txt, $ev);
        }
        return $c;
    }

    // Markdown lines for the memo.
    public static function lines(Ledger $L, array $f, array $data): array
    {
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $out = [];
        $out[] = '- Deployed ' . $L->t($g('launch_age')) . ' ago by ' . $L->t($g('creator')) . ($L->has($g('creator_age')) ? ', a wallet ' . $L->t($g('creator_age')) . ' old with ' . $L->t($g('creator_tx')) . ' transactions' : ($L->has($g('creator_tx')) ? ', a wallet with ' . $L->t($g('creator_tx')) . ' transactions' : '')) . '.';
        if ($L->has($g('early_pct'))) {
            $out[] = '- In the first three slots, ' . $L->t($g('early_wallets')) . ' wallets bought ' . $L->t($g('early_pct')) . ' of supply' . ($L->has($g('creator_bought')) ? ', the deployer itself ' . $L->t($g('creator_bought')) : '') . '.';
        }
        if ($L->has($g('fresh'))) {
            $out[] = '- ' . $L->t($g('fresh')) . ' of ' . $L->t($g('fresh_checked')) . ' first buyers were fresh wallets made shortly before launch.';
        }
        if ($L->has($g('fb_n'))) {
            $out[] = '- Of the first ' . $L->t($g('fb_n')) . ' buyers, ' . $L->t($g('fb_hold')) . ' still hold what they bought, ' . $L->t($g('fb_add')) . ' added, ' . $L->t($g('fb_part')) . ' sold part and ' . $L->t($g('fb_out')) . ' sold everything' . ($L->has($g('fb_now_pct')) ? '; together they hold ' . $L->t($g('fb_now_pct')) . ' of supply now against ' . $L->t($g('fb_bought_pct')) . ' bought' : '') . '. ' . $L->t($g('fb_snipers')) . ' of them bought in the launch slot itself.';
        }
        if ($L->has($g('creator_now'))) {
            $out[] = '- The deployer holds ' . $L->t($g('creator_now')) . ' of supply now' . ($L->has($g('creator_sol')) ? ' and ' . $L->t($g('creator_sol')) . ' in its wallet' : '') . '.';
        }
        if ($L->has($g('dead'))) {
            $out[] = '- Its wallet has accounts for ' . $L->t($g('other_tokens')) . ' other tokens, ' . $L->t($g('dead')) . ' of them with under ⟦$1K⟧ of liquidity.';
        }
        return $out;
    }
    // The first wallets to buy, from the mint's first transactions listed oldest first (Helius RPC).
    // Only the token balance changes are kept as the source, not the whole transactions.
    private static function firstBuyers(Ctx $ctx, string $mint, string $creator, float $supply, int $launchSlot)
    {
        $sol = new Solana(null);
        $txs = [];
        $token = null;
        $t0 = microtime(true);
        for ($p = 0; $p < 4; $p++) {
            $params = ['transactionDetails' => 'full', 'sortOrder' => 'asc', 'limit' => 100, 'encoding' => 'jsonParsed', 'maxSupportedTransactionVersion' => 1];
            if ($token) {
                $params['paginationToken'] = $token;
            }
            $r = $sol->rpc('getTransactionsForAddress', [$mint, $params], 'First transactions on the mint', 3600);
            if (!$r['ok']) {
                break;
            }
            $txs = array_merge($txs, (array) dig($r['result'], 'data', []));
            $token = dig($r['result'], 'paginationToken');
            if (!$token || count($txs) >= 400) {
                break;
            }
            // A second page only when the first did not reach enough buyers.
            $owners = [];
            foreach ($txs as $tx) {
                foreach ((array) dig($tx, 'meta.postTokenBalances', []) as $tb) {
                    if (isset($tb['mint']) && $tb['mint'] === $mint && !empty($tb['owner'])) {
                        $owners[$tb['owner']] = true;
                    }
                }
            }
            if (count($owners) > self::FIRST_BUYERS + 5) {
                break;
            }
        }
        if (!$txs) {
            return null;
        }
        $rows = [];
        $big = [];
        foreach ($txs as $tx) {
            if (!empty($tx['meta']['err'])) {
                continue;
            }
            $bal = ['pre' => [], 'post' => []];
            foreach (['pre' => 'preTokenBalances', 'post' => 'postTokenBalances'] as $k => $key) {
                foreach ((array) dig($tx, 'meta.' . $key, []) as $tb) {
                    if (!isset($tb['mint']) || $tb['mint'] !== $mint || empty($tb['owner'])) {
                        continue;
                    }
                    $v = (float) dig($tb, 'uiTokenAmount.uiAmountString', 0);
                    $bal[$k][$tb['owner']] = (isset($bal[$k][$tb['owner']]) ? $bal[$k][$tb['owner']] : 0) + $v;
                    if ($supply > 0 && $v >= 0.3 * $supply) {
                        $big[$tb['owner']] = true; // the bonding curve or a pool, not a buyer
                    }
                }
            }
            $deltas = [];
            foreach (array_keys($bal['pre'] + $bal['post']) as $o) {
                $d = (isset($bal['post'][$o]) ? $bal['post'][$o] : 0) - (isset($bal['pre'][$o]) ? $bal['pre'][$o] : 0);
                if (abs($d) > 0) {
                    $deltas[$o] = round($d, 6);
                }
            }
            $sig = (string) dig($tx, 'transaction.signatures.0', '');
            $rows[] = ['slot' => (int) $tx['slot'], 'time' => isset($tx['blockTime']) ? (int) $tx['blockTime'] : null, 'signature' => $sig, 'deltas' => $deltas];
        }
        $buyers = [];
        foreach ($rows as $row) {
            foreach ($row['deltas'] as $o => $d) {
                if ($d <= 0 || isset($big[$o]) || $o === $creator) {
                    continue;
                }
                if (!isset($buyers[$o])) {
                    if (count($buyers) >= self::FIRST_BUYERS) {
                        continue;
                    }
                    $buyers[$o] = ['wallet' => $o, 'tokens' => 0.0, 'slot' => max(0, $row['slot'] - $launchSlot), 'creator' => false, 'fresh' => null];
                }
                $buyers[$o]['tokens'] += $d;
            }
        }
        $call = $ctx->L->addCall(['source' => 'solana-rpc', 'label' => 'The mint\'s first ' . count($rows) . ' transactions, oldest first (token balance changes)', 'method' => 'POST', 'endpoint' => 'getTransactionsForAddress', 'url' => Solana::publicHost(Solana::mainnetUrl()) . ' (mainnet-beta)', 'docs' => 'https://www.helius.dev/docs/rpc/gettransactionsforaddress', 'status' => 200, 'ok' => true, 'error' => null, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'cached' => false, 'fetched_at' => iso_time(), 'age' => 0], $rows);
        return ['list' => array_values($buyers), 'call' => $call];
    }
}
