<?php
namespace Proofhound;

// Squads v4 multisig proposals for the Wallet X-ray's rebalance. Builds one
// transaction for a member to sign: vault_transaction_create (a Jupiter swap
// owned by the vault), proposal_create and proposal_approve. Execution stays
// with the multisig: other members approve in Squads, then anyone executes.
class Squads
{
    const PROGRAM = 'SQDS4ep65T869zMMBKyuUq6aD6EgTu8psMjkvj52pCf';

    private static function disc(string $name): string
    {
        return substr(hash('sha256', 'global:' . $name, true), 0, 8);
    }

    public static function multisig(string $addr, Solana $sol): array
    {
        $r = $sol->rpc('getAccountInfo', [$addr, ['encoding' => 'base64', 'commitment' => 'confirmed']], 'Squads multisig account');
        $v = dig($r, 'result.value');
        if (!$r['ok'] || !$v) {
            return ['ok' => false, 'error' => 'No account at that address.'];
        }
        if ($v['owner'] !== self::PROGRAM) {
            return ['ok' => false, 'error' => 'That address is not a Squads v4 multisig.'];
        }
        $b = base64_decode($v['data'][0]);
        if (substr($b, 0, 8) !== substr(hash('sha256', 'account:Multisig', true), 0, 8)) {
            return ['ok' => false, 'error' => 'That Squads account is not a multisig (maybe a vault or a proposal).'];
        }
        $o = 8 + 32 + 32;
        $threshold = unpack('v', substr($b, $o, 2))[1];
        $o += 2 + 4;
        $lo = unpack('V', substr($b, $o, 4))[1];
        $hi = unpack('V', substr($b, $o + 4, 4))[1];
        $index = $hi * 4294967296 + $lo;
        $o += 8 + 8;
        $o += ord($b[$o]) === 1 ? 33 : 1;
        $o += 1;
        $n = unpack('V', substr($b, $o, 4))[1];
        $o += 4;
        $members = [];
        for ($i = 0; $i < $n; $i++) {
            $members[b58_encode(substr($b, $o, 32))] = ord($b[$o + 32]);
            $o += 33;
        }
        return ['ok' => true, 'threshold' => $threshold, 'transaction_index' => $index, 'members' => $members];
    }

    public static function vault(string $ms, int $index = 0): string
    {
        return Pda::find(['multisig', b58_decode($ms), 'vault', chr($index)], self::PROGRAM)[0];
    }

    public static function transactionPda(string $ms, int $index): string
    {
        return Pda::find(['multisig', b58_decode($ms), 'transaction', Pda::u64le($index)], self::PROGRAM)[0];
    }

    public static function proposalPda(string $ms, int $index): string
    {
        return Pda::find(['multisig', b58_decode($ms), 'transaction', Pda::u64le($index), 'proposal'], self::PROGRAM)[0];
    }

    private static function small(array $bytes): string
    {
        return chr(count($bytes)) . implode('', array_map('chr', $bytes));
    }

    // Compiles Jupiter-style instructions into Squads' TransactionMessage, with
    // address lookup tables. $alts: table address => [addresses].
    public static function compileMessage(array $ixs, string $vault, array $alts): string
    {
        $metas = [$vault => [true, true]];
        $invoked = [];
        foreach ($ixs as $ix) {
            $invoked[$ix['programId']] = true;
            foreach ($ix['accounts'] as $a) {
                $k = $a['pubkey'];
                $s = !empty($a['isSigner']) && $k === $vault;
                $w = !empty($a['isWritable']);
                if (!isset($metas[$k])) {
                    $metas[$k] = [$s, $w];
                } else {
                    $metas[$k][0] = $metas[$k][0] || $s;
                    $metas[$k][1] = $metas[$k][1] || $w;
                }
            }
            if (!isset($metas[$ix['programId']])) {
                $metas[$ix['programId']] = [false, false];
            }
        }
        // Move non-signer, non-invoked accounts into lookup tables where possible.
        $lookups = [];
        $loadedW = [];
        $loadedR = [];
        foreach ($alts as $table => $addrs) {
            $wIdx = [];
            $rIdx = [];
            foreach ($addrs as $i => $addr) {
                if (!isset($metas[$addr]) || $metas[$addr][0] || isset($invoked[$addr]) || $i > 255) {
                    continue;
                }
                if ($metas[$addr][1]) {
                    $wIdx[] = $i;
                    $loadedW[] = $addr;
                } else {
                    $rIdx[] = $i;
                    $loadedR[] = $addr;
                }
                unset($metas[$addr]);
            }
            if ($wIdx || $rIdx) {
                $lookups[] = [$table, $wIdx, $rIdx];
            }
        }
        $g = [[], [], [], []];
        foreach ($metas as $k => $m) {
            $g[$m[0] ? ($m[1] ? 0 : 1) : ($m[1] ? 2 : 3)][] = $k;
        }
        $static = array_merge($g[0], $g[1], $g[2], $g[3]);
        $all = array_merge($static, $loadedW, $loadedR);
        $pos = array_flip($all);
        $out = chr(count($g[0]) + count($g[1])) . chr(count($g[0])) . chr(count($g[2])) . chr(count($static));
        foreach ($static as $k) {
            $out .= b58_decode($k);
        }
        $out .= chr(count($ixs));
        foreach ($ixs as $ix) {
            $idx = [];
            foreach ($ix['accounts'] as $a) {
                $idx[] = $pos[$a['pubkey']];
            }
            $data = base64_decode($ix['data']);
            $out .= chr($pos[$ix['programId']]) . self::small($idx) . pack('v', strlen($data)) . $data;
        }
        $out .= chr(count($lookups));
        foreach ($lookups as $l) {
            $out .= b58_decode($l[0]) . self::small($l[1]) . self::small($l[2]);
        }
        return $out;
    }

