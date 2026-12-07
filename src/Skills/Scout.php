<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Solana;

// New-pool scout. Pulls the newest Solana pools from the CoinGecko megafilter,
// screens each base token on Solana and against CoinGecko security data, and
// keeps or drops it with written reasons. Runs on a schedule with no human.
class Scout
{
    public static function rules(): array
    {
        return [
            'max_age_h' => (int) env('SCOUT_MAX_AGE_H', 24),
            'min_liq' => (float) env('SCOUT_MIN_LIQ', 10000),
            'min_tx' => (int) env('SCOUT_MIN_TX', 50),
            'max_top10' => (float) env('SCOUT_MAX_TOP10', 50),
            'max_dev' => (float) env('SCOUT_MAX_DEV', 10),
            'min_gt' => (float) env('SCOUT_MIN_GT', 40),
            'max_drop_1h' => (float) env('SCOUT_MAX_DROP_1H', 40),
            'batch' => (int) env('SCOUT_BATCH', 12),
        ];
    }

    public static function collect(Ctx $ctx, bool $onlyNew = true): array
    {
        $L = $ctx->L;
        $R = self::rules();
        $f = [];
        $s = $ctx->begin('fetch', 'Pulling the newest Solana pools from the CoinGecko megafilter');
        $mf = $ctx->cg->get(CoinGecko::sMegafilter([
            'sort' => 'pool_created_at_desc',
            'pool_created_hour_max' => $R['max_age_h'],
            'reserve_in_usd_min' => 2000,
            'tx_count_min' => 10,
            'tx_count_duration' => '24h',
        ]));
        if (!$mf['ok']) {
            $ctx->end($s, 'warn', 'Megafilter unavailable (' . $mf['error'] . '). Falling back to new pools.');
            $mf = $ctx->cg->get(CoinGecko::sNewPools());
        }
        if (!$mf['ok']) {
            $ctx->end($s, 'error', 'CoinGecko returned no pools');
            return ['ok' => false, 'error' => 'CoinGecko did not return new pools: ' . $mf['error']];
        }
        $mc = $mf['call'];
        $tokMeta = [];
        foreach ((array) dig($mf['json'], 'included', []) as $inc) {
            if ($inc['type'] === 'token') {
                $tokMeta[$inc['id']] = $inc['attributes'];
            }
        }
        $pools = [];
        $skippedSeen = 0;
        foreach ((array) dig($mf['json'], 'data', []) as $i => $p) {
            $a = $p['attributes'];
            $base = (string) dig($p, 'relationships.base_token.data.id');
            if (strpos($base, 'solana_') !== 0) {
                continue;
            }
            $mint = substr($base, 7);
            if (in_array($mint, [Solana::WSOL, Solana::USDC, Solana::USDT], true)) {
                continue;
            }
            if ($onlyNew && Db::one('SELECT pool FROM scout_seen WHERE pool = ?', [$a['address']])) {
                $skippedSeen++;
                continue;
            }
            $m = isset($tokMeta[$base]) ? $tokMeta[$base] : [];
            $pools[] = [
                'i' => $i,
                'pool' => $a['address'],
                'name' => $a['name'],
                'dex' => dig($p, 'relationships.dex.data.id'),
                'mint' => $mint,
                'symbol' => isset($m['symbol']) ? $m['symbol'] : explode(' / ', $a['name'])[0],
                'image' => isset($m['image_url']) && strpos((string) $m['image_url'], 'missing') === false ? $m['image_url'] : null,
                'created' => strtotime($a['pool_created_at']),
                'liq' => (float) num($a['reserve_in_usd']),
                'tx24' => (int) dig($a, 'transactions.h24.buys', 0) + (int) dig($a, 'transactions.h24.sells', 0),
                'buys1h' => (int) dig($a, 'transactions.h1.buys', 0),
                'sells1h' => (int) dig($a, 'transactions.h1.sells', 0),
                'buys24' => (int) dig($a, 'transactions.h24.buys', 0),
                'sells24' => (int) dig($a, 'transactions.h24.sells', 0),
                'chg1h' => num(dig($a, 'price_change_percentage.h1')),
                'vol24' => (float) num(dig($a, 'volume_usd.h24')),
                'fdv' => num($a['fdv_usd']),
                'price' => num($a['base_token_price_usd']),
            ];
            if (count($pools) >= $R['batch']) {
                break;
            }
        }
        $ctx->end($s, 'ok', count($pools) . ' new pools to screen' . ($skippedSeen ? ', ' . $skippedSeen . ' already screened earlier' : ''));
        $f['screened'] = $L->derive('Pools screened in this run', count($pools), 'count', 'New Solana pools from the megafilter not screened before', [], ['call' => $mc, 'path' => 'data[*]']);
        if (!$pools) {
            return ['ok' => true, 'empty' => true, 'subject' => self::subject(), 'f' => $f, 'data' => ['pools' => [], 'rules' => $R, 'seen' => $skippedSeen], 'checks' => [], 'risk' => null];
        }

        $s = $ctx->begin('chain', 'Reading every base token mint on Solana and its CoinGecko security flags');
        $mints = array_values(array_unique(array_column($pools, 'mint')));
        $acc = $ctx->sol->rpc('getMultipleAccounts', [$mints, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint accounts of new tokens', 60);
        $specs = [];
        foreach ($mints as $k => $m) {
            $specs['m' . $k] = CoinGecko::sTokenInfo($m);
        }
        $infos = $ctx->cg->batch($specs);
        $ctx->end($s, $acc['ok'] ? 'ok' : 'warn', count($mints) . ' mints read on Solana' . ($acc['ok'] ? '' : ' (RPC error, CoinGecko flags only)'));

        $s = $ctx->begin('score', 'Applying the scout rules');
        $passed = 0;
        $reasonCount = [];
        foreach ($pools as $k => $p) {
            $mk = array_search($p['mint'], $mints, true);
            $mi = $acc['ok'] ? Solana::analyzeMint(dig($acc, 'result.value.' . $mk)) : null;
            $info = $infos['m' . $mk]['ok'] ? dig($infos['m' . $mk]['json'], 'data.attributes', []) : [];
            $ic = $infos['m' . $mk]['call'];
            $pi = $p['i'];
            $e = [];
            $e['liq'] = $L->add($mc, $p['symbol'] . ' pool liquidity', $p['liq'], 'usd_c', 'data.' . $pi . '.attributes.reserve_in_usd');
            $e['age'] = $L->derive($p['symbol'] . ' pool age', round((time() - $p['created']) / 3600, 3), 'hours', 'Now minus pool_created_at', [], ['call' => $mc, 'path' => 'data.' . $pi . '.attributes.pool_created_at']);
            $e['tx'] = $L->derive($p['symbol'] . ' 24h transactions', $p['tx24'], 'count', 'Buys plus sells over 24h', [], ['call' => $mc, 'path' => 'data.' . $pi . '.attributes.transactions.h24']);
            $reasons = [];
            $good = [];
            if ($p['liq'] < $R['min_liq']) {
                $reasons[] = ['k' => 'thin', 't' => 'thin liquidity ' . $L->t($e['liq'])];
            } else {
                $good[] = 'liquidity ' . $L->t($e['liq']);
            }
            if ($p['tx24'] < $R['min_tx']) {
                $reasons[] = ['k' => 'quiet', 't' => 'only ' . $L->t($e['tx']) . ' transactions'];
            }
            if ($mi && $mi['is_mint']) {
                if ($mi['mint_authority']) {
                    $reasons[] = ['k' => 'mint', 't' => 'mint authority still live [' . $L->add($acc['call'], $p['symbol'] . ' mint authority', $mi['mint_authority'], 'text', 'value.' . $mk . '.data.parsed.info.mintAuthority', ['display' => 'Active']) . ']'];
                }
                if ($mi['freeze_authority']) {
                    $reasons[] = ['k' => 'freeze', 't' => 'freeze authority still live [' . $L->add($acc['call'], $p['symbol'] . ' freeze authority', $mi['freeze_authority'], 'text', 'value.' . $mk . '.data.parsed.info.freezeAuthority', ['display' => 'Active']) . ']'];
                }
                foreach ($mi['risks'] as $rk) {
                    if ($rk['level'] === 'fail') {
                        $reasons[] = ['k' => 'ext', 't' => strtolower(rtrim($rk['text'], '.'))];
                    }
                }
                if (!$mi['mint_authority'] && !$mi['freeze_authority']) {
                    $good[] = 'mint and freeze revoked [' . $L->add($acc['call'], $p['symbol'] . ' authorities', 'revoked', 'text', 'value.' . $mk . '.data.parsed.info', ['display' => 'Both revoked']) . ']';
                }
            } elseif (dig($info, 'mint_authority') === 'yes') {
                $reasons[] = ['k' => 'mint', 't' => 'mint authority still live [' . $L->add($ic, $p['symbol'] . ' mint authority', 'yes', 'text', 'data.attributes.mint_authority', ['display' => 'Active']) . ']'];
            }
            if (dig($info, 'is_honeypot') === 'yes') {
                $reasons[] = ['k' => 'honeypot', 't' => 'flagged as a honeypot [' . $L->add($ic, $p['symbol'] . ' honeypot flag', 'yes', 'text', 'data.attributes.is_honeypot', ['display' => 'Flagged']) . ']'];
            }
            $top10 = num(dig($info, 'holders.distribution_percentage.top_10'));
            if ($top10 !== null) {
                $e['top10'] = $L->add($ic, $p['symbol'] . ' top 10 holder share', $top10, 'pct_abs', 'data.attributes.holders.distribution_percentage.top_10');
                if ($top10 > $R['max_top10']) {
                    $reasons[] = ['k' => 'concentrated', 't' => 'top 10 hold ' . $L->t($e['top10'])];
                } else {
                    $good[] = 'top 10 hold ' . $L->t($e['top10']);
                }
            }
            $dev = num(dig($info, 'developer_holding_percentage'));
            if ($dev !== null && $dev > $R['max_dev']) {
                $reasons[] = ['k' => 'dev', 't' => 'deployer holds ' . $L->t($L->add($ic, $p['symbol'] . ' developer holding', $dev, 'pct_abs', 'data.attributes.developer_holding_percentage'))];
            }
            $gt = num(dig($info, 'gt_score'));
            if ($gt !== null) {
                $e['gt'] = $L->add($ic, $p['symbol'] . ' trust score', $gt, 'score', 'data.attributes.gt_score');
                if ($gt < $R['min_gt']) {
                    $reasons[] = ['k' => 'gt', 't' => 'trust score ' . $L->t($e['gt'])];
                }
            }
            if ($p['buys24'] >= 30 && $p['sells24'] === 0) {
                $reasons[] = ['k' => 'nosells', 't' => 'no sells against ' . $L->t($L->add($mc, $p['symbol'] . ' 24h buys', $p['buys24'], 'count', 'data.' . $pi . '.attributes.transactions.h24.buys')) . ' buys'];
            }
            if ($p['chg1h'] !== null && $p['chg1h'] <= -$R['max_drop_1h']) {
                $reasons[] = ['k' => 'dumping', 't' => 'down ' . $L->t($L->add($mc, $p['symbol'] . ' 1h change', $p['chg1h'], 'pct', 'data.' . $pi . '.attributes.price_change_percentage.h1')) . ' in 1h'];
            }
            $verdict = $reasons ? 'drop' : 'keep';
            if (!$reasons) {
                $passed++;
            }
            foreach ($reasons as $rs) {
                $reasonCount[$rs['k']] = (isset($reasonCount[$rs['k']]) ? $reasonCount[$rs['k']] : 0) + 1;
            }
            $pools[$k]['verdict'] = $verdict;
            $pools[$k]['reasons'] = array_column($reasons, 't');
            $pools[$k]['good'] = $good;
            $pools[$k]['e'] = $e;
            $pools[$k]['gt'] = $gt;
            $pools[$k]['top10'] = $top10;
            $pools[$k]['supply'] = $mi && $mi['is_mint'] ? $mi['supply'] : null;
            $pools[$k]['rk'] = array_column($reasons, 'k');
        }
        $ctx->end($s, 'ok', $passed . ' passed the first screen');

        // Launch forensics on the deepest pools that passed: bundles, snipers and the deployer.
        $cands = [];
        $seenMint = [];
        foreach ($pools as $k => $p) {
            if ($p['verdict'] === 'keep') {
                $cands[$k] = $p['liq'];
            }
        }
        arsort($cands);
        foreach (array_keys($cands) as $k) {
            if (isset($seenMint[$pools[$k]['mint']])) {
                unset($cands[$k]);
            }
            $seenMint[$pools[$k]['mint']] = true;
        }
        foreach (array_slice(array_keys($cands), 0, (int) env('SCOUT_LAUNCH_CHECKS', 3)) as $k) {
            $p = $pools[$k];
            $L->prefix = Token::stripNums($p['symbol']) . ': ';
            $ctx->tag = Token::stripNums($p['symbol']);
            $la = Launch::collect($ctx, $p['mint'], ['supply' => $p['supply'], 'symbol' => $p['symbol']], 2);
            $L->prefix = '';
            $ctx->tag = '';
            if (!$la['ok']) {
                continue;
            }
            $lf = $la['f'];
            $pools[$k]['launch'] = ['creator' => $la['data']['creator'], 'early_pct' => isset($lf['early_pct']) ? $L->v($lf['early_pct']) : null, 'creator_now' => isset($lf['creator_now']) ? $L->v($lf['creator_now']) : null];
            foreach (Launch::checks($L, $lf, $la['data']) as $chk) {
                if ($chk['status'] !== 'fail') {
                    continue;
                }
                if ($chk['key'] === 'bundle') {
                    $why = ['k' => 'bundle', 't' => 'bundled launch, ' . $L->t($lf['early_wallets']) . ' wallets took ' . $L->t($lf['early_pct']) . ' of supply in the first slots'];
                } elseif (isset($lf['creator_now']) && $L->v($lf['creator_now']) >= Launch::rules()['hold_fail']) {
                    $why = ['k' => 'deployer', 't' => 'deployer still holds ' . $L->t($lf['creator_now'])];
                } else {
                    $why = ['k' => 'deployer', 't' => 'deployer has ' . $L->t($lf['dead']) . ' dead tokens'];
                }
                if ($pools[$k]['verdict'] === 'keep') {
                    $passed--;
                }
                $pools[$k]['verdict'] = 'drop';
                $pools[$k]['reasons'][] = $why['t'];
                $pools[$k]['rk'][] = $why['k'];
                $reasonCount[$why['k']] = (isset($reasonCount[$why['k']]) ? $reasonCount[$why['k']] : 0) + 1;
            }
        }
        $s = $ctx->begin('score', 'Final scout verdicts');
        $f['kept'] = $L->derive('Pools that passed every rule', $passed, 'count', 'Pools with no drop reason', []);
        $f['dropped'] = $L->derive('Pools dropped', count($pools) - $passed, 'count', 'Pools with at least one drop reason', []);
        arsort($reasonCount);
        $labels = ['thin' => 'thin liquidity', 'quiet' => 'too few trades', 'mint' => 'live mint authority', 'freeze' => 'live freeze authority', 'ext' => 'a risky token extension', 'honeypot' => 'a honeypot flag', 'concentrated' => 'concentrated holders', 'dev' => 'a large deployer stake', 'gt' => 'a low trust score', 'nosells' => 'no sells at all', 'dumping' => 'a fast price collapse', 'bundle' => 'a bundled launch', 'deployer' => 'a risky deployer'];
        $top = [];
        foreach (array_slice($reasonCount, 0, 3, true) as $k => $n) {
            $top[] = ['label' => $labels[$k], 'n' => $n, 'e' => $L->derive('Pools dropped for ' . $labels[$k], $n, 'count', 'Pools with this drop reason', [])];
        }
        $ctx->end($s, 'ok', $passed . ' kept, ' . (count($pools) - $passed) . ' dropped');
        usort($pools, function ($a, $b) {
            if ($a['verdict'] !== $b['verdict']) {
                return $a['verdict'] === 'keep' ? -1 : 1;
            }
            return $b['liq'] <=> $a['liq'];
        });
        return ['ok' => true, 'subject' => self::subject(), 'f' => $f, 'data' => ['pools' => $pools, 'rules' => $R, 'top_reasons' => $top, 'seen' => $skippedSeen, 'mega_call' => $mc], 'checks' => [], 'risk' => null];
    }

    public static function subject(): array
    {
        return ['name' => 'New Solana pools', 'symbol' => 'SCOUT', 'image' => null, 'mint' => null];
    }

    public static function memo(array $S, Ledger $L): array
    {
        $f = $S['f'];
        if (!empty($S['empty'])) {
            return ['summary' => 'No new Solana pools to screen since the last run. ' . ($S['data']['seen'] ? 'The newest pools were already screened.' : ''), 'sections' => []];
        }
        $d = $S['data'];
        $p = 'Proofhound screened ' . $L->t($f['screened']) . ' new Solana pools created in the last ⟦' . $d['rules']['max_age_h'] . ' hours⟧. ' . $L->t($f['kept']) . ' passed every rule and ' . $L->t($f['dropped']) . ' were dropped.';
        if ($d['top_reasons']) {
            $bits = [];
            foreach ($d['top_reasons'] as $t) {
                $bits[] = $t['label'] . ' (' . $L->t($t['e']) . ')';
            }
            $p .= ' Most common reasons: ' . Token::listJoin($bits) . '.';
        }
        $sections = [];
        $kept = [];
        $dropped = [];
        foreach ($d['pools'] as $x) {
            if ($x['verdict'] === 'keep') {
                $kept[] = '- **' . Token::stripNums($x['symbol']) . '** (' . Token::stripNums($x['name']) . ', ' . Token::dexName((string) $x['dex']) . ', ' . $L->t($x['e']['age']) . ' old): ' . implode(', ', $x['good']) . '.';
            } else {
                $dropped[] = '- **' . Token::stripNums($x['symbol']) . '**: ' . implode('; ', $x['reasons']) . '.';
            }
        }
        if ($kept) {
            $sections[] = ['title' => 'Kept for a closer look', 'md' => implode("\n", $kept) . "\n- Passing the screen is not a buy signal. Open a full report before trading."];
        }
        if ($dropped) {
            $sections[] = ['title' => 'Dropped', 'md' => implode("\n", array_slice($dropped, 0, 12))];
        }
        return ['summary' => $p, 'sections' => $sections];
    }
}
