<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Swap Guard: a pre-trade decision. Prices the exact trade on Jupiter, compares
// the fill with CoinGecko's onchain prices, screens the token on Solana and
// decides ALLOW, WARN or BLOCK. Used by the Guard page, the Blink and the MCP tool.
class Guard
{
    public static function rules(): array
    {
        return [
            'block_gap' => (float) env('GUARD_BLOCK_GAP', 5),
            'warn_gap' => (float) env('GUARD_WARN_GAP', 1.5),
            'block_impact' => (float) env('GUARD_BLOCK_IMPACT', 10),
            'warn_impact' => (float) env('GUARD_WARN_IMPACT', 2),
            'block_round' => (float) env('GUARD_BLOCK_ROUND', 25),
            'min_liq' => (float) env('GUARD_MIN_LIQ', 10000),
            'major_mcap' => (float) env('GUARD_MAJOR_MCAP', 1000000000),
        ];
    }

    public static function collect(Ctx $ctx, string $outMint, float $amountSol, string $inMint = Solana::WSOL): array
    {
        $L = $ctx->L;
        $R = self::rules();
        $f = [];
        $amountSol = clamp($amountSol, 0.001, 1000);
        if ($outMint === $inMint) {
            return ['ok' => false, 'error' => 'Pick a token other than SOL to buy.'];
        }

        $s = $ctx->begin('fetch', 'Pricing both sides on CoinGecko and reading the token\'s security flags');
        $r = $ctx->cg->batch([
            'prices' => CoinGecko::sOnchainPrice([$inMint, $outMint]),
            'token' => CoinGecko::sToken($outMint),
            'info' => CoinGecko::sTokenInfo($outMint),
        ]);
        if (!$r['token']['ok']) {
            $ctx->end($s, 'error', 'CoinGecko has no onchain data for this token');
            return ['ok' => false, 'error' => 'CoinGecko has no Solana market data for this token, so the trade cannot be checked.'];
        }
        $ctx->end($s, 'ok', 'Prices and flags loaded');
        $ta = dig($r['token']['json'], 'data.attributes', []);
        $tc = $r['token']['call'];
        $ia = $r['info']['ok'] ? dig($r['info']['json'], 'data.attributes', []) : [];
        $ic = $r['info']['call'];
        $dec = (int) $ta['decimals'];
        $sym = (string) $ta['symbol'];
        $subject = ['mint' => $outMint, 'name' => $ta['name'], 'symbol' => $sym, 'image' => isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null, 'coin_id' => $ta['coingecko_coin_id'], 'decimals' => $dec];

        $pc = $r['prices']['call'];
        $pIn = $r['prices']['ok'] ? num(dig($r['prices']['json'], 'data.attributes.token_prices.' . $inMint)) : null;
        $pOut = $r['prices']['ok'] ? num(dig($r['prices']['json'], 'data.attributes.token_prices.' . $outMint)) : null;
        $f['p_in'] = $L->add($pc, 'SOL price (onchain)', $pIn, 'usd', 'data.attributes.token_prices.' . $inMint);
        $f['p_out'] = $pOut
            ? $L->add($pc, $sym . ' price (onchain)', $pOut, 'usd', 'data.attributes.token_prices.' . $outMint)
            : $L->add($tc, $sym . ' price (onchain)', num($ta['price_usd']), 'usd', 'data.attributes.price_usd');
        $f['liq'] = $L->add($tc, 'DEX liquidity across all pools', num($ta['total_reserve_in_usd']), 'usd_c', 'data.attributes.total_reserve_in_usd');
        $mcap = num($ta['market_cap_usd']) ?: num($ta['fdv_usd']);
        $f['mcap'] = $L->add($tc, num($ta['market_cap_usd']) ? 'Market cap (onchain)' : 'Fully diluted value', $mcap, 'usd_c', num($ta['market_cap_usd']) ? 'data.attributes.market_cap_usd' : 'data.attributes.fdv_usd');
        $major = $mcap !== null && $mcap >= $R['major_mcap'] && !empty($ta['coingecko_coin_id']);
        $hp = dig($ia, 'is_honeypot');
        $f['honeypot'] = $L->add($ic, 'Honeypot flag', $hp, 'text', 'data.attributes.is_honeypot', ['display' => $hp === 'yes' ? 'Flagged' : ($hp === 'no' ? 'Not flagged' : 'Not assessed')]);
        $f['gt'] = $L->add($ic, 'GeckoTerminal trust score', num(dig($ia, 'gt_score')), 'score', 'data.attributes.gt_score');

        $s = $ctx->begin('chain', 'Reading the mint account on Solana');
        $acc = $ctx->sol->rpc('getAccountInfo', [$outMint, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint account (jsonParsed)', 60);
        $mi = $acc['ok'] ? Solana::analyzeMint(dig($acc, 'result.value')) : null;
        if ($mi && $mi['is_mint']) {
            $f['mint_auth'] = $L->add($acc['call'], 'Mint authority (onchain)', $mi['mint_authority'] ?: 'none', 'text', 'value.data.parsed.info.mintAuthority', ['display' => $mi['mint_authority'] ? 'Active' : 'Revoked']);
            $f['freeze_auth'] = $L->add($acc['call'], 'Freeze authority (onchain)', $mi['freeze_authority'] ?: 'none', 'text', 'value.data.parsed.info.freezeAuthority', ['display' => $mi['freeze_authority'] ? 'Active' : 'Revoked']);
            $ctx->end($s, 'ok', $mi['program'] . ', mint authority ' . ($mi['mint_authority'] ? 'active' : 'revoked') . ', freeze authority ' . ($mi['freeze_authority'] ? 'active' : 'revoked'));
        } else {
            $ctx->end($s, 'warn', 'Mint account not readable');
        }

        $s = $ctx->begin('quote', 'Quoting the exact trade on Jupiter, then the sell-back');
        $lamports = number_format(floor($amountSol * 1e9), 0, '.', '');
        $q = $ctx->jup->quotes(['buy' => ['in' => $inMint, 'out' => $outMint, 'amount' => $lamports, 'label' => 'Jupiter quote: the trade']]);
        $buy = $q['buy'];
        $quote = null;
        if ($buy['ok']) {
            $bc = $buy['call'];
            $out = (float) $buy['json']['outAmount'] / pow(10, $dec);
            $f['amount'] = $L->add($bc, 'Trade size', round($amountSol, 6), 'sol', 'inAmount');
            $f['out'] = $L->add($bc, 'Tokens Jupiter would deliver', $out, 'amount', 'outAmount');
            $f['min_out'] = $L->add($bc, 'Minimum after slippage', (float) $buy['json']['otherAmountThreshold'] / pow(10, $dec), 'amount', 'otherAmountThreshold');
            $f['impact'] = $L->add($bc, 'Price impact', round((float) num($buy['json']['priceImpactPct']) * 100, 4), 'pct_abs', 'priceImpactPct');
            if ($L->has($f['p_in']) && $L->has($f['p_out']) && $L->v($f['p_out']) > 0) {
                $fair = $amountSol * $L->v($f['p_in']) / $L->v($f['p_out']);
                $f['fair'] = $L->derive('Tokens at the CoinGecko price', $fair, 'amount', 'Trade size times SOL price divided by the token price', [$f['amount'], $f['p_in'], $f['p_out']]);
                $f['gap'] = $L->derive('Fill versus the CoinGecko price', round(($out / $fair - 1) * 100, 2), 'pct', 'Tokens delivered divided by tokens at the CoinGecko price, minus 1. Negative means you get less.', [$f['out'], $f['fair']]);
            }
            $route = [];
            foreach ((array) dig($buy['json'], 'routePlan', []) as $leg) {
                $route[] = (string) dig($leg, 'swapInfo.label');
            }
            $q2 = $ctx->jup->quotes(['sell' => ['in' => $outMint, 'out' => $inMint, 'amount' => (string) $buy['json']['outAmount'], 'label' => 'Jupiter quote: selling it straight back']]);
            if ($q2['sell']['ok']) {
                $back = (float) $q2['sell']['json']['outAmount'] / 1e9;
                $f['back'] = $L->add($q2['sell']['call'], 'SOL back from an immediate sale', round($back, 6), 'sol', 'outAmount');
                $f['round'] = $L->derive('Round-trip cost', round((1 - $back / $amountSol) * 100, 2), 'pct_abs', 'Trade size minus SOL returned, as a percent of the trade size', [$f['amount'], $f['back']]);
            }
            $quote = ['route' => $route, 'sell_ok' => $q2['sell']['ok']];
            $ctx->end($s, 'ok', 'Route: ' . implode(' > ', array_slice($route, 0, 3)) . ($q2['sell']['ok'] ? '. Sell-back found.' : '. No sell-back route.'));
        } else {
            $ctx->end($s, 'warn', (!empty($buy['busy']) ? '' : 'No Jupiter route: ') . $buy['error']);
        }

        // Decision rules.
        $s = $ctx->begin('score', 'Deciding: allow, warn or block');
        $c = [];
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        if (!$buy['ok'] && !empty($buy['busy'])) {
            // Jupiter being busy says nothing about the token, so this is a warning, not a block.
            $c[] = Risk::check('route', 'A way to trade it', 'warn', 'Jupiter was busy and gave no quote, so this trade could not be priced. Check again in a minute.', []);
        } elseif (!$buy['ok']) {
            $c[] = Risk::check('route', 'A way to trade it', 'fail', 'Jupiter found no way to make this trade.', []);
        }
        if ($hp === 'yes') {
            $c[] = Risk::check('honeypot', 'Honeypot test', 'fail', 'CoinGecko flags it as a honeypot: people who buy it may not be able to sell.', [$g('honeypot')]);
        }
        if ($mi && $mi['is_mint']) {
            foreach ($mi['risks'] as $rk) {
                if ($rk['level'] === 'fail') {
                    $c[] = Risk::check('token_program', 'Hidden token rules', 'fail', $rk['text'], []);
                }
            }
            if ($mi['mint_authority'] || $mi['freeze_authority']) {
                $what = $mi['mint_authority'] && $mi['freeze_authority'] ? 'The creator can still create more tokens and freeze them in your wallet' : ($mi['mint_authority'] ? 'The creator can still create more tokens' : 'The creator can still freeze tokens in your wallet');
                $c[] = Risk::check('authority', 'Creator controls', $major ? 'warn' : 'fail', $what . ', according to the blockchain.' . ($major ? ' It is a large token listed on CoinGecko (market cap ' . $L->t($g('mcap')) . '), so this is a note, not a reason to stop.' : ' They can do it whenever they want.'), [$g('mint_auth'), $g('freeze_auth'), $g('mcap')]);
            } else {
                $c[] = Risk::check('authority', 'Creator controls', 'pass', 'Nobody can create more tokens or freeze yours: both switches are off on the blockchain.', [$g('mint_auth'), $g('freeze_auth')]);
            }
        }
        $liq = $L->v($g('liq'));
        if ($liq !== null) {
            $c[] = Risk::check('liquidity', 'Money in trading pools', $liq < $R['min_liq'] ? 'fail' : 'pass', 'There is ' . $L->t($g('liq')) . ' in its trading pools' . ($liq < $R['min_liq'] ? ', under ⟦' . \Proofhound\Format::usd($R['min_liq'], true) . '⟧. Selling later could be hard.' : '.'), [$g('liq')]);
        }
        $gap = $L->v($g('gap'));
        if ($gap !== null) {
            $st = $gap <= -$R['block_gap'] ? 'fail' : ($gap <= -$R['warn_gap'] ? 'warn' : 'pass');
            $c[] = Risk::check('price_gap', 'What you get versus the market price', $st, 'You would get ' . $L->t($g('out')) . ' ' . Token::stripNums($sym) . ', against ' . $L->t($g('fair')) . ' at the CoinGecko price: ' . $L->t($g('gap')) . ($st === 'pass' ? '.' : ', past the ⟦' . ($st === 'fail' ? "\u{2212}" . $R['block_gap'] : "\u{2212}" . $R['warn_gap']) . '%⟧ limit. You would pay too much.'), [$g('out'), $g('fair'), $g('gap')]);
        }
        $imp = $L->v($g('impact'));
        if ($imp !== null) {
            $st = $imp >= $R['block_impact'] ? 'fail' : ($imp >= $R['warn_impact'] ? 'warn' : 'pass');
            $c[] = Risk::check('depth', 'Price impact of your buy', $st, 'A buy this size moves the price by ' . $L->t($g('impact')) . ($st === 'pass' ? '.' : ', more than ⟦' . ($st === 'fail' ? $R['block_impact'] : $R['warn_impact']) . '%⟧. A smaller buy would get a better price.'), [$g('impact')]);
        }
        if ($buy['ok']) {
            if ($L->has($g('round'))) {
                $rt = (float) $L->v($g('round'));
                $st = $rt >= $R['block_round'] ? 'fail' : ($rt >= 8 ? 'warn' : 'pass');
                $c[] = Risk::check('sell_route', 'Selling it back', $st, 'Selling straight back would give you ' . $L->t($g('back')) . ', so a quick in and out costs ' . $L->t($g('round')) . '.', [$g('back'), $g('round')]);
            } else {
                $c[] = Risk::check('sell_route', 'Selling it back', 'fail', 'Jupiter found no way to sell the tokens back. Treat it as a possible honeypot: you might not get out.', []);
            }
        }
        $gt = $L->v($g('gt'));
        if ($gt !== null) {
            $c[] = Risk::check('gt_score', 'GeckoTerminal trust score', $gt < 30 ? 'warn' : 'pass', 'GeckoTerminal gives it a trust score of ' . $L->t($g('gt')) . '.', [$g('gt')]);
        }
        $fails = 0;
        $warns = 0;
        foreach ($c as $x) {
            $fails += $x['status'] === 'fail' ? 1 : 0;
            $warns += $x['status'] === 'warn' ? 1 : 0;
        }
        $decision = $fails ? 'BLOCK' : ($warns ? 'WARN' : 'ALLOW');
        $f['fails'] = $L->derive('Blocking findings', $fails, 'count', 'Checks with status Fail', []);
        $f['warns'] = $L->derive('Warnings', $warns, 'count', 'Checks with status Caution', []);
        $ctx->end($s, $decision === 'BLOCK' ? 'warn' : 'ok', 'Decision: ' . $decision);

        return [
            'ok' => true,
            'subject' => $subject,
            'f' => $f,
            'data' => ['decision' => $decision, 'amount_sol' => $amountSol, 'in' => $inMint, 'out' => $outMint, 'quote' => $quote, 'major' => $major, 'rules' => $R],
            'checks' => $c,
            'risk' => null,
        ];
    }

    public static function memo(array $G, Ledger $L): array
    {
        $f = $G['f'];
        $d = $G['data'];
        $sym = Token::stripNums(strtoupper((string) $G['subject']['symbol']));
        $p = [];
        $verb = ['ALLOW' => 'Looks OK to buy', 'WARN' => 'Be careful', 'BLOCK' => 'Do not buy this'][$d['decision']];
        $p[] = '**Decision: ' . $verb . '.**';
        if (isset($f['out']) && $L->has($f['out'])) {
            $p[] = 'Buying ' . $sym . ' with ' . $L->t($f['amount']) . ' would get you ' . $L->t($f['out']) . ' ' . $sym . ', and at least ' . $L->t($f['min_out']) . ' if the price moves while you buy. Your buy itself moves the price by ' . $L->t($f['impact']) . '.';
        }
        if ($d['decision'] === 'BLOCK') {
            $p[] = $L->t($f['fails']) . ' check(s) stop this trade; see below.';
        } elseif ($d['decision'] === 'WARN') {
            $p[] = $L->t($f['warns']) . ' warning(s), but nothing stops it.';
        } else {
            $p[] = 'Every check passed.';
        }
        return ['summary' => implode(' ', $p), 'sections' => []];
    }
}
