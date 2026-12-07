<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Money trail: where a wallet's money came from and where it went. Reads the wallet's token
// transfers on Solana from CoinGecko (the last 30 days, newest first, one page), values each
// token at today's CoinGecko onchain price when its pools hold enough money to trust that price,
// and adds the flows up by direction, by token and by the address on the other side. The earliest
// SOL that arrived in the window is shown as the likely funding source of a new wallet.
class Trail
{
    const DAYS = 30;       // CoinGecko's longest window for wallet transfers
    const PAGE = 300;      // CoinGecko's largest page
    const MIN_LIQ = 5000;  // USD in trading pools a token needs before its price is used
    const LEAN = 75;       // percent of the valued money moving one way that counts as mostly in or out
    const TILT = 10;       // points away from an even split that count as more in than out, or the reverse
    const ONE = 50;        // percent of the valued money with one address that counts as concentrated
    const PRICED = 50;     // percent of transfers that must be valued for the totals to speak for the wallet
    const ROWS = 8;
    const MIN_FUND = 0.01; // SOL: smaller incoming SOL is dust, often sent to many wallets, not funding
    const NATIVE = '11111111111111111111111111111111';
    // Tokens worth the same everywhere: priced even when CoinGecko reports little in their pools.
    const MONEY = [Solana::WSOL, Solana::USDC, Solana::USDT];

    public static function meta(): array
    {
        return [
            'kind' => 'trail',
            'label' => 'Money trail',
            'cmd' => 'trail',
            'emoji' => "\u{1F4B8}",
            'mcp' => 'money_trail',
            'needs' => 'wallet',
            'optional' => false,
            'match' => '/\b(?:money trail|follow the money|where (?:did|does) (?:this |the |that )?wallet(?:\'s)? (?:money|sol|funds?) (?:come from|go)|transfer history|wallet transfers|who funded)\b/',
            'plan' => 'Plan: read the wallet\'s token transfers on CoinGecko, value them at today\'s prices, and show where its money came from, where it went and who funded it.',
            'blurb' => 'Where a wallet\'s money came from and where it went: money in and out, the addresses it deals with most, the tokens moved and who sent it its first SOL.',
            'every' => null,
            'example' => '5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1',
        ];
    }

