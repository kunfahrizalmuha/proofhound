<?php
// Proofhound command line.
//   php bin/proofhound.php run "is BONK safe?"     investigate and print the memo
//   php bin/proofhound.php scout                     screen new Solana pools now
//   php bin/proofhound.php cron                      run whatever is due (scout, watchlist)
//   php bin/proofhound.php loop                      keep running cron every minute
//   php bin/proofhound.php agent                     show the agent wallet that signs receipts
//   php bin/proofhound.php verify <signature>        check an onchain receipt
require dirname(__DIR__) . '/src/bootstrap.php';

use Proofhound\Agent;
use Proofhound\Anchor;
use Proofhound\Markdown;

$cmd = isset($argv[1]) ? $argv[1] : 'help';
$arg = isset($argv[2]) ? $argv[2] : '';

function out($s = '')
{
    fwrite(STDOUT, $s . PHP_EOL);
}

function printRun(array $res)
{
    if (!$res['ok']) {
        if (isset($res['choose'])) {
            out('Ambiguous: ' . $res['choose']['note']);
            foreach ($res['choose']['options'] as $o) {
                out('  ' . $o['symbol'] . '  ' . $o['name'] . '  ' . $o['mint']);
            }
            return;
        }
        out('Error: ' . $res['error']);
        return;
    }
    $r = $res['report'];
    out('# ' . $r['title'] . '  (' . $r['id'] . ', ' . $r['ms'] . ' ms)');
    out(Markdown::plain($r['summary']));
    foreach ($r['sections'] as $s) {
        out();
        out('## ' . $s['title']);
        out(preg_replace('/\s*\[(E\d+)\]/', ' [$1]', $s['md']));
    }
    out();
    out('Grounding: ' . $r['grounding']['grounded'] . ' of ' . $r['grounding']['total'] . ' figures traced.');
    foreach ($r['grounding']['flagged'] as $f) {
        out('  FLAG ' . $f['figure'] . ' :: ' . $f['sentence']);
    }
    $a = \Proofhound\Db::one('SELECT anchor_status, anchor_sig FROM runs WHERE id = ?', [$r['id']]);
    out('Receipt: ' . ($a['anchor_status'] ?: 'none') . ($a['anchor_sig'] ? ' ' . $a['anchor_sig'] : ''));
}

$progress = function ($type, $d) {
    if ($type === 'step' && $d['status'] !== 'running') {
        out('  [' . $d['status'] . '] ' . $d['label'] . ($d['detail'] ? ': ' . $d['detail'] : '') . ' (' . $d['ms'] . ' ms)');
    }
};

switch ($cmd) {
    case 'run':
        printRun(Agent::run($arg ?: 'BONK', $progress, ['source' => 'cli']));
        break;
    case 'scout':
        printRun(Agent::run('scout', $progress, ['kind' => 'scout', 'only_new' => $arg !== 'all', 'source' => 'cli']));
        break;
    case 'cron':
        out(json_enc(Agent::cron($arg === 'force')));
        break;
    case 'compact':
        // Errors are printed here: on a full volume the error log cannot be written.
        try {
            out(json_enc(\Proofhound\Db::compact($arg !== '' ? $arg : sys_get_temp_dir())));
        } catch (\Throwable $e) {
            out(json_enc(['ok' => false, 'error' => $e->getMessage()]));
        }
        break;
    case 'prune':
        out(json_enc(['raw_responses_removed' => \Proofhound\Store::prune($arg !== '' ? (int) $arg : 5)]));
        break;
    case 'loop':
        out('Proofhound loop started. Ctrl+C to stop.');
        while (true) {
            $r = Agent::cron(false);
            out(gmdate('H:i:s') . ' ' . json_enc($r));
            sleep(60);
        }
        break;
    case 'agent':
        $st = Anchor::status();
        out(json_enc($st));
        if ($st['ok'] && !$st['funded']) {
            out('Fund this address with a little SOL on ' . $st['cluster'] . ' so the agent can sign receipts: ' . $st['address']);
            if ($st['cluster'] === 'devnet') {
                out('Free devnet SOL: https://faucet.solana.com');
            }
        }
        break;
    case 'telegram':
        if (!\Proofhound\Telegram::enabled()) {
            out('Set TELEGRAM_BOT_TOKEN in .env first.');
            break;
        }
        @set_time_limit(0);
        \Proofhound\Telegram::api('deleteWebhook', []);
        $s = \Proofhound\Telegram::setup();
        out('Telegram bot polling (commands ' . ($s['ok'] ? 'set' : 'not set: ' . $s['error']) . '). Ctrl+C to stop.');
        while (true) {
            \Proofhound\Telegram::pollOnce(25);
        }
        break;
    case 'telegram-webhook':
        out(json_enc(\Proofhound\Telegram::setWebhook($arg ?: \Proofhound\Agent::publicUrl(''))));
        break;
    case 'verify':
        out(json_enc(Anchor::verify($arg)));
        break;
    case 'eval':
        $ev = \Proofhound\Evals::run($arg !== 'nollm');
        $v = $ev['verifier'];
        out(!empty($v['ok']) ? 'Verifier: caught ' . $v['tally']['flag'][1] . ' of ' . $v['tally']['flag'][0] . ' fabrications, kept ' . $v['tally']['pass'][1] . ' of ' . $v['tally']['pass'][0] . ' true figures.' : 'Verifier suite: ' . $v['error']);
        if (!empty($v['cases'])) {
            foreach ($v['cases'] as $c) {
                if (!$c['right']) {
                    out('  MISS [' . $c['group'] . '] ' . $c['text'] . ' => ' . $c['got']);
                }
            }
        }
        out(!empty($ev['llm']['ok']) ? 'LLM traps: ' . count($ev['llm']['rows']) . ' run.' : 'LLM traps: ' . (isset($ev['llm']['error']) ? $ev['llm']['error'] : 'skipped'));
        break;
    case 'trader':
        out(json_enc($arg === 'stats' ? \Proofhound\Trader::state() : \Proofhound\Trader::cycle()));
        break;
    case 'smart':
        out(json_enc(\Proofhound\Smart::cycle()));
        break;
    case 'dryrun':
        @set_time_limit(0);
        $res = \Proofhound\DryRun::run(function ($s) {
            out($s);
        }, ['nollm' => $arg === 'nollm']);
        out('');
        out(sprintf('%d passed, %d failed, %d skipped, %d notes in %ds. Nothing was sent to mainnet.', $res['count']['pass'], $res['count']['fail'], $res['count']['skip'], $res['count']['note'], $res['secs']));
        exit($res['count']['fail'] ? 1 : 0);
    default:
        out('Commands: run "<query>" | scout [all] | cron [force] | prune [days] | compact [tmpdir] | loop | agent | trader [stats] | smart | eval [nollm] | dryrun [nollm] | verify <signature> | telegram | telegram-webhook <public url>');
}
