<?php

namespace Proofhound;

// A dry run of every feature that moves funds, with no funds at all.
//
// Mainnet: each transaction is requested from Proofhound's own endpoints, exactly as a wallet
// would request it, for a wallet that already holds the assets (picked from CoinGecko's top
// holders, or one that just used the program), then simulated on Solana with signature checks
// off and a fresh blockhash. Nothing is signed for that wallet and nothing is sent.
// Signing: the trader's signer and the in-browser wallet (the same account.js code, run under
// Node's WebCrypto) sign with throwaway keys; Solana then checks those signatures for real.
// Devnet: receipts and attestations are simulated with a devnet wallet paying the fee.
// Demo: the dry-run account runs end to end, as it always does.
//
//   php bin/proofhound.php dryrun          everything, including the two language-model steps
//   php bin/proofhound.php dryrun nollm    without the operator agent and the autopilot
final class DryRun
{
    const BONK = 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263';
    const SQUADS = 'SQDS4ep65T869zMMBKyuUq6aD6EgTu8psMjkvj52pCf';
    const KNOWN = ['ComputeBudget111111111111111111111111111111', '11111111111111111111111111111111', 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA', 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL', 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb', 'MemoSq4gqABAXKb96qnH8TysNcWxMyWCqXgDLGmfcHr'];

    private static $rows = [];
    private static $say;
    private static $base;

    public static function run(callable $say, array $opt = []): array
    {
        self::$rows = [];
        self::$say = $say;
        self::$base = rtrim((string) env('DRYRUN_BASE', 'http://127.0.0.1:8118'), '/');
        $t0 = microtime(true);
        $llm = empty($opt['nollm']) && Llm::available();
        $client = bin2hex(random_bytes(16));
        $sol = new Solana(null);

        $say('Stand-in wallets: plain wallets among CoinGecko\'s top holders that already hold the assets.');
        $a = self::holder(Solana::USDC, 1.0, 150);
        $b = self::holder(self::BONK, 0.05, 1000000);
        $say('  SOL and USDC: ' . ($a ?: 'none found') . '   BONK: ' . ($b ?: 'none found'));
        $state = ['limit_tx' => null, 'dca_tx' => null];

        // ---------------- Mainnet, simulated ----------------
        self::step('Mainnet', 'Swap 0.05 SOL to BONK (account page)', function () use ($a, $client) {
            return self::txFrom(self::api('POST', '/api/account/swap', ['mode' => 'mainnet', 'account' => $a, 'in' => 'SOL', 'out' => 'BONK', 'amount' => 0.05], $client), $a);
        }, $a);
        self::step('Mainnet', 'Swap 5 USDC to SOL (account page)', function () use ($a, $client) {
            return self::txFrom(self::api('POST', '/api/account/swap', ['mode' => 'mainnet', 'account' => $a, 'in' => 'USDC', 'out' => 'SOL', 'amount' => 5], $client), $a);
        }, $a);
        self::step('Mainnet', 'Guarded buy Blink, 0.05 SOL of BONK', function () use ($a) {
            $g = self::api('GET', '/api/actions/guarded-swap?mint=' . self::BONK);
            if ($g['status'] !== 200 || empty($g['json']['links']['actions'])) {
                return ['fail', 'The Blink metadata did not load (HTTP ' . $g['status'] . ').'];
            }
            return self::txFrom(self::api('POST', '/api/actions/guarded-swap?mint=' . self::BONK . '&amount=0.05', ['account' => $a]), $a);
        }, $a);
        self::step('Mainnet', 'Sell Blink (one-tap exit), 25% of a BONK holding', function () use ($b) {
            return self::txFrom(self::api('POST', '/api/actions/exit?mint=' . self::BONK . '&pct=25', ['account' => $b]), $b);
        }, $b);
        self::step('Mainnet', 'Limit order under 5 USD is refused before Jupiter', function () use ($a) {
            $r = self::api('POST', '/api/orders/limit?mint=' . self::BONK . '&amount=0.05&price=0.000001', ['account' => $a]);
            $m = (string) dig($r['json'], 'message', '');
            return $r['status'] === 422 && stripos($m, '5 USD') !== false ? ['pass', $m] : ['fail', 'Expected a refusal, got HTTP ' . $r['status'] . ': ' . $m];
        }, $a);
        self::step('Mainnet', 'Limit buy, 0.1 SOL of BONK at half the price', function () use ($a, &$state) {
            $px = self::price(self::BONK);
            if (!$px) {
                return ['fail', 'No BONK price from CoinGecko.'];
            }
            $r = self::api('POST', '/api/orders/limit?mint=' . self::BONK . '&amount=0.1&price=' . rtrim(sprintf('%.12F', $px / 2), '0'), ['account' => $a]);
            $state['limit_tx'] = dig($r['json'], 'transaction');
            return self::txFrom($r, $a);
        }, $a);
        self::step('Mainnet', 'DCA, 100 USDC into BONK over 2 daily orders', function () use ($a, &$state) {
            $r = self::api('POST', '/api/orders/dca?mint=' . self::BONK . '&total=100&n=2&every=day', ['account' => $a]);
            $state['dca_tx'] = dig($r['json'], 'transaction');
            return self::txFrom($r, $a);
        }, $a);
        foreach (['limit' => 'Cancel a live limit order', 'dca' => 'Cancel a live DCA order'] as $kind => $name) {
            self::step('Mainnet', $name, function () use ($kind, &$state) {
                $tx = $state[$kind . '_tx'];
                if (!$tx) {
                    return ['skip', 'The order step above built no transaction to read the program from.'];
                }
                $progs = array_values(array_diff(self::parse($tx)['programs'], self::KNOWN));
                if (!$progs) {
                    return ['fail', 'Could not find Jupiter\'s order program in the transaction.'];
                }
                $o = self::liveOrder($progs[0], $kind);
                if (!$o) {
                    return ['skip', 'No wallet with an active order among the program\'s recent users.'];
                }
                sleep(2);
                $r = self::api('POST', '/api/orders/cancel?kind=' . $kind . '&order=' . $o['order'], ['account' => $o['user']]);
                $res = self::txFrom($r, $o['user']);
                $res[1] = 'Order ' . short_addr($o['order']) . ' of ' . short_addr($o['user']) . ': ' . $res[1];
                return $res;
            });
        }
        self::step('Mainnet', 'Squads proposal: swap 0.01 SOL from a vault', function () use ($a) {
            $m = self::multisig();
            if (!$m) {
                return ['skip', 'No Squads multisig with a member that can both initiate and vote among recent users.'];
            }
            $r = Squads::buildProposal($m['ms'], $m['member'], Solana::WSOL, Solana::USDC, '10000000', 'Proofhound dry run', $a);
            if (!$r['ok']) {
                return ['fail', $r['error']];
            }
            $s = self::simulate($r['tx']);
            return [$s['ok'] ? 'pass' : 'fail', 'Multisig ' . short_addr($m['ms']) . ', proposal #' . $r['index'] . ', ' . $r['size'] . ' bytes. ' . self::simText($s)];
        }, $a);

        // ---------------- Signing with throwaway keys ----------------
        $kp = sodium_crypto_sign_keypair();
        $tSecret = sodium_crypto_sign_secretkey($kp);
        $tPub = b58_encode(sodium_crypto_sign_publickey($kp));
        $signed = null;
        self::step('Signing', 'Rule robot signer: a swap built for a new key, signed and checked by Solana', function () use ($tPub, $tSecret, $client, &$signed) {
            $r = self::api('POST', '/api/account/swap', ['mode' => 'mainnet', 'account' => $tPub, 'in' => 'SOL', 'out' => 'USDC', 'amount' => 0.01], $client);
            $tx = dig($r['json'], 'transaction');
            if (!$tx) {
                return ['fail', 'No transaction: ' . dig($r['json'], 'error', 'HTTP ' . $r['status'])];
            }
            $signed = Trader::signVersioned($tx, $tSecret);
            return self::signedCheck($signed, $tPub);
        });
        self::step('Signing', 'Relay refuses an unfunded wallet with a clear message, sends nothing', function () use (&$signed) {
            if (!$signed) {
                return ['skip', 'No signed transaction from the step above.'];
            }
            $r = self::api('POST', '/api/tx/send', ['tx' => $signed]);
            $m = (string) dig($r['json'], 'error', '');
            return $r['status'] === 422 && stripos($m, 'too little SOL') !== false ? ['pass', $m] : ['fail', 'HTTP ' . $r['status'] . ': ' . ($m ?: json_encode($r['json']))];
        });
        self::step('Signing', 'In-browser wallet: create, passcode, import, sign (account.js under Node)', function () use ($client) {
            $cmd = 'node ' . escapeshellarg(PH_ROOT . '/tests/wallet_dryrun.mjs') . ' ' . escapeshellarg(self::$base) . ' ' . escapeshellarg($client);
            $j = json_decode((string) shell_exec($cmd), true);
            if (!is_array($j)) {
                return ['fail', 'The Node harness did not answer. Is Node 20 or newer installed?'];
            }
            if (empty($j['ok'])) {
                return ['fail', isset($j['error']) ? $j['error'] : 'unknown error'];
            }
            if (empty($j['wrong_pass_rejected']) || empty($j['import_same_address'])) {
                return ['fail', 'Wrong passcode rejected: ' . json_encode(!empty($j['wrong_pass_rejected'])) . ', import gives the same address: ' . json_encode(!empty($j['import_same_address']))];
            }
            $res = self::signedCheck($j['signed'], $j['address']);
            $res[1] = 'Wallet ' . short_addr($j['address']) . ' created and encrypted, a wrong passcode refused, the export imported to the same address. ' . $res[1];
            return $res;
        });

        // ---------------- Devnet, simulated ----------------
        $dev = Anchor::client();
        $agent = Anchor::keypair();
        $payer = $agent ? self::devnetPayer($dev) : null;
        $st = Anchor::status();
        self::step('Devnet', 'Agent wallet', function () use ($st) {
            return [$st['funded'] ? 'pass' : 'note', short_addr($st['address']) . ' holds ' . $st['sol'] . ' SOL on ' . $st['cluster'] . ($st['funded'] ? '.' : '. Receipts and attestations need free devnet SOL from faucet.solana.com to be sent; the steps below prove they work.')];
        });
        $rep = Store::report((string) dig(Db::one("SELECT id FROM runs WHERE kind = 'token' AND risk_level IS NOT NULL ORDER BY created_at DESC LIMIT 1"), 'id', ''));
        self::step('Devnet', 'Onchain receipt (memo signed by the agent key)', function () use ($dev, $agent, $payer, $rep) {
            if (!$agent || !$payer || !$rep) {
                return ['skip', !$agent ? 'No agent key.' : (!$payer ? 'No funded devnet wallet found to pay the fee.' : 'No token report yet.')];
            }
            $bh = dig($dev->rpc('getLatestBlockhash', [['commitment' => 'finalized']]), 'result.value.blockhash');
            $real = Solana::memoTx($agent['secret'], $bh, Anchor::memo($rep['id'], Anchor::hash($rep)));
            $p = self::parse($real['tx']);
            if (!sodium_crypto_sign_verify_detached(base64_decode($p['sig0']), $p['message'], b58_decode($agent['pubkey']))) {
                return ['fail', 'The agent signature on the memo does not verify.'];
            }
            $ix = [['program' => Solana::MEMO, 'keys' => [[$agent['pubkey'], true, false]], 'data' => Anchor::memo($rep['id'], Anchor::hash($rep))]];
            $s = self::simulate(Solana::wrapMessage(Solana::compileLegacy($ix, $payer, $bh), []), $dev);
            $s['change'] = null;
            return [$s['ok'] ? 'pass' : 'fail', 'Receipt for report ' . $rep['id'] . ': the agent signature verifies; the memo executes on devnet. ' . self::simText($s)];
        });
        self::step('Devnet', 'Solana Attestation Service: credential, schema and the verdict', function () use ($dev, $agent, $payer, $rep) {
            if (!$agent || !$payer || !$rep) {
                return ['skip', 'Needs the agent key, a devnet fee payer and a token report.'];
            }
            $auth = $agent['pubkey'];
            $cred = Attest::credentialPda($auth);
            $schema = Attest::schemaPda($cred);
            $have = dig($dev->rpc('getMultipleAccounts', [[$cred, $schema], ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 0]]]), 'result.value', []);
            $ixs = [];
            if (empty($have[0])) {
                $ixs[] = Attest::ixCredential($payer, $auth);
            }
            if (empty($have[1])) {
                $ixs[] = Attest::ixSchema($payer, $auth);
            }
            // One attestation per token per day: take the newest token report not attested today. If every
            // recent one already is, the real flow skips the write, and reading it back is the check.
            $date = gmdate('Y-m-d');
            $pick = null;
            $done = null;
            foreach (Db::all("SELECT id, mint FROM runs WHERE kind = 'token' AND risk_level IS NOT NULL AND mint IS NOT NULL ORDER BY created_at DESC LIMIT 25") as $row) {
                $att = Attest::attestationPda($cred, $schema, Attest::nonce($row['mint'], $date));
                if (dig($dev->rpc('getAccountInfo', [$att, ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 0]]]), 'result.value')) {
                    $done = $done ?: $row['mint'];
                    continue;
                }
                $pick = Store::report($row['id']);
                break;
            }
            if (!$pick) {
                $r = Attest::read((string) $done);
                return [!empty($r['found']) ? 'pass' : 'fail', 'Every recent token already has today\'s attestation; reading one back: ' . (!empty($r['found']) ? dig($r, 'verdict.level') . ' risk, ' . dig($r, 'verdict.traced') . ' of ' . dig($r, 'verdict.figures') . ' figures traced, signed by ' . short_addr((string) $r['signer']) . '.' : 'not found.')];
            }
            $rep = $pick;
            $ixs[] = Attest::ixAttestation($payer, $auth, Attest::verdictFrom($rep), $date);
            $bh = dig($dev->rpc('getLatestBlockhash', [['commitment' => 'finalized']]), 'result.value.blockhash');
            $s = self::simulate(Solana::wrapMessage(Solana::compileLegacy($ixs, $payer, $bh), []), $dev);
            $s['change'] = null;
            return [$s['ok'] ? 'pass' : 'fail', count($ixs) . ' instructions for ' . $rep['subject']['symbol'] . ' (' . $rep['risk']['level'] . ' risk). ' . self::simText($s)];
        });
        self::step('Devnet', 'Pay per report (x402): the 402 answer with payment terms', function () {
            $r = self::api('GET', '/api/paid/report?q=BONK');
            if ($r['status'] === 503) {
                return ['note', 'Paid reports are not configured on this server.'];
            }
            $acc = dig($r['json'], 'accepts.0');
            return $r['status'] === 402 && $acc ? ['pass', 'HTTP 402, ' . dig($acc, 'maxAmountRequired', '?') . ' lamports to ' . short_addr((string) dig($acc, 'payTo', '')) . ' on ' . dig($acc, 'network', '?') . '.'] : ['fail', 'HTTP ' . $r['status']];
        });

        // ---------------- Practice account, the dry run itself ----------------
        $sym = function ($st, $s) {
            foreach ((array) dig($st, 'portfolio.items', []) as $it) {
                if ($it['symbol'] === $s) {
                    return (float) $it['amount'];
                }
            }
            return 0.0;
        };
        self::step('Practice', 'Open and fund with practice SOL', function () use ($client, $sym) {
            $r = self::api('POST', '/api/account/fund', ['asset' => 'SOL', 'amount' => 2], $client);
            return !empty($r['json']['funded']['ok']) ? ['pass', 'Balances: ' . $sym($r['json'], 'SOL') . ' SOL, ' . $sym($r['json'], 'USDC') . ' USDC.'] : ['fail', json_encode($r['json'])];
        });
        foreach ([['SOL', 'BONK', 0.5], ['SOL', 'USDC', 0.2], ['USDC', 'SOL', 10]] as $o) {
            self::step('Practice', 'Swap ' . $o[2] . ' ' . $o[0] . ' to ' . $o[1], function () use ($client, $o, $sym) {
                return self::demoSwap($client, $o[0], $o[1], $o[2], $sym);
            });
        }
        self::step('Practice', 'Sell all the BONK back', function () use ($client, $sym) {
            $have = $sym(self::api('GET', '/api/account', null, $client)['json'], 'BONK');
            return $have > 0 ? self::demoSwap($client, 'BONK', 'SOL', $have, $sym) : ['fail', 'No BONK in the practice account.'];
        });
        if ($llm) {
            self::step('Practice', 'Ask a question: "buy 0.1 SOL of JUP" in plain words', function () use ($client, $sym) {
                $before = $sym(self::api('GET', '/api/account', null, $client)['json'], 'JUP');
                $res = Agent::run('Buy 0.1 SOL of JUP in my practice account', null, ['kind' => 'ask', 'client' => $client, 'source' => 'web', 'no_anchor' => true]);
                if (!$res['ok']) {
                    return ['fail', $res['error']];
                }
                $after = $sym(self::api('GET', '/api/account', null, $client)['json'], 'JUP');
                $g = $res['report']['grounding'];
                return [$after > $before ? 'pass' : 'fail', ($after > $before ? 'Bought ' . round($after - $before, 4) . ' JUP. ' : 'The agent answered without trading. ') . $g['grounded'] . ' of ' . $g['total'] . ' figures grounded. /r/' . $res['id']];
            });
            self::step('Practice', 'Autopilot: one run within its limits', function () use ($client) {
                self::api('POST', '/api/account/autopilot', ['mandate' => ['max_trade_sol' => 0.2, 'max_positions' => 3, 'stop_loss' => 15, 'take_profit' => 40]], $client);
                $r = self::api('POST', '/api/account/autopilot-run', [], $client, 300);
                if (empty($r['json']['ok'])) {
                    return [$r['status'] === 429 ? 'note' : 'fail', (string) dig($r['json'], 'error', 'HTTP ' . $r['status'])];
                }
                $rep = Store::report((string) $r['json']['id']);
                $g = $rep ? $rep['grounding'] : ['grounded' => 0, 'total' => 0];
                return ['pass', $r['json']['title'] . '. ' . $g['grounded'] . ' of ' . $g['total'] . ' figures grounded. ' . $r['json']['url']];
            });
        }
        self::step('Practice', 'Reset the practice account', function () use ($client, $sym) {
            $r = self::api('POST', '/api/account/reset', [], $client);
            return empty($r['json']['exists']) ? ['pass', 'Cleared. A new practice account starts with ' . dig($r['json'], 'start.sol') . ' SOL and ' . dig($r['json'], 'start.usdc') . ' USDC.'] : ['fail', 'The account is still there.'];
        });

        $count = ['pass' => 0, 'fail' => 0, 'skip' => 0, 'note' => 0];
        foreach (self::$rows as $r) {
            $count[$r['status']]++;
        }
        $out = ['at' => time(), 'secs' => round(microtime(true) - $t0), 'count' => $count, 'standins' => ['sol_usdc' => $a, 'bonk' => $b], 'rows' => self::$rows];
        Db::kvSet('dryrun_last', json_enc($out));
        return $out;
    }

    // ---------------- steps ----------------

    private static function step(string $group, string $name, callable $fn, $need = true): void
    {
        $t = microtime(true);
        if (!$need) {
            $res = ['skip', 'No stand-in wallet with the assets was found.'];
        } else {
            try {
                $res = $fn();
            } catch (\Throwable $e) {
                $res = ['fail', 'Exception: ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()];
            }
        }
        $row = ['group' => $group, 'name' => $name, 'status' => $res[0], 'detail' => $res[1], 'ms' => (int) round((microtime(true) - $t) * 1000)];
        self::$rows[] = $row;
        $tag = ['pass' => 'PASS', 'fail' => 'FAIL', 'skip' => 'SKIP', 'note' => 'NOTE'][$res[0]];
        call_user_func(self::$say, str_pad($tag, 5) . ' ' . str_pad($group, 9) . ' ' . $name . "\n      " . $row['detail']);
    }

    private static function demoSwap(string $client, string $in, string $out, float $amount, callable $sym): array
    {
        $r = self::api('POST', '/api/account/swap', ['mode' => 'demo', 'in' => $in, 'out' => $out, 'amount' => $amount], $client);
        if (empty($r['json']['ok'])) {
            return ['fail', (string) dig($r['json'], 'error', 'HTTP ' . $r['status'])];
        }
        $rep = Store::report((string) $r['json']['id']);
        $g = $rep['grounding'];
        $ok = $r['json']['decision'] === 'EXECUTE' && $g['grounded'] === $g['total'];
        return [$ok ? 'pass' : 'fail', 'Decision ' . $r['json']['decision'] . ', now ' . round($sym($r['json']['state'], $out), 6) . ' ' . $out . '. ' . $g['grounded'] . ' of ' . $g['total'] . ' figures grounded. ' . $r['json']['url']];
    }

    // A transaction from one of Proofhound's endpoints, simulated for the wallet that asked for it.
    private static function txFrom(array $r, string $wallet): array
    {
        $tx = dig($r['json'], 'transaction');
        if (!$tx && $r['status'] === 429) {
            return ['skip', 'Proofhound\'s own rate limit stopped this request (' . dig($r['json'], 'message', dig($r['json'], 'error', '')) . '). Earlier runs used the allowance; run the dry run again in ten minutes.'];
        }
        if (!$tx) {
            $m = dig($r['json'], 'message', dig($r['json'], 'error', ''));
            return ['fail', 'No transaction (HTTP ' . $r['status'] . '): ' . ($m ?: substr(json_encode($r['json']), 0, 200))];
        }
        $p = self::parse($tx);
        if (!in_array($wallet, $p['signers'], true)) {
            return ['fail', 'The transaction is not for ' . short_addr($wallet) . '.'];
        }
        $s = self::simulate($tx);
        $what = isset($r['json']['decision']) && $r['json']['decision'] ? 'Decision ' . $r['json']['decision'] . '. ' : '';
        $rep = isset($r['json']['url']) ? ' ' . $r['json']['url'] : (isset($r['json']['report_id']) ? ' /r/' . $r['json']['report_id'] : '');
        return [$s['ok'] ? 'pass' : 'fail', $what . 'Wallet ' . short_addr($wallet) . ', ' . $p['size'] . ' bytes. ' . self::simText($s) . $rep];
    }

    // A transaction signed with a throwaway key: the signature verifies here and Solana accepts it.
    // The key holds nothing, so the only acceptable failure is the missing fee.
    private static function signedCheck(string $signed, string $pub): array
    {
        $p = self::parse($signed);
        $idx = array_search($pub, $p['signers'], true);
        if ($idx === false) {
            return ['fail', 'The key is not a signer of the transaction.'];
        }
        if (!sodium_crypto_sign_verify_detached(base64_decode($p['sigs'][$idx]), $p['message'], b58_decode($pub))) {
            return ['fail', 'The signature does not verify.'];
        }
        // Control: the same transaction with one bit of the signature flipped must be refused as a bad signature.
        $raw = base64_decode($signed);
        $at = strlen($raw) - strlen($p['message']) - 64 * (count($p['sigs']) - $idx);
        $raw[$at] = chr(ord($raw[$at]) ^ 1);
        $bad = self::simulate(base64_encode($raw), null, true);
        if (!preg_match('/signature/i', json_encode($bad['err']))) {
            return ['fail', 'A tampered signature was not refused as one (' . json_encode($bad['err']) . '), so this check proves nothing.'];
        }
        $s = self::simulate($signed, null, true);
        $err = json_encode($s['err']);
        if ($s['ok']) {
            return ['pass', 'Signature valid; the simulation passed.'];
        }
        if (preg_match('/AccountNotFound|InsufficientFundsForFee|InvalidAccountForFee|prior credit/i', $err)) {
            return ['pass', 'Solana accepted the signature and stopped only at the fee, since the new key holds no SOL (' . trim($err, '"') . '). The same transaction with one flipped bit was refused as a bad signature.'];
        }
        return ['fail', 'Solana answered ' . $err];
    }

    // ---------------- Solana ----------------

    public static function simulate(string $tx, $sol = null, bool $sigVerify = false): array
    {
        $sol = $sol ?: new Solana(null);
        $p = self::parse($tx);
        $before = (int) dig($sol->rpc('getBalance', [$p['payer'], ['commitment' => 'confirmed']]), 'result.value', 0);
        $o = ['encoding' => 'base64', 'sigVerify' => $sigVerify, 'commitment' => 'confirmed', 'accounts' => ['encoding' => 'base64', 'addresses' => [$p['payer']]]];
        if (!$sigVerify) {
            $o['replaceRecentBlockhash'] = true;
        }
        $s = $sol->rpc('simulateTransaction', [$tx, $o]);
        if (!$s['ok']) {
            return ['ok' => false, 'err' => $s['error'], 'logs' => [], 'units' => null, 'change' => null];
        }
        $v = dig($s, 'result.value', []);
        $after = dig($v, 'accounts.0.lamports');
        return ['ok' => $v['err'] === null, 'err' => $v['err'], 'logs' => array_slice((array) $v['logs'], -4), 'units' => isset($v['unitsConsumed']) ? $v['unitsConsumed'] : null, 'change' => $after !== null ? ((int) $after - $before) / 1e9 : null];
    }

    private static function simText(array $s): string
    {
        if (!$s['ok']) {
            $log = $s['logs'] ? ' Last log: ' . end($s['logs']) : '';
            return 'Simulation failed: ' . (is_string($s['err']) ? $s['err'] : json_encode($s['err'])) . '.' . $log;
        }
        return 'Simulated OK: ' . number_format((int) $s['units']) . ' compute units' . ($s['change'] !== null ? ', wallet ' . ($s['change'] < 0 ? Format::MINUS : '+') . rtrim(rtrim(number_format(abs($s['change']), 6, '.', ''), '0'), '.') . ' SOL' : '') . '. Nothing sent.';
    }

    // Signers, programs and the message of a serialized transaction, legacy or versioned.
    public static function parse(string $b64): array
    {
        $raw = (string) base64_decode($b64);
        list($n, $o) = self::cu16($raw, 0);
        $sigs = [];
        for ($i = 0; $i < $n; $i++) {
            $sigs[] = base64_encode(substr($raw, $o + 64 * $i, 64));
        }
        $msg = substr($raw, $o + 64 * $n);
        $p = (ord($msg[0]) & 0x80) ? 1 : 0;
        $req = ord($msg[$p]);
        $p += 3;
        list($nk, $p) = self::cu16($msg, $p);
        $keys = [];
        for ($i = 0; $i < $nk; $i++) {
            $keys[] = b58_encode(substr($msg, $p, 32));
            $p += 32;
        }
        $p += 32;
        list($ni, $p) = self::cu16($msg, $p);
        $programs = [];
        for ($i = 0; $i < $ni; $i++) {
            $k = ord($msg[$p]);
            $programs[] = isset($keys[$k]) ? $keys[$k] : '?';
            list($na, $p) = self::cu16($msg, $p + 1);
            $p += $na;
            list($nd, $p) = self::cu16($msg, $p);
            $p += $nd;
        }
        return ['signers' => array_slice($keys, 0, $req), 'payer' => $keys[0], 'programs' => array_values(array_unique($programs)), 'message' => $msg, 'sigs' => $sigs, 'sig0' => isset($sigs[0]) ? $sigs[0] : '', 'size' => strlen($raw)];
    }

    private static function cu16(string $b, int $o): array
    {
        $v = 0;
        $s = 0;
        do {
            $c = ord($b[$o++]);
            $v |= ($c & 0x7f) << $s;
            $s += 7;
        } while ($c & 0x80);
        return [$v, $o];
    }

    // A plain wallet (owned by the system program) among CoinGecko's top holders of a token, with
    // enough SOL and the tokens in its associated token account, where Jupiter takes them from.
    private static function holder(string $mint, float $minSol, float $minTokens)
    {
        $cg = new CoinGecko(null);
        $r = $cg->get(CoinGecko::sHolders($mint));
        $cand = [];
        foreach ((array) dig($r['json'], 'data.attributes.holders', []) as $h) {
            if ((float) $h['amount'] >= $minTokens && is_sol_address((string) $h['address'])) {
                $cand[] = (string) $h['address'];
            }
        }
        if (!$cand) {
            return null;
        }
        $sol = new Solana(null);
        $acc = $sol->rpc('getMultipleAccounts', [$cand, ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 0]]]);
        $atas = [];
        foreach ((array) dig($acc, 'result.value', []) as $i => $v) {
            if ($v && $v['owner'] === Solana::SYSTEM && (int) $v['lamports'] >= $minSol * 1e9) {
                $atas[$i] = Pda::find([b58_decode($cand[$i]), b58_decode('TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA'), b58_decode($mint)], 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL')[0];
            }
        }
        if (!$atas) {
            return null;
        }
        $bal = $sol->rpc('getMultipleAccounts', [array_values($atas), ['encoding' => 'jsonParsed']]);
        $k = array_keys($atas);
        foreach ((array) dig($bal, 'result.value', []) as $j => $v) {
            if ((float) dig($v, 'data.parsed.info.tokenAmount.uiAmount', 0) >= $minTokens) {
                return $cand[$k[$j]];
            }
        }
        return null;
    }

    private static function price(string $mint)
    {
        $r = (new CoinGecko(null))->get(CoinGecko::sOnchainPrice([$mint]));
        $p = num(dig($r['json'], 'data.attributes.token_prices.' . $mint));
        return $p ? (float) $p : null;
    }

    // Recent fee payers of a program, newest first.
    private static function recentPayers($sol, string $program, int $limit): array
    {
        $sigs = (array) dig($sol->rpc('getSignaturesForAddress', [$program, ['limit' => $limit, 'commitment' => 'confirmed']]), 'result', []);
        $calls = [];
        foreach ($sigs as $i => $x) {
            if (empty($x['err'])) {
                $calls['t' . $i] = ['method' => 'getTransaction', 'params' => [$x['signature'], ['encoding' => 'json', 'maxSupportedTransactionVersion' => 0, 'commitment' => 'confirmed']]];
            }
        }
        $out = [];
        foreach (array_chunk($calls, 20, true) as $chunk) {
            foreach ($sol->batch($chunk) as $r) {
                $keys = (array) dig($r, 'result.transaction.message.accountKeys', []);
                if ($keys) {
                    $out[$keys[0]] = $keys;
                }
            }
        }
        return $out;
    }

    // A wallet with an active Jupiter order, found among the order program's recent users.
    private static function liveOrder(string $program, string $kind)
    {
        $sol = new Solana(null);
        $h = ['Accept: application/json'];
        if (env('JUPITER_API_KEY')) {
            $h[] = 'x-api-key: ' . env('JUPITER_API_KEY');
        }
        $recent = self::recentPayers($sol, $program, 80);
        $users = array_keys($recent);
        if ($kind === 'dca') {
            // Keepers pay for most DCA transactions; the order's owner is stored in its account, after the discriminator.
            $keys = [];
            foreach ($recent as $list) {
                foreach ($list as $k) {
                    $keys[$k] = true;
                }
            }
            $users = [];
            foreach (array_chunk(array_keys($keys), 100) as $chunk) {
                $acc = $sol->rpc('getMultipleAccounts', [$chunk, ['encoding' => 'base64', 'dataSlice' => ['offset' => 8, 'length' => 32]]]);
                foreach ((array) dig($acc, 'result.value', []) as $v) {
                    if ($v && $v['owner'] === $program && strlen($d = base64_decode($v['data'][0])) === 32) {
                        $users[b58_encode($d)] = true;
                    }
                }
            }
            $users = array_keys($users);
        }
        $tried = 0;
        foreach ($users as $user) {
            if (++$tried > 25) {
                break;
            }
            // Paced, so this search does not use up Jupiter's request allowance before the cancel itself.
            usleep(350000);
            if ($kind === 'limit') {
                $r = Http::request('GET', Orders::TRIGGER . '/getTriggerOrders?' . http_build_query(['user' => $user, 'orderStatus' => 'active']), $h, null, 15);
                $o = dig(json_decode((string) $r['body'], true), 'orders.0.orderKey');
            } else {
                $r = Http::request('GET', Orders::RECURRING . '/getRecurringOrders?' . http_build_query(['user' => $user, 'orderStatus' => 'active', 'recurringType' => 'time', 'includeFailedTx' => 'false']), $h, null, 15);
                $o = dig(json_decode((string) $r['body'], true), 'time.0.orderKey');
            }
            if ($o) {
                $bal = (int) dig($sol->rpc('getBalance', [$user, ['commitment' => 'confirmed']]), 'result.value', 0);
                if ($bal >= 1000000) {
                    return ['user' => $user, 'order' => (string) $o];
                }
            }
        }
        return null;
    }

    // A Squads v4 multisig, and a member that may initiate and vote, among the program's recent users.
    private static function multisig()
    {
        $sol = new Solana(null);
        $disc = substr(hash('sha256', 'account:Multisig', true), 0, 8);
        $keys = [];
        foreach (self::recentPayers($sol, self::SQUADS, 40) as $list) {
            foreach ($list as $k) {
                $keys[$k] = true;
            }
        }
        foreach (array_chunk(array_keys($keys), 100) as $chunk) {
            $acc = $sol->rpc('getMultipleAccounts', [$chunk, ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 8]]]);
            foreach ((array) dig($acc, 'result.value', []) as $i => $v) {
                if (!$v || $v['owner'] !== self::SQUADS || base64_decode($v['data'][0]) !== $disc) {
                    continue;
                }
                $m = Squads::multisig($chunk[$i], $sol);
                if (!$m['ok']) {
                    continue;
                }
                foreach ($m['members'] as $member => $perm) {
                    if (($perm & 3) === 3) {
                        return ['ms' => $chunk[$i], 'member' => $member];
                    }
                }
            }
        }
        return null;
    }

    // A devnet wallet with SOL that recently used the memo program, to pay simulated fees.
    private static function devnetPayer($dev)
    {
        foreach (array_keys(self::recentPayers($dev, Solana::MEMO, 25)) as $p) {
            $v = dig($dev->rpc('getAccountInfo', [$p, ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 0]]]), 'result.value');
            if ($v && $v['owner'] === Solana::SYSTEM && (int) $v['lamports'] >= 50000000) {
                return $p;
            }
        }
        return null;
    }

    private static function api(string $method, string $path, $body = null, string $client = '', int $timeout = 150): array
    {
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if ($client !== '') {
            $h[] = 'X-Client-Id: ' . $client;
        }
        $r = Http::request($method, self::$base . $path, $h, $body === null ? null : json_enc($body), $timeout);
        return ['status' => (int) $r['status'], 'json' => json_decode((string) $r['body'], true)];
    }
}
