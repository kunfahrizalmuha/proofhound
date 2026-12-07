<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Wallet X-ray: a treasury check for any Solana wallet. Values holdings,
// tests them against a policy, screens risky mints and drafts a rebalance
// sized with a real Jupiter quote.
class Wallet
{
    const STABLE_IDS = ['usd-coin', 'tether', 'paypal-usd', 'usds', 'ethena-usde', 'first-digital-usd', 'dai', 'usd1-wlfi', 'global-dollar', 'agora-dollar', 'sky-dollar-usds', 'usdc', 'eurc', 'euro-coin'];
    const STABLE_SYMS = ['USDC', 'USDT', 'PYUSD', 'USDS', 'USDE', 'FDUSD', 'DAI', 'USD1', 'USDG', 'AUSD', 'EURC', 'USDH', 'UXD'];

    public static function policy(array $p = []): array
    {
        return [
            'stable_min' => isset($p['stable_min']) ? (float) clamp((float) $p['stable_min'], 0, 100) : 20.0,
            'single_max' => isset($p['single_max']) ? (float) clamp((float) $p['single_max'], 5, 100) : 40.0,
            'exit_max' => isset($p['exit_max']) ? (float) clamp((float) $p['exit_max'], 0.1, 50) : 2.0,
        ];
    }

