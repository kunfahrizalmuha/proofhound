<?php
namespace Proofhound;

// Deterministic risk rules. A check never invents data: with no evidence it
// reports "unknown" and costs nothing, and the coverage line says so.
class Risk
{
    // Weight of a failed check; a caution costs a third of it.
    const WEIGHTS = [
        'mint_authority' => 30,
        'freeze_authority' => 25,
        'token_program' => 30,
        'honeypot' => 40,
        'sell_route' => 35,
        'liquidity' => 25,
        'depth' => 12,
        'concentration' => 15,
        'dev_holding' => 15,
        'gt_score' => 10,
        'pool_age' => 15,
        'activity' => 8,
        'flow' => 8,
        'price_gap' => 15,
        'listing' => 6,
        'socials' => 6,
        'stable_share' => 15,
        'wallet_concentration' => 20,
        'exit_liquidity' => 20,
        'risky_holdings' => 30,
        'authenticity' => 30,
        'holder_trend' => 8,
        'wash' => 12,
        'bundle' => 15,
        'deployer' => 15,
        'lp_lock' => 20,
        'sell_sim' => 35,
    ];

    // Failing any of these puts the token at High risk or worse whatever the score.
    const CRITICAL = ['mint_authority', 'freeze_authority', 'token_program', 'honeypot', 'sell_route', 'authenticity', 'sell_sim'];

    public static function check(string $key, string $label, string $status, string $detail, array $evidence = []): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $status,
            'detail' => $detail,
            'evidence' => array_values(array_filter($evidence)),
        ];
    }

    public static function score(array $checks, Ledger $L): array
    {
        $risk = 0.0;
        $fails = 0;
        $warns = 0;
        $passes = 0;
        $unknown = 0;
        $criticalFail = false;
        $mult = Calibrate::multipliers();
        foreach ($checks as $c) {
            $w = (isset(self::WEIGHTS[$c['key']]) ? self::WEIGHTS[$c['key']] : 8) * (isset($mult[$c['key']]) ? (float) $mult[$c['key']] : 1.0);
            if ($c['status'] === 'fail') {
                $risk += $w;
                $fails++;
                if (in_array($c['key'], self::CRITICAL, true)) {
                    $criticalFail = true;
                }
            } elseif ($c['status'] === 'warn') {
                $risk += $w / 3;
                $warns++;
            } elseif ($c['status'] === 'pass') {
                $passes++;
            } else {
                $unknown++;
            }
        }
        $score = (int) min(100, round($risk));
        $level = self::level($score);
        if ($criticalFail && in_array($level, ['Low', 'Moderate'], true)) {
            $level = 'High';
        }
        $total = count($checks);
        $eScore = $L->derive('Risk score', $score, 'count', 'Sum of weights of failed checks plus one third of the weights of caution checks, capped at 100. Weights are the published rule weights times the calibration multipliers on the track record page. Higher means riskier.', [], ['display' => $score . '/100']);
        $eFails = $L->derive('Failed checks', $fails, 'count', 'Count of checks with status Fail', []);
        $eWarns = $L->derive('Caution checks', $warns, 'count', 'Count of checks with status Caution', []);
        $ePass = $L->derive('Passed checks', $passes, 'count', 'Count of checks with status Pass', []);
        $eKnown = $L->derive('Checks with data', $total - $unknown, 'count', 'Checks that had enough data to decide', []);
        $eTotal = $L->derive('Checks run', $total, 'count', 'All checks in the rule set', []);
        return [
            'score' => $score,
            'level' => $level,
            'fails' => $fails,
            'warns' => $warns,
            'passes' => $passes,
            'unknown' => $unknown,
            'total' => $total,
            'critical_fail' => $criticalFail,
            'e' => ['score' => $eScore, 'fails' => $eFails, 'warns' => $eWarns, 'passes' => $ePass, 'known' => $eKnown, 'total' => $eTotal],
        ];
    }

    public static function level(int $score): string
    {
        if ($score >= 70) {
            return 'Critical';
        }
        if ($score >= 45) {
            return 'High';
        }
        if ($score >= 20) {
            return 'Moderate';
        }
        return 'Low';
    }
}