    // Returns an unsigned transaction for $member to sign.
    public static function buildProposal(string $ms, string $member, string $inMint, string $outMint, string $amountRaw, string $memo = '', $payer = null): array
    {
        $payer = $payer ?: $member;
        $sol = new Solana(null);
        $m = self::multisig($ms, $sol);
        if (!$m['ok']) {
            return $m;
        }
        if (!isset($m['members'][$member])) {
            return ['ok' => false, 'error' => 'The connected wallet is not a member of this multisig.'];
        }
        if (($m['members'][$member] & 3) !== 3) {
            return ['ok' => false, 'error' => 'This member needs both Initiate and Vote permissions to create and approve the proposal.'];
        }
        $vault = self::vault($ms, 0);
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if (env('JUPITER_API_KEY')) {
            $h[] = 'x-api-key: ' . env('JUPITER_API_KEY');
        }
        $err = 'no route';
        foreach ([32, 22] as $maxAccounts) {
            $q = Http::request('GET', Jupiter::base() . '/quote?' . http_build_query(['inputMint' => $inMint, 'outputMint' => $outMint, 'amount' => $amountRaw, 'slippageBps' => 100, 'maxAccounts' => $maxAccounts]), $h, null, 12);
            $quote = json_decode($q['body'], true);
            if ($q['status'] !== 200 || !isset($quote['outAmount'])) {
                $err = is_array($quote) && isset($quote['error']) ? $quote['error'] : 'HTTP ' . $q['status'];
                continue;
            }
            $si = Http::request('POST', Jupiter::base() . '/swap-instructions', $h, json_enc(['quoteResponse' => $quote, 'userPublicKey' => $vault, 'wrapAndUnwrapSol' => true]), 15);
            $sj = json_decode($si['body'], true);
            if ($si['status'] !== 200 || empty($sj['swapInstruction'])) {
                $err = is_array($sj) && isset($sj['error']) ? $sj['error'] : 'HTTP ' . $si['status'];
                continue;
            }
            $ixs = array_merge(isset($sj['setupInstructions']) ? $sj['setupInstructions'] : [], [$sj['swapInstruction']], !empty($sj['cleanupInstruction']) ? [$sj['cleanupInstruction']] : []);
            $alts = [];
            $tables = isset($sj['addressLookupTableAddresses']) ? $sj['addressLookupTableAddresses'] : [];
            if ($tables) {
                $acc = $sol->rpc('getMultipleAccounts', [$tables, ['encoding' => 'jsonParsed']], 'lookup tables');
                foreach ($tables as $i => $t) {
                    $alts[$t] = (array) dig($acc, 'result.value.' . $i . '.data.parsed.info.addresses', []);
                }
            }
            $message = self::compileMessage($ixs, $vault, $alts);
            $index = $m['transaction_index'] + 1;
            $txPda = self::transactionPda($ms, $index);
            $propPda = self::proposalPda($ms, $index);
            $memoBytes = $memo !== '' ? chr(1) . pack('V', strlen($memo)) . $memo : chr(0);
            $outer = [
                ['program' => self::PROGRAM, 'keys' => [[$ms, false, true], [$txPda, false, true], [$member, true, false], [$payer, true, true], [Solana::SYSTEM, false, false]],
                    'data' => self::disc('vault_transaction_create') . chr(0) . chr(0) . pack('V', strlen($message)) . $message . $memoBytes],
                ['program' => self::PROGRAM, 'keys' => [[$ms, false, false], [$propPda, false, true], [$member, true, false], [$payer, true, true], [Solana::SYSTEM, false, false]],
                    'data' => self::disc('proposal_create') . Pda::u64le($index) . chr(0)],
                ['program' => self::PROGRAM, 'keys' => [[$ms, false, false], [$member, true, true], [$propPda, false, true]],
                    'data' => self::disc('proposal_approve') . chr(0)],
            ];
            $bh = $sol->rpc('getLatestBlockhash', [['commitment' => 'finalized']], 'blockhash');
            $msg = Solana::compileLegacy($outer, $payer, dig($bh, 'result.value.blockhash'));
            $tx = Solana::wrapMessage($msg, []);
            $size = strlen(base64_decode($tx));
            if ($size > 1232) {
                $err = 'The swap route is too large for one transaction (' . $size . ' bytes)';
                continue;
            }
            return ['ok' => true, 'tx' => $tx, 'size' => $size, 'index' => $index, 'vault' => $vault, 'transaction' => $txPda, 'proposal' => $propPda, 'threshold' => $m['threshold'], 'out_amount' => $quote['outAmount'], 'route' => array_map(function ($l) {
                return dig($l, 'swapInfo.label');
            }, isset($quote['routePlan']) ? $quote['routePlan'] : [])];
        }
        return ['ok' => false, 'error' => 'Could not build the swap for the vault: ' . $err];
    }
}