    public static function collect(Ctx $ctx, string $addr, array $policyIn = []): array
    {
        $L = $ctx->L;
        $policy = self::policy($policyIn);
        $f = [];
        $data = ['holdings' => [], 'flags' => [], 'policy' => $policy, 'proposal' => null];

        $s = $ctx->begin('fetch', 'Reading balances and PnL for the wallet from CoinGecko');
        $r = $ctx->cg->batch([
            'bal' => CoinGecko::sWalletBalances($addr),
            'pnl' => CoinGecko::sWalletPnl($addr),
            'sol' => CoinGecko::sSimplePrice(['solana']),
        ]);
        $ctx->end($s, $r['bal']['ok'] ? 'ok' : 'warn', $r['bal']['ok'] ? self::plural(count((array) dig($r['bal']['json'], 'data.attributes.balances', [])), 'token balance') . ' returned' : 'Balances unavailable: ' . $r['bal']['error']);

        $s = $ctx->begin('chain', 'Reading the native SOL balance on Solana');
        $nb = $ctx->sol->rpc('getBalance', [$addr, ['commitment' => 'confirmed']], 'Native SOL balance');
        $ctx->end($s, $nb['ok'] ? 'ok' : 'warn', $nb['ok'] ? 'Native balance read' : 'RPC error: ' . $nb['error']);

        if (!$r['bal']['ok'] && !$nb['ok']) {
            return ['ok' => false, 'error' => 'Neither CoinGecko nor Solana RPC returned balances for this wallet.'];
        }
        $solPrice = $r['sol']['ok'] ? $L->add($r['sol']['call'], 'SOL price', num(dig($r['sol']['json'], 'solana.usd')), 'usd', 'solana.usd') : null;

        $holdings = [];
        $dust = 0;
        if ($r['bal']['ok']) {
            $bc = $r['bal']['call'];
            foreach ((array) dig($r['bal']['json'], 'data.attributes.balances', []) as $i => $b) {
                $value = num($b['value_usd']);
                if ($value === null || $value < 1) {
                    $dust++;
                    continue;
                }
                $sym = strtoupper((string) $b['symbol']);
                $holdings[] = [
                    'mint' => $b['address'],
                    'symbol' => $sym,
                    'q' => Token::stripNums($sym),
                    'name' => $b['name'],
                    'coin_id' => $b['coingecko_coin_id'],
                    'decimals' => (int) $b['decimals'],
                    'balance' => num($b['balance']),
                    'price' => num($b['price_usd']),
                    'value' => $value,
                    'chg24' => num($b['h24_price_change_percentage']),
                    'liq' => num($b['total_reserve_in_usd']),
                    'stable' => in_array($b['coingecko_coin_id'], self::STABLE_IDS, true) || in_array($sym, self::STABLE_SYMS, true),
                    'e_value' => $L->add($bc, 'Value of ' . $sym, $value, 'usd_c', 'data.attributes.balances.' . $i . '.value_usd'),
                    'e_liq' => $L->add($bc, 'DEX liquidity of ' . $sym, num($b['total_reserve_in_usd']), 'usd_c', 'data.attributes.balances.' . $i . '.total_reserve_in_usd'),
                ];
            }
        }
        if ($nb['ok'] && $solPrice) {
            $lamports = (int) dig($nb, 'result.value', 0);
            if ($lamports > 0) {
                $sol = $lamports / 1e9;
                $eSol = $L->add($nb['call'], 'Native SOL balance', round($sol, 6), 'sol', 'value');
                $v = $sol * $L->v($solPrice);
                if ($v >= 1) {
                    $holdings[] = [
                        'mint' => 'native', 'symbol' => 'SOL', 'name' => 'Solana (native)', 'coin_id' => 'solana', 'decimals' => 9,
                        'q' => 'SOL', 'balance' => $sol, 'price' => $L->v($solPrice), 'value' => $v, 'chg24' => null, 'liq' => null, 'stable' => false,
                        'e_value' => $L->derive('Value of native SOL', round($v, 2), 'usd_c', 'Native SOL balance times SOL price', [$eSol, $solPrice]),
                        'e_liq' => null,
                    ];
                }
            }
        }
        usort($holdings, function ($a, $b) {
            return $b['value'] <=> $a['value'];
        });
        $total = 0.0;
        $stable = 0.0;
        foreach ($holdings as $h) {
            $total += $h['value'];
            if ($h['stable']) {
                $stable += $h['value'];
            }
        }
        $eVals = array_column($holdings, 'e_value');
        $f['total'] = $L->derive('Wallet value (positions of at least 1 USD)', round($total, 2), 'usd_c', 'Sum of position values', $eVals);
        $f['positions'] = $L->derive('Positions worth at least 1 USD', count($holdings), 'count', 'Count of positions valued at 1 USD or more', []);
        $f['dust'] = $L->derive('Dust or unpriced tokens', $dust, 'count', 'Balances under 1 USD or without a price', []);
        if ($total <= 0) {
            return ['ok' => true, 'empty' => true, 'subject' => ['address' => $addr, 'name' => 'Wallet ' . short_addr($addr), 'symbol' => 'WALLET', 'image' => null], 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
        }
        foreach ($holdings as $k => $h) {
            $holdings[$k]['share'] = $h['value'] / $total * 100;
            $holdings[$k]['e_share'] = $L->derive('Share of wallet in ' . $h['symbol'], round($holdings[$k]['share'], 2), 'pct_abs', 'Position value divided by wallet value', [$h['e_value'], $f['total']]);
        }
        $f['stable_share'] = $L->derive('Stablecoin share', round($stable / $total * 100, 2), 'pct_abs', 'Stablecoin value divided by wallet value', [$f['total']]);
        $largest = null;
        foreach ($holdings as $h) {
            if (!$h['stable']) {
                $largest = $h;
                break;
            }
        }

        // Exit size against each token's DEX liquidity.
        $illiquid = [];
        foreach ($holdings as $k => $h) {
            if ($h['stable'] || !$h['liq'] || $h['mint'] === 'native' || $h['mint'] === Solana::WSOL) {
                continue;
            }
            $pctOfLiq = $h['value'] / $h['liq'] * 100;
            $holdings[$k]['exit'] = $pctOfLiq;
            $holdings[$k]['e_exit'] = $L->derive($h['symbol'] . ' position as a share of its DEX liquidity', round($pctOfLiq, 2), 'pct_abs', 'Position value divided by the token\'s total DEX liquidity', [$h['e_value'], $h['e_liq']]);
            if ($pctOfLiq > $policy['exit_max']) {
                $illiquid[] = $holdings[$k];
            }
        }
        $f['illiquid'] = $L->derive('Positions too large for their liquidity', count($illiquid), 'count', 'Positions larger than the exit limit of the policy', []);

        // Security screen on the largest non-stable tokens.
        $screen = [];
        foreach ($holdings as $h) {
            if (!$h['stable'] && $h['mint'] !== 'native' && $h['mint'] !== Solana::WSOL && count($screen) < 6) {
                $screen[] = $h['mint'];
            }
        }
        $risky = [];
        if ($screen) {
            $s = $ctx->begin('screen', 'Screening the ' . count($screen) . ' largest tokens for mint and freeze authority');
            $specs = [];
            foreach ($screen as $i => $m) {
                $specs['i' . $i] = CoinGecko::sTokenInfo($m);
            }
            $infos = $ctx->cg->batch($specs);
            $acc = $ctx->sol->rpc('getMultipleAccounts', [$screen, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint accounts of the largest holdings', 120);
            foreach ($screen as $i => $m) {
                $mi = $acc['ok'] ? \Proofhound\Solana::analyzeMint(dig($acc, 'result.value.' . $i)) : null;
                $info = $infos['i' . $i]['ok'] ? dig($infos['i' . $i]['json'], 'data.attributes', []) : [];
                $reasons = [];
                $ev = [];
                if ($mi && $mi['is_mint']) {
                    if ($mi['mint_authority']) {
                        $reasons[] = 'the creator can still create more';
                        $ev[] = $L->add($acc['call'], 'Mint authority of ' . $m, $mi['mint_authority'], 'text', 'value.' . $i . '.data.parsed.info.mintAuthority', ['display' => 'Active']);
                    }
                    if ($mi['freeze_authority']) {
                        $reasons[] = 'the creator can still freeze it';
                        $ev[] = $L->add($acc['call'], 'Freeze authority of ' . $m, $mi['freeze_authority'], 'text', 'value.' . $i . '.data.parsed.info.freezeAuthority', ['display' => 'Active']);
                    }
                    foreach ($mi['risks'] as $rk) {
                        if ($rk['level'] === 'fail') {
                            $reasons[] = strtolower(rtrim($rk['text'], '.'));
                        }
                    }
                }
                if (dig($info, 'is_honeypot') === 'yes') {
                    $reasons[] = 'flagged as a honeypot';
                    $ev[] = $L->add($infos['i' . $i]['call'], 'Honeypot flag', 'yes', 'text', 'data.attributes.is_honeypot', ['display' => 'Flagged']);
                }
                $gt = num(dig($info, 'gt_score'));
                if ($gt !== null && $gt < 30) {
                    $reasons[] = 'trust score ' . $L->t($L->add($infos['i' . $i]['call'], 'GeckoTerminal trust score', $gt, 'score', 'data.attributes.gt_score'));
                }
                foreach ($holdings as $k => $h) {
                    if ($h['mint'] === $m) {
                        $holdings[$k]['reasons'] = $reasons;
                        $holdings[$k]['gt'] = $gt;
                        $holdings[$k]['screened'] = true;
                        if ($reasons) {
                            $risky[] = ['h' => $h, 'reasons' => $reasons, 'e' => $ev];
                        }
                    }
                }
            }
            $ctx->end($s, 'ok', count($risky) . ' of ' . count($screen) . ' flagged');
        }
        $f['risky'] = $L->derive('Holdings with a security flag', count($risky), 'count', 'Screened holdings with an active authority, a risky extension, a honeypot flag or a trust score under 30', []);

        // PnL.
        if ($r['pnl']['ok']) {
            $pc = $r['pnl']['call'];
            $f['realized'] = $L->add($pc, 'Realized PnL (all time)', num(dig($r['pnl']['json'], 'data.attributes.total_realized_pnl_usd')), 'usd_c', 'data.attributes.total_realized_pnl_usd');
            $f['unrealized'] = $L->add($pc, 'Unrealized PnL', num(dig($r['pnl']['json'], 'data.attributes.total_unrealized_pnl_usd')), 'usd_c', 'data.attributes.total_unrealized_pnl_usd');
        }

        // Checks against the policy.
        $checks = [];
        $ss = $L->v($f['stable_share']);
        $checks[] = Risk::check('stable_share', 'Cash buffer (stablecoins)', $ss >= $policy['stable_min'] ? 'pass' : 'warn',
            'Stablecoins (tokens worth ⟦$1⟧, like USDC) are ' . $L->t($f['stable_share']) . ' of the wallet; the safety rule asks for at least ⟦' . self::pf($policy['stable_min']) . '%⟧.', [$f['stable_share']]);
        if ($largest) {
            $sh = $largest['share'];
            $checks[] = Risk::check('wallet_concentration', 'Too much in one token', $sh > 70 ? 'fail' : ($sh > $policy['single_max'] ? 'warn' : 'pass'),
                'The biggest holding, not counting stablecoins, is ' . $largest['q'] . ' at ' . $L->t($largest['e_share']) . ' of the wallet; the safety rule allows at most ⟦' . self::pf($policy['single_max']) . '%⟧ in one token.', [$largest['e_share']]);
        }
        $worstExit = 0;
        $exitEv = [$f['illiquid']];
        foreach ($illiquid as $h) {
            $worstExit = max($worstExit, $h['exit']);
            $exitEv[] = $h['e_exit'];
        }
        $checks[] = Risk::check('exit_liquidity', 'Easy to sell', !$illiquid ? 'pass' : ($worstExit > 10 ? 'fail' : 'warn'),
            !$illiquid ? 'Every checked holding is smaller than ⟦' . self::pf($policy['exit_max']) . '%⟧ of the money in its token\'s trading pools, so it can be sold without moving the price much.' : $L->t($f['illiquid']) . ' holding(s) are bigger than ⟦' . self::pf($policy['exit_max']) . '%⟧ of the money in their trading pools, so selling them would push the price down: ' . implode(', ', array_map(function ($h) use ($L) {
                return $h['q'] . ' ' . $L->t($h['e_exit']);
            }, array_slice($illiquid, 0, 4))) . '.', $exitEv);
        $riskyVal = 0.0;
        $rEv = [$f['risky']];
        foreach ($risky as $x) {
            $riskyVal += $x['h']['share'];
            $rEv = array_merge($rEv, $x['e']);
        }
        $checks[] = Risk::check('risky_holdings', 'Risky tokens in the wallet', !$risky ? 'pass' : ($riskyVal > 5 ? 'fail' : 'warn'),
            !$risky ? 'None of the checked tokens can be printed or frozen by its creator, has risky built-in rules, or is flagged as a honeypot.' : $L->t($f['risky']) . ' holding(s) flagged: ' . implode('; ', array_map(function ($x) {
                return $x['h']['q'] . ' (' . implode(', ', $x['reasons']) . ')';
            }, array_slice($risky, 0, 4))) . '.', $rEv);
        $risk = Risk::score($checks, $L);

        // Rebalance proposal sized with Jupiter.
        $source = null;
        $reason = null;
        $target = 0.0;
        if ($ss < $policy['stable_min']) {
            $reason = 'raise stablecoins to the policy floor';
            $target = ($policy['stable_min'] / 100) * $total - $stable;
            foreach ($risky as $x) {
                if ($x['h']['liq']) {
                    $source = $x['h'];
                    break;
                }
            }
            if (!$source && $largest) {
                $source = $largest;
            }
        } elseif ($largest && $largest['share'] > $policy['single_max']) {
            $reason = 'bring ' . $largest['q'] . ' under the exposure cap';
            $source = $largest;
            $target = $largest['value'] - ($policy['single_max'] / 100) * $total;
        }
        if ($source && $target > 1) {
            $s = $ctx->begin('quote', 'Pricing the rebalance on Jupiter');
            $usd = min($target, $source['value'] * 0.98);
            $inMint = $source['mint'] === 'native' ? Solana::WSOL : $source['mint'];
            $amountTok = $usd / max(1e-18, (float) $source['price']);
            $raw = number_format(floor($amountTok * pow(10, $source['decimals'])), 0, '.', '');
            $eSell = $L->derive('Proposed sale size', round($usd, 2), 'usd_c', 'Amount needed to ' . $reason . ', capped at the position', [$f['total'], $source['e_value']]);
            $q = $ctx->jup->quotes(['r' => ['in' => $inMint, 'out' => Solana::USDC, 'amount' => $raw, 'label' => 'Jupiter quote: rebalance to USDC']]);
            $prop = ['reason' => $reason, 'symbol' => $source['q'], 'usd' => $usd, 'e_sell' => $eSell, 'ok' => $q['r']['ok'], 'in_mint' => $inMint, 'out_mint' => Solana::USDC, 'amount_raw' => $raw];
            if ($q['r']['ok']) {
                $prop['e_out'] = $L->add($q['r']['call'], 'USDC received', round((float) $q['r']['json']['outAmount'] / 1e6, 2), 'usd', 'outAmount');
                $prop['e_impact'] = $L->add($q['r']['call'], 'Price impact of the rebalance', round((float) num($q['r']['json']['priceImpactPct']) * 100, 3), 'pct_abs', 'priceImpactPct');
                $ctx->end($s, 'ok', 'Quote found');
            } else {
                $ctx->end($s, 'warn', 'No Jupiter route: ' . $q['r']['error']);
            }
            $data['proposal'] = $prop;
        }

        $data['holdings'] = $holdings;
        $data['balances_call'] = $r['bal']['ok'] ? $r['bal']['call'] : null;
        return [
            'ok' => true,
            'subject' => ['address' => $addr, 'name' => 'Wallet ' . short_addr($addr), 'symbol' => 'WALLET', 'image' => null],
            'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => $risk,
        ];
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }

    private static function pf(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1), '0'), '.');
    }