    public static function title(array $T): string
    {
        $a = isset($T['subject']['address']) ? (string) $T['subject']['address'] : '';
        return 'Money trail, ' . ($a !== '' ? short_addr($a) . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    // The wallet address from the agent's options, or null.
    public static function address(array $opt)
    {
        foreach (['address', 'arg'] as $k) {
            $v = isset($opt[$k]) ? trim((string) $opt[$k]) : '';
            if ($v !== '' && is_sol_address($v)) {
                return $v;
            }
        }
        return null;
    }

    // A plain reason why the address is not a wallet (a token, a token account or a program), or null.
    public static function notWallet(Ctx $ctx, string $addr)
    {
        $r = $ctx->sol->rpc('getAccountInfo', [$addr, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'What kind of account the address is', 300);
        if (!$r['ok']) {
            return null;
        }
        $v = dig($r['result'], 'value');
        if (!is_array($v)) {
            return null;
        }
        $type = (string) dig($v, 'data.parsed.type', '');
        if ($type === 'mint') {
            return 'This address is a token, not a wallet. Run a token check on it, or paste a wallet address.';
        }
        $owner = (string) dig($v, 'data.parsed.info.owner', '');
        if ($type === 'account' && $owner !== '') {
            return 'This address is a token account, the box that holds one token for a wallet. The wallet that owns it is ' . $owner . '. Paste that address instead.';
        }
        if (!empty($v['executable'])) {
            return 'This address is a program on Solana, not a wallet.';
        }
        return null;
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();
        $addr = self::address($opt);
        if ($addr === null) {
            return ['ok' => false, 'error' => 'Money trail needs a Solana wallet address, for example ' . self::meta()['example'] . '.'];
        }
        $subject = ['address' => $addr, 'name' => 'Wallet ' . short_addr($addr), 'symbol' => 'WALLET', 'image' => null, 'mint' => null];

        $s = $ctx->begin('fetch', 'Checking that the address is a wallet');
        $bad = self::notWallet($ctx, $addr);
        if ($bad !== null) {
            $ctx->end($s, 'error', 'Not a wallet');
            return ['ok' => false, 'error' => $bad];
        }
        $ctx->end($s, 'ok', 'Wallet ' . short_addr($addr));

        $s = $ctx->begin('fetch', 'Reading the wallet\'s transfers from CoinGecko, newest first');
        $r = $ctx->cg->get(['path' => '/onchain/networks/solana/wallets/' . $addr . '/transfers', 'params' => ['per_page' => self::PAGE, 'from' => gmdate('Y-m-d\TH:i', $now - self::DAYS * 86400 + 3600), 'to' => gmdate('Y-m-d\TH:i', $now)], 'ttl' => 120, 'label' => 'Wallet token transfers, last 30 days', 'docs' => 'wallet-token-transfers']);
        if (!$r['ok']) {
            $ctx->end($s, 'error', 'No answer: ' . $r['error']);
            return ['ok' => false, 'error' => in_array($r['status'], [400, 404], true) ? 'CoinGecko has no transfer history for this address.' : 'CoinGecko did not return the wallet\'s transfers: ' . $r['error']];
        }
        $tc = $r['call'];
        $more = (bool) dig($r['json'], 'meta.next_cursor');
        $rows = [];
        foreach ((array) dig($r['json'], 'data', []) as $i => $d) {
            $a = isset($d['attributes']) && is_array($d['attributes']) ? $d['attributes'] : null;
            if (!$a) {
                continue;
            }
            $amt = num(isset($a['amount']) ? $a['amount'] : null);
            $ts = isset($a['block_timestamp']) ? strtotime((string) $a['block_timestamp']) : false;
            $dir = isset($a['direction']) ? (string) $a['direction'] : '';
            $tok = isset($a['token_address']) ? (string) $a['token_address'] : '';
            if ($amt === null || $amt <= 0 || !$ts || !in_array($dir, ['in', 'out'], true) || $tok === '') {
                continue;
            }
            $mint = $tok === self::NATIVE ? Solana::WSOL : $tok;
            $sym = trim((string) (isset($a['symbol']) ? $a['symbol'] : ''));
            $other = (string) ($dir === 'in' ? (isset($a['from_address']) ? $a['from_address'] : '') : (isset($a['to_address']) ? $a['to_address'] : ''));
            $rows[] = [
                'i' => $i, 'dir' => $dir, 'mint' => $mint, 'amount' => $amt, 'ts' => (int) $ts, 'other' => $other === $addr ? '' : $other,
                'tx' => (string) (isset($a['tx_hash']) ? $a['tx_hash'] : ''),
                'symbol' => $mint === Solana::WSOL ? 'SOL' : mb_substr($sym !== '' ? $sym : short_addr($mint), 0, 16),
                'name' => $mint === Solana::WSOL ? 'Solana' : trim((string) (isset($a['name']) ? $a['name'] : '')),
                'usd' => null,
            ];
        }
        $ctx->end($s, 'ok', count($rows) . ' transfers read' . ($more ? ', more exist' : ''));
        $data = ['at' => $now, 'address' => $addr, 'empty' => false, 'capped' => $more, 'tables' => [], 'charts' => []];
        if (!$rows) {
            $data['empty'] = true;
            return ['ok' => true, 'empty' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
        }
        $last = count($rows) - 1;

        // Prices: CoinGecko onchain prices for the tokens moved, most moved first.
        $s = $ctx->begin('fetch', 'Valuing the tokens moved at CoinGecko onchain prices');
        $cnt = [];
        foreach ($rows as $x) {
            if (is_sol_address($x['mint'])) {
                $cnt[$x['mint']] = (isset($cnt[$x['mint']]) ? $cnt[$x['mint']] : 0) + 1;
            }
        }
        arsort($cnt);
        $mints = array_slice(array_keys($cnt), 0, 60);
        $specs = [];
        foreach (array_chunk($mints, 30) as $k => $chunk) {
            $specs['p' . $k] = ['label' => 'Onchain prices of the tokens moved' . ($k ? ', second batch' : '')] + CoinGecko::sOnchainPrice($chunk);
        }
        $info = array_slice($mints, 0, 30);
        $specs['info'] = ['path' => '/onchain/networks/solana/tokens/multi/' . implode(',', $info), 'ttl' => 600, 'label' => 'Names and logos of the tokens moved', 'docs' => 'tokens-data-contract-addresses'];
        $pr = $ctx->cg->batch($specs);
        $px = [];
        foreach (array_chunk($mints, 30) as $k => $chunk) {
            $p = $pr['p' . $k];
            if (!$p['ok']) {
                continue;
            }
            foreach ($chunk as $m) {
                $v = num(dig($p['json'], 'data.attributes.token_prices.' . $m));
                $liq = num(dig($p['json'], 'data.attributes.total_reserve_in_usd.' . $m));
                if ($v !== null && $v > 0 && (in_array($m, self::MONEY, true) || ($liq !== null && $liq >= self::MIN_LIQ))) {
                    $px[$m] = ['v' => (float) $v, 'call' => $p['call'], 'e' => null];
                }
            }
        }
        $meta = [];
        if ($pr['info']['ok']) {
            foreach ((array) dig($pr['info']['json'], 'data', []) as $t) {
                $m = (string) dig($t, 'attributes.address', '');
                if ($m !== '') {
                    $img = dig($t, 'attributes.image_url');
                    $meta[$m] = ['symbol' => trim((string) dig($t, 'attributes.symbol', '')), 'name' => trim((string) dig($t, 'attributes.name', '')), 'image' => is_string($img) && strpos($img, 'missing') === false ? $img : null];
                }
            }
        }
        $sym = function ($m, $fallback) use ($meta) {
            if ($m === Solana::WSOL) {
                return 'SOL';
            }
            return isset($meta[$m]) && $meta[$m]['symbol'] !== '' ? mb_substr($meta[$m]['symbol'], 0, 16) : $fallback;
        };
        $priceE = function ($m, $symbol) use ($L, &$px) {
            if (!isset($px[$m])) {
                return null;
            }
            if ($px[$m]['e'] === null) {
                $px[$m]['e'] = $L->add($px[$m]['call'], $symbol . ': price now', $px[$m]['v'], 'usd', 'data.attributes.token_prices.' . $m);
            }
            return $px[$m]['e'];
        };
        $valued = 0;
        foreach ($rows as $k => $x) {
            $rows[$k]['symbol'] = $sym($x['mint'], $x['symbol']);
            if (isset($px[$x['mint']])) {
                $rows[$k]['usd'] = $x['amount'] * $px[$x['mint']]['v'];
                $valued++;
            }
        }
        $ctx->end($s, 'ok', count($px) . ' of ' . count($cnt) . ' tokens have a price CoinGecko backs with at least 5,000 USD in pools');

        // Totals.
        $s = $ctx->begin('score', 'Adding up money in and out, by token and by address');
        $in = 0.0;
        $out = 0.0;
        $nIn = 0;
        $nOut = 0;
        $priceIds = [];
        foreach ($rows as $x) {
            if ($x['dir'] === 'in') {
                $nIn++;
            } else {
                $nOut++;
            }
            if ($x['usd'] !== null) {
                $priceIds[$x['mint']] = $priceE($x['mint'], $x['symbol']);
                if ($x['dir'] === 'in') {
                    $in += $x['usd'];
                } else {
                    $out += $x['usd'];
                }
            }
        }
        $priceIds = array_values(array_filter($priceIds));
        $src = ['call' => $tc, 'path' => 'data[*].attributes.amount'];
        $f['n'] = $L->derive('Transfers read', count($rows), 'count', 'Transfers in CoinGecko\'s answer, newest first', [], ['call' => $tc, 'path' => 'data[*]']);
        $f['n_in'] = $L->derive('Transfers in', $nIn, 'count', 'Transfers read with direction in', [], ['call' => $tc, 'path' => 'data[*].attributes.direction']);
        $f['n_out'] = $L->derive('Transfers out', $nOut, 'count', 'Transfers read with direction out', [], ['call' => $tc, 'path' => 'data[*].attributes.direction']);
        $f['newest'] = $L->add($tc, 'Newest transfer read', $rows[0]['ts'], 'time', 'data[' . $rows[0]['i'] . '].attributes.block_timestamp');
        $f['oldest'] = $L->add($tc, 'Oldest transfer read', $rows[$last]['ts'], 'time', 'data[' . $rows[$last]['i'] . '].attributes.block_timestamp');
        $f['span'] = $L->derive('Time covered by the transfers read', round(($rows[0]['ts'] - $rows[$last]['ts']) / 3600, 2), 'hours', 'Newest transfer time minus oldest transfer time', [$f['newest'], $f['oldest']]);
        $f['valued'] = $L->derive('Transfers valued', $valued, 'count', 'Transfers of tokens with a CoinGecko onchain price and at least 5,000 USD in pools (SOL, USDC and USDT always count)', $priceIds, $src);
        $f['tokens'] = $L->derive('Different tokens moved', count($cnt), 'count', 'Distinct token addresses in the transfers read', [], ['call' => $tc, 'path' => 'data[*].attributes.token_address']);
        $f['in_usd'] = $L->derive('Money received', round($in, 2), 'usd_c', 'Sum of incoming transfers, each amount times today\'s CoinGecko onchain price', $priceIds, $src);
        $f['out_usd'] = $L->derive('Money sent', round($out, 2), 'usd_c', 'Sum of outgoing transfers, each amount times today\'s CoinGecko onchain price', $priceIds, $src);
        $flow = $in + $out;
        if ($flow > 0) {
            $f['in_share'] = $L->derive('Share of the valued money that came in', round($in / $flow * 100, 2), 'pct_abs', 'Money received divided by money received plus money sent', [$f['in_usd'], $f['out_usd']]);
            $f['out_share'] = $L->derive('Share of the valued money that went out', round($out / $flow * 100, 2), 'pct_abs', 'Money sent divided by money received plus money sent', [$f['in_usd'], $f['out_usd']]);
            $f['gap'] = $L->derive('Difference between money received and money sent', round(abs($in - $out), 2), 'usd_c', 'Money received minus money sent, without the sign', [$f['in_usd'], $f['out_usd']]);
        }

        // The addresses on the other side.
        $cps = [];
        foreach ($rows as $x) {
            if ($x['other'] === '') {
                continue;
            }
            $o = $x['other'];
            if (!isset($cps[$o])) {
                $cps[$o] = ['addr' => $o, 'i' => $x['i'], 'field' => $x['dir'] === 'in' ? 'from_address' : 'to_address', 'in' => 0.0, 'out' => 0.0, 'n' => 0, 'n_in' => 0, 'n_out' => 0, 'last' => $x['ts']];
            }
            $cps[$o]['n']++;
            $cps[$o][$x['dir'] === 'in' ? 'n_in' : 'n_out']++;
            if ($x['usd'] !== null) {
                $cps[$o][$x['dir']] += $x['usd'];
            }
            $cps[$o]['last'] = max($cps[$o]['last'], $x['ts']);
        }
        $f['cps'] = $L->derive('Different addresses on the other side', count($cps), 'count', 'Distinct senders and receivers other than the wallet itself', [], ['call' => $tc, 'path' => 'data[*].attributes.from_address, to_address']);
        uasort($cps, function ($a, $b) {
            $x = ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']);
            return $x !== 0 ? $x : $b['n'] <=> $a['n'];
        });
        $top = [];
        $rank = 0;
        foreach (array_slice($cps, 0, self::ROWS, true) as $o => $c) {
            $rank++;
            $c['rank'] = $rank;
            $c['e_addr'] = $L->add($tc, 'Address ' . $rank . ' on the other side', $o, 'address', 'data[' . $c['i'] . '].attributes.' . $c['field']);
            $c['e_in'] = $L->derive('Money received from address ' . $rank, round($c['in'], 2), 'usd_c', 'Sum of valued transfers from this address', $priceIds, ['call' => $tc, 'path' => 'data[*].attributes.from_address']);
            $c['e_out'] = $L->derive('Money sent to address ' . $rank, round($c['out'], 2), 'usd_c', 'Sum of valued transfers to this address', $priceIds, ['call' => $tc, 'path' => 'data[*].attributes.to_address']);
            $c['e_n'] = $L->derive('Transfers with address ' . $rank, $c['n'], 'count', 'Transfers read to or from this address', [], ['call' => $tc, 'path' => 'data[*].attributes.from_address, to_address']);
            $c['e_share'] = $flow > 0 ? $L->derive('Share of the valued money moved with address ' . $rank, round(($c['in'] + $c['out']) / $flow * 100, 2), 'pct_abs', 'Money in and out with this address divided by all valued money in and out', [$c['e_in'], $c['e_out'], $f['in_usd'], $f['out_usd']]) : null;
            $top[] = $c;
        }

        // Tokens moved.
        $toks = [];
        foreach ($rows as $x) {
            $m = $x['mint'];
            if (!isset($toks[$m])) {
                $toks[$m] = ['mint' => $m, 'symbol' => $x['symbol'], 'name' => $m === Solana::WSOL ? 'Solana' : (isset($meta[$m]) && $meta[$m]['name'] !== '' ? $meta[$m]['name'] : $x['name']), 'image' => isset($meta[$m]) ? $meta[$m]['image'] : null, 'a_in' => 0.0, 'a_out' => 0.0, 'in' => 0.0, 'out' => 0.0, 'n' => 0, 'priced' => isset($px[$m])];
            }
            $toks[$m]['n']++;
            $toks[$m][$x['dir'] === 'in' ? 'a_in' : 'a_out'] += $x['amount'];
            if ($x['usd'] !== null) {
                $toks[$m][$x['dir']] += $x['usd'];
            }
        }
        uasort($toks, function ($a, $b) {
            $x = ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']);
            return $x !== 0 ? $x : $b['n'] <=> $a['n'];
        });
        $tokTop = [];
        foreach (array_slice($toks, 0, self::ROWS, true) as $m => $t) {
            $L->prefix = Token::stripNums($t['symbol']) . ': ';
            $pe = $priceE($m, $t['symbol']);
            $t['e_ain'] = $t['a_in'] > 0 ? $L->derive('amount received', round($t['a_in'], 6), 'amount', 'Sum of incoming transfer amounts of this token', [], $src) : null;
            $t['e_aout'] = $t['a_out'] > 0 ? $L->derive('amount sent', round($t['a_out'], 6), 'amount', 'Sum of outgoing transfer amounts of this token', [], $src) : null;
            $t['e_in'] = $t['priced'] && $t['a_in'] > 0 ? $L->derive('value received', round($t['in'], 2), 'usd_c', 'Amount received times today\'s CoinGecko onchain price', [$t['e_ain'], $pe]) : null;
            $t['e_out'] = $t['priced'] && $t['a_out'] > 0 ? $L->derive('value sent', round($t['out'], 2), 'usd_c', 'Amount sent times today\'s CoinGecko onchain price', [$t['e_aout'], $pe]) : null;
            $L->prefix = '';
            $tokTop[] = $t;
        }

        // The largest valued transfers.
        $big = array_values(array_filter($rows, function ($x) {
            return $x['usd'] !== null && $x['usd'] >= 1;
        }));
        usort($big, function ($a, $b) {
            return $b['usd'] <=> $a['usd'];
        });
        $bigTop = [];
        foreach (array_slice($big, 0, self::ROWS) as $k => $x) {
            $n = $k + 1;
            $x['e_amt'] = $L->add($tc, 'Large transfer ' . $n . ': amount of ' . Token::stripNums($x['symbol']), $x['amount'], 'amount', 'data[' . $x['i'] . '].attributes.amount');
            $x['e_usd'] = $L->derive('Large transfer ' . $n . ': value', round($x['usd'], 2), 'usd_c', 'Amount times today\'s CoinGecko onchain price', [$x['e_amt'], $priceE($x['mint'], $x['symbol'])]);
            $x['e_at'] = $L->add($tc, 'Large transfer ' . $n . ': time', $x['ts'], 'time', 'data[' . $x['i'] . '].attributes.block_timestamp');
            $bigTop[] = $x;
        }

        // The earliest SOL that arrived in the window: who most likely funded a new wallet.
        $fund = null;
        for ($k = $last; $k >= 0; $k--) {
            if ($rows[$k]['dir'] === 'in' && $rows[$k]['mint'] === Solana::WSOL && $rows[$k]['other'] !== '' && $rows[$k]['amount'] >= self::MIN_FUND) {
                $fund = $rows[$k];
                break;
            }
        }
        if ($fund) {
            $f['fund_amt'] = $L->add($tc, 'Earliest SOL received in the window', $fund['amount'], 'sol', 'data[' . $fund['i'] . '].attributes.amount');
            $f['fund_from'] = $L->add($tc, 'Sender of the earliest SOL received', $fund['other'], 'address', 'data[' . $fund['i'] . '].attributes.from_address');
            $f['fund_at'] = $L->add($tc, 'Time of the earliest SOL received', $fund['ts'], 'time', 'data[' . $fund['i'] . '].attributes.block_timestamp');
        }
        $ctx->end($s, 'ok', count($cps) . ' addresses on the other side, ' . count($toks) . ' tokens');

        // Checks.
        $checks = [];
        if ($flow <= 0) {
            $checks[] = Risk::check('flow', 'Money in and money out', 'unknown', 'None of the tokens moved has a price CoinGecko backs with enough money in trading pools, so the flow could not be valued.', [$f['n']]);
        } elseif ($L->v($f['out_share']) >= self::LEAN) {
            $checks[] = Risk::check('flow', 'Money in and money out', 'warn', 'Money mostly leaving: ' . $L->t($f['out_share']) . ' of the valued money went out. It sent ' . $L->t($f['out_usd']) . ' and received ' . $L->t($f['in_usd']) . '.', [$f['out_share'], $f['out_usd'], $f['in_usd']]);
        } elseif ($L->v($f['in_share']) >= self::LEAN) {
            $checks[] = Risk::check('flow', 'Money in and money out', 'pass', 'Money mostly arriving: ' . $L->t($f['in_share']) . ' of the valued money came in. It received ' . $L->t($f['in_usd']) . ' and sent ' . $L->t($f['out_usd']) . '.', [$f['in_share'], $f['in_usd'], $f['out_usd']]);
        } elseif (abs($L->v($f['in_share']) - 50) >= self::TILT) {
            $outMore = $out > $in;
            $checks[] = Risk::check('flow', 'Money in and money out', 'pass', ($outMore ? 'More money left than arrived' : 'More money arrived than left') . ': it ' . ($outMore ? 'sent ' . $L->t($f['out_usd']) . ' and received ' . $L->t($f['in_usd']) : 'received ' . $L->t($f['in_usd']) . ' and sent ' . $L->t($f['out_usd'])) . ', a difference of ' . $L->t($f['gap']) . '.', [$f['in_usd'], $f['out_usd'], $f['gap']]);
        } else {
            $checks[] = Risk::check('flow', 'Money in and money out', 'pass', 'Money in and out is about even. It received ' . $L->t($f['in_usd']) . ' and sent ' . $L->t($f['out_usd']) . '.', [$f['in_usd'], $f['out_usd']]);
        }
        if ($top && $top[0]['e_share'] !== null) {
            $c = $top[0];
            if ($L->v($c['e_share']) >= self::ONE) {
                $checks[] = Risk::check('counterparty', 'Who it moves money with', 'warn', 'One address, ' . self::a($c['addr']) . ' ' . self::cite($c['e_addr']) . ', handled ' . $L->t($c['e_share']) . ' of the valued money. Find out who it is before you read much into this wallet.', [$c['e_addr'], $c['e_share']]);
            } else {
                $checks[] = Risk::check('counterparty', 'Who it moves money with', 'pass', 'Spread over ' . $L->t($f['cps']) . ' addresses. The largest, ' . self::a($c['addr']) . ' ' . self::cite($c['e_addr']) . ', handled ' . $L->t($c['e_share']) . ' of the valued money.', [$f['cps'], $c['e_addr'], $c['e_share']]);
            }
        }
        $share = $valued / count($rows) * 100;
        $f['valued_share'] = $L->derive('Share of transfers valued', round($share, 2), 'pct_abs', 'Transfers valued divided by transfers read', [$f['valued'], $f['n']]);
        $checks[] = Risk::check('priced', 'Tokens with a trusted price', $share >= self::PRICED ? 'pass' : 'warn', $L->t($f['valued']) . ' of the ' . $L->t($f['n']) . ' transfers moved tokens with a trusted CoinGecko price. ' . ($valued < count($rows) ? 'The rest moved tokens with less than ⟦5,000 USD⟧ in their trading pools or no price at all, often spam sent to many wallets, so they are counted but not valued.' : 'Every transfer could be valued.'), [$f['valued'], $f['n']]);

        // Tables.
        $cell = function ($id) {
            return $id ? ['e' => $id] : 'n/a';
        };
        $rowsC = [];
        foreach ($top as $c) {
            $rowsC[] = [
                ['addr' => $c['addr']],
                $cell($c['e_in']),
                $cell($c['e_out']),
                $cell($c['e_n']),
                ['t' => ago($c['last'])],
                ['href' => '/?kind=wallet&address=' . $c['addr'], 't' => 'Scan wallet'],
            ];
        }
        $data['tables'][] = [
            'title' => 'Addresses it moves money with most',
            'sub' => 'By value moved at today\'s CoinGecko prices. An address can be a person, an exchange, an app or a trading pool.',
            'call' => $tc,
            'cols' => ['Address', ['t' => 'Money in', 'num' => true], ['t' => 'Money out', 'num' => true], ['t' => 'Transfers', 'num' => true], ['t' => 'Last', 'hide' => true], ['t' => 'Action']],
            'rows' => $rowsC,
        ];
        $rowsB = [];
        foreach ($bigTop as $x) {
            $rowsB[] = [
                ['href' => Solana::explorerTx($x['tx'], 'mainnet-beta'), 't' => ago($x['ts']), 'sub' => gmdate('M j, H:i', $x['ts']) . ' UTC'],
                ['t' => $x['dir'] === 'in' ? 'In' : 'Out'],
                ['tok' => ['symbol' => $x['symbol'], 'name' => isset($toks[$x['mint']]) ? $toks[$x['mint']]['name'] : '', 'image' => isset($toks[$x['mint']]) ? $toks[$x['mint']]['image'] : null]],
                ['e' => $x['e_amt']],
                ['e' => $x['e_usd']],
                $x['other'] !== '' ? ['addr' => $x['other']] : '',
            ];
        }
        if ($rowsB) {
            $data['tables'][] = [
                'title' => 'Largest transfers',
                'sub' => 'Valued at today\'s CoinGecko onchain price. Tap the time to open the transaction.',
                'call' => $tc,
                'cols' => ['When', 'Direction', 'Token', ['t' => 'Amount', 'num' => true], ['t' => 'Value now', 'num' => true], ['t' => 'Other side', 'hide' => true]],
                'rows' => $rowsB,
            ];
        }
        $rowsT = [];
        foreach ($tokTop as $t) {
            $rowsT[] = [
                ['tok' => ['symbol' => $t['symbol'], 'name' => $t['name'], 'image' => $t['image']]],
                $t['e_ain'] ? ['e' => $t['e_ain']] : '',
                $t['e_aout'] ? ['e' => $t['e_aout']] : '',
                $t['e_in'] ? ['e' => $t['e_in']] : ($t['priced'] ? '' : 'Not valued'),
                $t['e_out'] ? ['e' => $t['e_out']] : ($t['priced'] ? '' : 'Not valued'),
                in_array($t['mint'], self::MONEY, true) ? '' : ['run' => $t['mint'], 't' => 'Check'],
            ];
        }
        $data['tables'][] = [
            'title' => 'Tokens moved',
            'sub' => 'Amounts received and sent, and their value at today\'s CoinGecko onchain price.',
            'call' => $tc,
            'cols' => ['Token', ['t' => 'Received', 'num' => true], ['t' => 'Sent', 'num' => true], ['t' => 'Value in', 'num' => true, 'hide' => true], ['t' => 'Value out', 'num' => true, 'hide' => true], ['t' => 'Action']],
            'rows' => $rowsT,
        ];

        $data['top'] = $top;
        $data['tokens'] = $tokTop;
        $data['big'] = $bigTop;
        $data['fund'] = $fund ? ['addr' => $fund['other'], 'ts' => $fund['ts']] : null;
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $has = function ($k) use ($L, $f) {
            return isset($f[$k]) && $L->has($f[$k]);
        };
        if (!empty($d['empty'])) {
            return ['summary' => 'CoinGecko shows **no token transfers** for this wallet in the last ⟦30 days⟧. It may be new, unused or only used on other networks.', 'sections' => [self::howTo()]];
        }
        $p = [];
        if (!empty($d['capped'])) {
            $p[] = 'In its latest ' . $t('n') . ' transfers, from ' . $t('oldest') . ' to ' . $t('newest') . ', this wallet received **' . $t('in_usd') . '** and sent **' . $t('out_usd') . '**, valued at today\'s CoinGecko prices.';
            $p[] = 'The wallet is busy, so these cover only the last ' . $t('span') . '.';
        } else {
            $p[] = 'Over the last ⟦30 days⟧ CoinGecko shows ' . $t('n') . ' transfers for this wallet, from ' . $t('oldest') . ' to ' . $t('newest') . '. It received **' . $t('in_usd') . '** and sent **' . $t('out_usd') . '**, valued at today\'s CoinGecko prices.';
        }
        if ($has('out_share') && $L->v($f['out_share']) >= self::LEAN) {
            $p[] = '**Money mostly leaving**: ' . $t('out_share') . ' of the valued money went out.';
        } elseif ($has('in_share') && $L->v($f['in_share']) >= self::LEAN) {
            $p[] = '**Money mostly arriving**: ' . $t('in_share') . ' of the valued money came in.';
        }
        if ($has('fund_amt') && empty($d['capped'])) {
            $p[] = 'The earliest SOL to arrive in the last ⟦30 days⟧ was ' . $t('fund_amt') . ' from ' . self::a($d['fund']['addr']) . ' ' . self::cite($f['fund_from']) . ' at ' . $t('fund_at') . '; if the wallet is new, that address probably funded it.';
        }
        if (!empty($d['top']) && $d['top'][0]['e_share'] !== null) {
            $c = $d['top'][0];
            $p[] = 'It moves the most money with ' . self::a($c['addr']) . ' ' . self::cite($c['e_addr']) . ', ' . $L->t($c['e_share']) . ' of the valued total.';
        }
        $sections = [];

        // Where the money came from and went.
        $from = array_values(array_filter($d['top'], function ($c) {
            return $c['in'] >= 1;
        }));
        usort($from, function ($a, $b) {
            return $b['in'] <=> $a['in'];
        });
        $lines = [];
        foreach (array_slice($from, 0, 5) as $c) {
            $lines[] = '- ' . self::a($c['addr']) . ' ' . self::cite($c['e_addr']) . ' sent the wallet ' . $L->t($c['e_in']) . '; they made ' . $L->t($c['e_n']) . ($c['n'] === 1 ? ' transfer' : ' transfers') . ' between them in all.';
        }
        if ($has('fund_amt')) {
            $lines[] = '- First SOL in the window: ' . $t('fund_amt') . ' from ' . self::a($d['fund']['addr']) . ' ' . self::cite($f['fund_from']) . ' at ' . $t('fund_at') . '. If this wallet is new, that address probably funded it' . (!empty($d['capped']) ? ', but this busy wallet\'s window is short, so it may be older' : '') . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Where the money came from', 'md' => implode("\n", $lines)];
        }
        $to = array_values(array_filter($d['top'], function ($c) {
            return $c['out'] >= 1;
        }));
        usort($to, function ($a, $b) {
            return $b['out'] <=> $a['out'];
        });
        $lines = [];
        foreach (array_slice($to, 0, 5) as $c) {
            $lines[] = '- ' . self::a($c['addr']) . ' ' . self::cite($c['e_addr']) . ' received ' . $L->t($c['e_out']) . ' from the wallet; they made ' . $L->t($c['e_n']) . ($c['n'] === 1 ? ' transfer' : ' transfers') . ' between them in all.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Where the money went', 'md' => implode("\n", $lines)];
        }

        // Tokens moved.
        $lines = [];
        foreach (array_slice($d['tokens'], 0, 6) as $tk) {
            $bits = [];
            if ($tk['e_ain']) {
                $bits[] = 'received ' . $L->t($tk['e_ain']) . ($tk['e_in'] && $tk['in'] >= 0.01 ? ' (' . $L->t($tk['e_in']) . ')' : '');
            }
            if ($tk['e_aout']) {
                $bits[] = 'sent ' . $L->t($tk['e_aout']) . ($tk['e_out'] && $tk['out'] >= 0.01 ? ' (' . $L->t($tk['e_out']) . ')' : '');
            }
            $lines[] = '- **' . Token::stripNums($tk['symbol']) . '**: ' . implode(', ', $bits) . ($tk['priced'] ? '.' : '. Not valued: too little money in its trading pools.');
        }
        if ($lines) {
            $sections[] = ['title' => 'Tokens moved', 'md' => 'Across ' . $t('tokens') . ' different tokens. The largest by value:' . "\n\n" . implode("\n", $lines)];
        }
        $sections[] = self::howTo();
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    private static function howTo(): array
    {
        return ['title' => 'How to read the money trail', 'md' => implode("\n", [
            '- Values use today\'s CoinGecko onchain price, not the price on the day of the transfer.',
            '- A token is valued only when its trading pools hold at least ⟦5,000 USD⟧. Tokens below that, often spam sent to many wallets, are counted but not valued.',
            '- The address on the other side can be a person, an exchange, an app or a trading pool. A swap shows up as one transfer out and one transfer in.',
            '- The likely funder is the first address that sent at least ⟦0.01 SOL⟧ in the window. Tinier SOL transfers are dust, often sent to many wallets.',
            '- CoinGecko returns up to ⟦300⟧ transfers from the last ⟦30 days⟧, newest first. For a busy wallet that covers a shorter time.',
            '- Scan any address in the tables with Wallet scan to see what it holds.',
        ])];
    }

    // An address in prose, quoted so its characters are never read as a figure.
    private static function a(string $addr): string
    {
        return '⟪' . short_addr($addr) . '⟫';
    }

    private static function cite($id): string
    {
        return $id ? '[' . $id . ']' : '';
    }
}
