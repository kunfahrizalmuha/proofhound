<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Demo;
use Proofhound\Http;
use Proofhound\Jupiter;
use Proofhound\Ledger;
use Proofhound\Resolver;
use Proofhound\Risk;
use Proofhound\Solana;

// A guarded swap for the visitor's account. Demo mode: a real Jupiter quote settled here as a
// dry run, nothing signed or sent. Mainnet mode: the same checks, then Jupiter builds the
// transaction for the user's own wallet to sign; Proofhound never holds a user key.
class Swap
{
    const MAX_IMPACT = 3.0;
    const BLOCK_IMPACT = 8.0;
    const MIN_GAP = -3.0;
    const BLOCK_GAP = -8.0;

    public static function meta(): array
    {
        return [
            'kind' => 'swap', 'label' => 'Swap', 'hidden' => true, 'needs' => 'none', 'optional' => true,
            'plan' => 'Plan: price both tokens on CoinGecko, quote the exact order on Jupiter, check the token being bought, then settle the dry run or build the transaction for your wallet.',
            'blurb' => 'A guarded swap for your practice account or your own wallet.', 'cmd' => 'swap', 'mcp' => 'swap', 'emoji' => "\u{1F501}", 'every' => null,
        ];
    }

    public static function asset(Ctx $ctx, string $q)
    {
        $q = trim(preg_replace('/^\$/', '', $q));
        $u = strtoupper($q);
        if ($u === 'SOL' || $u === 'WSOL' || $q === Solana::WSOL) {
            return ['mint' => Solana::WSOL, 'symbol' => 'SOL'];
        }
        if ($u === 'USDC' || $q === Solana::USDC) {
            return ['mint' => Solana::USDC, 'symbol' => 'USDC'];
        }
        if ($u === 'USDT' || $q === Solana::USDT) {
            return ['mint' => Solana::USDT, 'symbol' => 'USDT'];
        }
        if (is_sol_address($q)) {
            return ['mint' => $q, 'symbol' => ''];
        }
        if ($q === '') {
            return null;
        }
        $t = Resolver::resolveTerm($q, $ctx);
        if ($t['type'] === 'choose') {
            return ['mint' => $t['options'][0]['mint'], 'symbol' => strtoupper((string) $t['options'][0]['symbol'])];
        }
        return $t['type'] === 'token' ? ['mint' => $t['mint'], 'symbol' => strtoupper(isset($t['symbol']) ? (string) $t['symbol'] : '')] : null;
    }