    public static function memo(array $W, Ledger $L): array
    {
        $f = $W['f'];
        if (!empty($W['empty'])) {
            return ['summary' => 'This wallet holds no position worth ⟦1 USD⟧ or more on Solana. ' . ($L->v($f['dust']) ? $L->t($f['dust']) . ' dust or unpriced token balances were skipped.' : ''), 'sections' => []];
        }
        $d = $W['data'];
        $risk = $W['risk'];
        $p = [];
        $p[] = 'This wallet holds ' . $L->t($f['total']) . ' across ' . $L->t($f['positions']) . ((int) $L->v($f['positions']) === 1 ? ' position' : ' positions') . ', and rates **' . $risk['level'] . ' risk** against its policy (' . $L->t($risk['e']['score']) . ').';
        $p[] = 'Stablecoins are ' . $L->t($f['stable_share']) . ' of value.';
        foreach ($d['holdings'] as $h) {
            if (!$h['stable']) {
                $p[] = 'The largest exposure is ' . $h['q'] . ' at ' . $L->t($h['e_share']) . '.';
                break;
            }
        }
        if ($L->v($f['risky'])) {
            $p[] = $L->t($f['risky']) . ' screened holding(s) carry a security flag.';
        }
        $sections = [];
        $al = [];
        foreach (array_slice($d['holdings'], 0, 8) as $h) {
            $al[] = '- ' . $h['q'] . ': ' . $L->t($h['e_value']) . ', ' . $L->t($h['e_share']) . ' of the wallet' . ($h['stable'] ? ' (stablecoin)' : '') . (isset($h['e_exit']) ? '; equal to ' . $L->t($h['e_exit']) . ' of its DEX liquidity' : '') . '.';
        }
        if ($L->v($f['dust'])) {
            $al[] = '- ' . $L->t($f['dust']) . ' dust or unpriced balances were left out.';
        }
        $sections[] = ['title' => 'Allocation', 'md' => implode("\n", $al)];
        if (isset($f['realized']) && $L->has($f['realized'])) {
            $sections[] = ['title' => 'Profit and loss', 'md' => '- Realized PnL to date: ' . $L->t($f['realized']) . '.' . ($L->has($f['unrealized']) ? "\n- Unrealized PnL on current holdings: " . $L->t($f['unrealized']) . '.' : '')];
        }
        if ($d['proposal']) {
            $pr = $d['proposal'];
            $md = '- Goal: ' . $pr['reason'] . '.' . "\n" . '- Sell about ' . $L->t($pr['e_sell']) . ' of ' . $pr['symbol'] . ' for USDC.';
            if (!empty($pr['e_out'])) {
                $md .= "\n- Jupiter quotes " . $L->t($pr['e_out']) . ' USDC back with ' . $L->t($pr['e_impact']) . ' price impact.';
            } else {
                $md .= "\n- Jupiter found no route for this size; split the sale or use another venue.";
            }
            $md .= "\n- This is a draft for a human or a multisig to approve. Proofhound does not move funds.";
            $sections[] = ['title' => 'Draft rebalance', 'md' => $md];
        }
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }
}