    private static function isBase(string $mint): bool
    {
        return in_array($mint, [Solana::WSOL, Solana::USDC, Solana::USDT], true);
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $client = isset($opt['client']) ? (string) $opt['client'] : '';
        $mode = isset($opt['mode']) && $opt['mode'] === 'mainnet' ? 'mainnet' : 'demo';
        $account = isset($opt['account']) ? (string) $opt['account'] : '';
        $actor = isset($opt['actor']) ? (string) $opt['actor'] : 'you';
        $amount = isset($opt['amount']) ? (float) $opt['amount'] : 0.0;
        $s = $ctx->begin('plan', 'Reading the order');
        $in = self::asset($ctx, isset($opt['in']) ? (string) $opt['in'] : '');
        $out = self::asset($ctx, isset($opt['out']) ? (string) $opt['out'] : '');
        $err = null;
        if (!$in || !$out) {
            $err = 'Name both tokens of the swap, for example 1 SOL to BONK.';
        } elseif ($in['mint'] === $out['mint']) {
            $err = 'The two sides of the swap are the same token.';
        } elseif ($amount <= 0) {
            $err = 'Give an amount greater than zero.';
        } elseif ($mode === 'demo' && ($client === '' || !Demo::has($client))) {
            $err = 'Open a practice account first.';
        } elseif ($mode === 'mainnet' && !is_sol_address($account)) {
            $err = 'Connect or create a wallet to swap on mainnet.';
        }
        if (!$err && $mode === 'demo') {
            $have = Demo::amountOf($client, $in['mint']);
            if ($have + 1e-9 < $amount) {
                $err = 'The practice account holds ' . rtrim(rtrim(number_format($have, 6, '.', ''), '0'), '.') . ' ' . ($in['symbol'] ?: 'of that token') . ', less than the order.';
            }
        }
        if ($err) {
            $ctx->end($s, 'error', $err);
            return ['ok' => false, 'error' => $err];
        }
        $ctx->end($s, 'ok', ($mode === 'demo' ? 'Practice account, dry run' : 'Mainnet, for wallet ' . short_addr($account)));

        // Both tokens on CoinGecko: price, decimals, liquidity.
        $s = $ctx->begin('fetch', 'Pricing both tokens on CoinGecko');
        $r = $ctx->cg->get(CoinGecko::sTokensMulti([$in['mint'], $out['mint']]));
        $meta = [];
        if ($r['ok']) {
            foreach ((array) dig($r['json'], 'data', []) as $i => $t) {
                $a = $t['attributes'];
                $meta[$a['address']] = ['i' => $i, 'symbol' => strtoupper((string) $a['symbol']), 'name' => $a['name'], 'decimals' => (int) $a['decimals'], 'image' => isset($a['image_url']) && $a['image_url'] !== 'missing.png' ? $a['image_url'] : null, 'price' => num($a['price_usd']), 'liq' => num($a['total_reserve_in_usd'])];
            }
        }
        foreach (['in' => &$in, 'out' => &$out] as $side => &$x) {
            $m = isset($meta[$x['mint']]) ? $meta[$x['mint']] : null;
            if (!$m) {
                $ctx->end($s, 'error', 'CoinGecko has no data for one side of the swap');
                return ['ok' => false, 'error' => 'CoinGecko has no onchain data for ' . short_addr($x['mint']) . ', so it cannot be priced.'];
            }
            $x = ['mint' => $x['mint'], 'symbol' => $x['symbol'] ?: $m['symbol'], 'name' => $m['name'], 'decimals' => $m['decimals'], 'image' => $m['image']];
            $sym = $x['symbol'];
            $f[$side . '_price'] = $L->add($r['call'], $sym . ' price', $m['price'], 'usd', 'data.' . $m['i'] . '.attributes.price_usd');
            if (!self::isBase($x['mint'])) {
                $f[$side . '_liq'] = $L->add($r['call'], $sym . ' DEX liquidity', $m['liq'], 'usd_c', 'data.' . $m['i'] . '.attributes.total_reserve_in_usd');
            }
        }
        unset($x);
        $ctx->end($s, 'ok', $in['symbol'] . ' and ' . $out['symbol'] . ' priced');

        $src = $L->addSource('Your order', '/account', ['in' => $in['symbol'], 'out' => $out['symbol'], 'amount' => $amount, 'mode' => $mode]);
        $f['amount'] = $L->add($src, 'Amount sold', $amount, $in['mint'] === Solana::WSOL ? 'sol' : 'amount', 'amount');

        // The exact order on Jupiter.
        $s = $ctx->begin('quote', 'Quoting ' . rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.') . ' ' . $in['symbol'] . ' to ' . $out['symbol'] . ' on Jupiter');
        $raw = number_format(floor($amount * pow(10, $in['decimals'])), 0, '.', '');
        $q = $ctx->jup->quotes(['o' => ['in' => $in['mint'], 'out' => $out['mint'], 'amount' => $raw, 'label' => 'Jupiter quote: the swap']]);
        $quote = $q['o']['ok'] ? $q['o']['json'] : null;
        $outAmount = $quote ? (float) $quote['outAmount'] / pow(10, $out['decimals']) : null;
        if ($quote) {
            $f['out'] = $L->add($q['o']['call'], $out['symbol'] . ' received', $outAmount, 'amount', 'outAmount');
            $f['impact'] = $L->add($q['o']['call'], 'Price impact', round((float) num($quote['priceImpactPct']) * 100, 4), 'pct_abs', 'priceImpactPct');
            $labels = [];
            foreach ((array) $quote['routePlan'] as $hop) {
                $labels[] = (string) dig($hop, 'swapInfo.label');
            }
            $route = implode(' > ', array_unique(array_filter($labels)));
            $ctx->end($s, 'ok', 'Route: ' . ($route ?: 'direct'));
        } else {
            $route = '';
            $ctx->end($s, 'error', (!empty($q['o']['busy']) ? '' : 'No route: ') . $q['o']['error']);
        }
        if ($quote && $L->has(isset($f['in_price']) ? $f['in_price'] : null) && $L->has(isset($f['out_price']) ? $f['out_price'] : null)) {
            $f['usd_in'] = $L->derive('Order value', $amount * $L->v($f['in_price']), 'usd', 'Amount sold times its CoinGecko price', [$f['amount'], $f['in_price']]);
            $f['usd_out'] = $L->derive('Value received', $outAmount * $L->v($f['out_price']), 'usd', 'Tokens received times their CoinGecko price', [$f['out'], $f['out_price']]);
            if ($L->v($f['usd_in']) > 0) {
                $f['gap'] = $L->derive('Fill versus market', round(($L->v($f['usd_out']) / $L->v($f['usd_in']) - 1) * 100, 2), 'pct', 'Value received divided by order value, minus 1', [$f['usd_out'], $f['usd_in']]);
            }
        }

        // Due diligence on the token being bought.
        $risk = null;
        if (!self::isBase($out['mint'])) {
            $L->prefix = $out['symbol'] . ': ';
            $ctx->tag = $out['symbol'];
            $T = Token::collect($ctx, $out['mint'], ['light' => true]);
            $L->prefix = '';
            $ctx->tag = '';
            if ($T['ok']) {
                $risk = $T['risk'];
                $f['risk'] = $risk['e']['score'];
            }
        }

        $c = [];
        $c[] = Risk::check('sw_route', 'A way to trade it', $quote ? 'pass' : 'fail', $quote ? 'Jupiter found a way' . ($route !== '' ? ' through ' . $route : '') . ' and offered ' . $L->t($f['out']) . '.' : (!empty($q['o']['busy']) ? 'Jupiter was busy and gave no quote, so nothing was traded. Try again in a minute.' : 'Jupiter found no way to make this trade.'), $quote ? [$f['out']] : []);
        if ($quote) {
            $imp = $L->v($f['impact']);
            $c[] = Risk::check('sw_impact', 'Price impact of your trade', $imp <= self::MAX_IMPACT ? 'pass' : ($imp <= self::BLOCK_IMPACT ? 'warn' : 'fail'), 'This trade moves the price by ' . $L->t($f['impact']) . ($imp <= self::MAX_IMPACT ? ', within ⟦' . self::MAX_IMPACT . '%⟧.' : ($imp <= self::BLOCK_IMPACT ? ', more than ⟦' . self::MAX_IMPACT . '%⟧. A smaller trade would get a better price.' : ', more than ⟦' . self::BLOCK_IMPACT . '%⟧, so it is stopped.')), [$f['impact']]);
        }
        if (isset($f['gap'])) {
            $g = $L->v($f['gap']);
            $c[] = Risk::check('sw_gap', 'What you get versus the market price', $g >= self::MIN_GAP ? 'pass' : ($g >= self::BLOCK_GAP ? 'warn' : 'fail'), 'You give ' . $L->t($f['usd_in']) . ' and get ' . $L->t($f['usd_out']) . ' at CoinGecko prices: ' . $L->t($f['gap']) . ($g >= self::MIN_GAP ? '.' : ($g >= self::BLOCK_GAP ? ', worse than ⟦' . self::MIN_GAP . '%⟧.' : ', worse than ⟦' . self::BLOCK_GAP . '%⟧, so it is stopped.')), [$f['usd_in'], $f['usd_out'], $f['gap']]);
        }
        if ($risk) {
            $lvl = $risk['level'];
            $strict = $actor !== 'you';
            $lowOnly = isset($opt['max_risk']) && $opt['max_risk'] === 'Low';
            $st = in_array($lvl, ['Low', 'Moderate'], true) && !$risk['critical_fail'] ? 'pass' : ($lvl === 'High' && !$strict ? 'warn' : 'fail');
            if ($st === 'pass' && $lowOnly && $lvl !== 'Low') {
                $st = 'fail';
            }
            $c[] = Risk::check('sw_risk', 'Safety check of what you buy', $st, $out['symbol'] . ' rates ' . $lvl . ' risk with a score of ' . $L->t($risk['e']['score']) . ($st === 'pass' ? '.' : ($st === 'warn' ? '. You may still buy it in your own account, but read the report first.' : ($lowOnly && $lvl === 'Moderate' ? '. Your robot settings allow Low risk only.' : ($strict ? '. A robot never buys a token rated High or Critical.' : '. Critical risk is stopped.')))), [$risk['e']['score']]);
        }
        $fails = 0;
        foreach ($c as $x) {
            $fails += $x['status'] === 'fail' ? 1 : 0;
        }
        $decision = $fails ? 'BLOCK' : ($mode === 'demo' ? 'EXECUTE' : 'BUILD');
        $data = ['mode' => $mode, 'decision' => $decision, 'actor' => $actor, 'in' => $in, 'out' => $out, 'amount' => $amount, 'out_amount' => $outAmount, 'route' => $route, 'client' => $client !== '' ? substr($client, 0, 8) : null, 'account' => $account ?: null, 'risk_level' => $risk ? $risk['level'] : null];

        if ($decision === 'EXECUTE') {
            $s = $ctx->begin('settle', 'Settling the dry run in the practice account');
            Demo::settle($client, $in, $out, $amount, $outAmount, isset($f['usd_in']) ? $L->v($f['usd_in']) : null, $ctx->runId, $actor, isset($opt['note']) ? (string) $opt['note'] : '');
            $after = ['in' => Demo::amountOf($client, $in['mint']), 'out' => Demo::amountOf($client, $out['mint'])];
            $src2 = $L->addSource('Practice account after the swap', '/account', $after);
            $f['after_in'] = $L->add($src2, $in['symbol'] . ' left in the practice account', $after['in'], $in['mint'] === Solana::WSOL ? 'sol' : 'amount', 'in');
            $f['after_out'] = $L->add($src2, $out['symbol'] . ' now in the practice account', $after['out'], $out['mint'] === Solana::WSOL ? 'sol' : 'amount', 'out');
            $ctx->end($s, 'ok', 'Settled. Nothing was signed or sent.');
        } elseif ($decision === 'BUILD') {
            $s = $ctx->begin('build', 'Asking Jupiter to build the transaction for ' . short_addr($account));
            $js = Jupiter::swapFor($quote, $account);
            if ($js['ok']) {
                $data['transaction'] = $js['tx'];
                $data['last_valid'] = $js['last_valid'];
                $data['built_at'] = time();
                $ctx->end($s, 'ok', 'Transaction built and tested on Solana. It waits for your signature.');
            } else {
                $data['decision'] = 'BLOCK';
                $c[] = Risk::check('sw_build', 'Building the trade', 'fail', !empty($js['preflight']) ? $js['error'] : 'Jupiter could not prepare the trade for this wallet (⟪' . str_replace(['⟪', '⟫'], '', $js['error']) . '⟫).', []);
                $ctx->end($s, 'error', !empty($js['preflight']) ? 'The test run on Solana failed' : 'Jupiter could not build the transaction');
            }
        }
        $subject = ['name' => $in['symbol'] . ' to ' . $out['symbol'], 'symbol' => $out['symbol'], 'image' => $out['image'], 'mint' => self::isBase($out['mint']) ? (self::isBase($in['mint']) ? null : $in['mint']) : $out['mint']];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $c, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $pair = $t('amount') . ' ' . ($d['in']['mint'] === Solana::WSOL ? '' : $d['in']['symbol'] . ' ') . 'for ' . (isset($f['out']) ? $t('out') . ' ' . $d['out']['symbol'] : $d['out']['symbol']);
        $pair = str_replace('  ', ' ', $pair);
        if ($d['decision'] === 'EXECUTE') {
            $sum = '**Done in the practice account:** ' . $pair . ', at a real Jupiter quote settled here as a dry run. Nothing was signed or sent.';
        } elseif ($d['decision'] === 'BUILD') {
            $sum = '**Ready to sign:** ' . $pair . ' for wallet ' . short_addr((string) $d['account']) . '. Your wallet signs and sends it; Proofhound never holds your key.';
        } else {
            $bad = [];
            foreach ($T['checks'] as $c) {
                if ($c['status'] === 'fail') {
                    $bad[] = label_lc($c['label']);
                }
            }
            $build = array_values(array_filter($T['checks'], function ($c) {
                return $c['status'] === 'fail';
            }));
            // When building the trade was the only thing that failed, its own sentence says why and what to do.
            $sum = count($build) === 1 && $build[0]['key'] === 'sw_build'
                ? '**Not sent:** swapping ' . $pair . '. ' . $build[0]['detail']
                : '**Blocked:** swapping ' . $pair . ' failed ' . Token::listJoin($bad) . '. Nothing changed.';
        }
        if (isset($f['usd_in'])) {
            $sum .= ' The order is worth ' . $t('usd_in') . ' and receives ' . $t('usd_out') . ' at CoinGecko prices' . (isset($f['impact']) ? ', with a price impact of ' . $t('impact') : '') . '.';
        }
        $sections = [];
        if (isset($f['after_in'])) {
            $sections[] = ['title' => 'Demo balances after the swap', 'md' => '- ' . $d['in']['symbol'] . ': ' . $t('after_in') . "\n- " . $d['out']['symbol'] . ': ' . $t('after_out') . "\n\nSee the whole account on [your account page](/account)."];
        }
        $sections[] = ['title' => 'How the swap was checked', 'md' => implode("\n", [
            '- Both tokens priced on CoinGecko, and the exact order quoted on Jupiter' . ($d['route'] !== '' ? ' (route: ' . $d['route'] . ')' : '') . '.',
            '- A token being bought gets light due diligence first; ' . ($d['actor'] === 'you' ? 'High risk is a caution and Critical is blocked.' : 'an agent may only buy Low or Moderate risk.'),
            '- Price impact above ⟦' . self::BLOCK_IMPACT . '%⟧ or a fill worse than ⟦' . self::BLOCK_GAP . '%⟧ against CoinGecko blocks the swap.',
            $d['mode'] === 'demo' ? '- Demo mode settles the quote in a simulated balance: real prices, no transaction.' : '- Mainnet mode hands the transaction to your wallet; nothing is sent until you sign.',
        ])];
        return ['summary' => $sum, 'sections' => $sections];
    }

    public static function title(array $T): string
    {
        $d = $T['data'];
        $amt = \Proofhound\Format::amount((float) $d['amount']);
        $what = $amt . ' ' . $d['in']['symbol'] . ' to ' . $d['out']['symbol'];
        return ($d['decision'] === 'BLOCK' ? 'Trade stopped: ' : ($d['mode'] === 'demo' ? 'Practice trade: ' : 'Mainnet trade: ')) . $what;
    }
}
