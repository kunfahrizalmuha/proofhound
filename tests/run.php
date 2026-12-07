<?php
// Offline test suite: php tests/run.php   (no network, no API keys needed)
require dirname(__DIR__) . '/src/bootstrap.php';

use Proofhound\Agent;
use Proofhound\Attest;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Markdown;
use Proofhound\Pda;
use Proofhound\Resolver;
use Proofhound\Risk;
use Proofhound\Skills\Compare;
use Proofhound\Solana;
use Proofhound\Squads;
use Proofhound\Verifier;
use Proofhound\Watcher;

$pass = 0;
$fail = 0;
function t(string $name, bool $ok, string $detail = '')
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        fwrite(STDOUT, "  ok    $name\n");
    } else {
        $fail++;
        fwrite(STDOUT, "  FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n");
    }
}
function section(string $s)
{
    fwrite(STDOUT, "\n$s\n");
}

section('Base58 and addresses');
foreach (['11111111111111111111111111111111', Solana::MEMO, Solana::WSOL, 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263'] as $a) {
    $raw = b58_decode($a);
    t("roundtrip $a", strlen($raw) === 32 && b58_encode($raw) === $a);
}
t('rejects bad base58', b58_decode('0OIl') === null);
t('is_sol_address valid', is_sol_address('JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN'));
t('is_sol_address rejects short', !is_sol_address('abc'));
t('address from a pasted DEX link', Resolver::extractAddress('https://dexscreener.com/solana/DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263') === 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263');

section('Number formats');
t('usd small price, 4 significant digits', Format::usd(0.000001726086) === '$0.000001726');
t('usd compact millions', Format::usd(1263451.2, true) === '$1.26M');
t('usd compact keeps trailing zeros of whole numbers (regression: $6K)', Format::usd(599743.82, true) === '$600K', Format::usd(599743.82, true));
t('pct signed with real minus', Format::pct(-3.14159) === "\u{2212}3.14%");
t('pct zero is unsigned', Format::pct(0.001) === '0.00%');
t('hours to minutes', Format::hours(0.05) === '3 minutes');
t('hours to days', Format::hours(1430.7) === '59.6 days');

section('Verifier');
$L = new Ledger();
$c = $L->addCall(['source' => 'coingecko', 'label' => 't', 'endpoint' => '/x', 'url' => 'u', 'status' => 200, 'ok' => true, 'ms' => 1, 'cached' => false, 'fetched_at' => 'now', 'age' => 0], []);
$e1 = $L->add($c, 'Liquidity', 1263451.2, 'usd_c', 'a');
$e2 = $L->add($c, 'Top 10', 40.78, 'pct_abs', 'b');
$e3 = $L->add($c, 'Holders', 1015117, 'count', 'c');
$e4 = $L->add($c, 'Pool age', 34336.8, 'hours', 'd');
$v = Verifier::check("Liquidity is $1.26M [$e1] and the top 10 hold 40.8% [$e2] across 1,015,117 [$e3] holders.", $L);
t('grounded sentence passes', $v['ok'] && $v['total'] === 3, json_encode($v));
$v = Verifier::check("Analysts expect a 35% rally to $9.99 next week [$e1].", $L);
t('invented figures are flagged (regression: adjacency)', count($v['flagged']) === 2, json_encode(array_column($v['flagged'], 'figure')));
$v = Verifier::check("Liquidity is 40.78% [$e1].", $L);
t('unit mismatch is flagged', !$v['ok']);
$v = Verifier::check("Down 24h and 7d, above the ⟦35%⟧ line, top 10 only.", $L);
t('windows, rules and "top 10" are not figures', $v['total'] === 0, json_encode($v));
$v = Verifier::check("The oldest pool is 1,430.7 days [$e4] old.", $L);
t('days converted for hour evidence', $v['ok'] && $v['total'] === 1);
$v = Verifier::check("Cites evidence that does not exist [E999].", $L);
t('unknown evidence IDs are flagged', !$v['ok']);

section('Ledger');
$L2 = new Ledger();
$c2 = $L2->addCall(['source' => 'coingecko', 'label' => 't', 'endpoint' => '/x', 'url' => 'u', 'status' => 200, 'ok' => true, 'ms' => 1, 'cached' => false, 'fetched_at' => 'now', 'age' => 0], []);
$a = $L2->derive('Risk score', 5, 'count', 'f', []);
$L2->prefix = 'WIF: ';
$b = $L2->derive('Risk score', 9, 'count', 'f', []);
t('prefix keeps two tokens apart in one ledger', $a !== $b && $L2->v($b) === 9);
t('identical evidence is deduplicated', $L2->add($c2, 'x', 1, 'count', 'p') === $L2->add($c2, 'x', 1, 'count', 'p'));

section('Markdown');
$h = Markdown::render('<script>alert(1)</script> **bold** [E3]');
t('HTML is escaped', strpos($h, '<script>') === false && strpos($h, '&lt;script&gt;') !== false);
t('evidence tags become buttons', strpos($h, 'data-e="E3"') !== false);
t('rule markers render as rules', strpos(Markdown::render('above ⟦35%⟧'), 'class="rule"') !== false);

section('Risk engine');
$L3 = new Ledger();
$r = Risk::score([Risk::check('liquidity', 'x', 'warn', ''), Risk::check('activity', 'x', 'pass', '')], $L3);
t('a caution costs a third of the weight', $r['score'] === 8 && $r['level'] === 'Low', json_encode($r));
$r = Risk::score([Risk::check('mint_authority', 'x', 'fail', '')], $L3);
t('a critical fail forces at least High', $r['level'] === 'High', $r['level']);
t('levels', Risk::level(19) === 'Low' && Risk::level(20) === 'Moderate' && Risk::level(45) === 'High' && Risk::level(70) === 'Critical');

section('Solana mint analysis');
$mi = Solana::analyzeMint(['owner' => Solana::TOKEN_2022, 'data' => ['parsed' => ['type' => 'mint', 'info' => ['decimals' => 6, 'supply' => '1000000', 'mintAuthority' => null, 'freezeAuthority' => null, 'extensions' => [['extension' => 'permanentDelegate', 'state' => ['delegate' => 'Abc']], ['extension' => 'transferFeeConfig', 'state' => ['newerTransferFee' => ['transferFeeBasisPoints' => 100]]]]]]]]);
t('Token-2022 permanent delegate fails', $mi['risks'][0]['key'] === 'permanentDelegate' && $mi['risks'][0]['level'] === 'fail');
t('transfer fee under 5% is a caution', $mi['risks'][1]['level'] === 'warn' && $mi['risks'][1]['bps'] === 100);
t('supply uses decimals', $mi['supply'] == 1.0);

section('Transactions');
$kp = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($kp);
$pk = b58_encode(sodium_crypto_sign_publickey($kp));
$tx = Solana::memoTx($sk, '11111111111111111111111111111111', 'proofhound:v1:test:abc');
$raw = base64_decode($tx['tx']);
t('memo tx signature verifies', sodium_crypto_sign_verify_detached(substr($raw, 1, 64), substr($raw, 65), sodium_crypto_sign_publickey($kp)));
$msg = Solana::compileLegacy([['program' => Solana::MEMO, 'keys' => [[$pk, true, false]], 'data' => 'hi'], ['program' => Solana::SYSTEM, 'keys' => [['MfDuWeqSHEqTFVYZ7LoexgAK9dxk7cy4DFJWjWMGVWa', false, true]], 'data' => '']], $pk, '11111111111111111111111111111111');
t('legacy header: 1 signer, 0 readonly signed, 2 readonly unsigned', ord($msg[0]) === 1 && ord($msg[1]) === 0 && ord($msg[2]) === 2);
t('fee payer is the first account key', substr($msg, 4, 32) === sodium_crypto_sign_publickey($kp));
t('unsigned wrap has a zero placeholder signature', substr(base64_decode(Solana::wrapMessage($msg, [])), 1, 64) === str_repeat("\0", 64));

section('PDAs (needs gmp)');
if (function_exists('gmp_init')) {
    $ata = Pda::find([b58_decode('MfDuWeqSHEqTFVYZ7LoexgAK9dxk7cy4DFJWjWMGVWa'), b58_decode(Solana::TOKEN), b58_decode(Solana::USDC)], 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL')[0];
    t('associated token account matches mainnet', $ata === '8VYWdU14V78rcDepwmNt54bb1aam5qVUMUpEtW8oCn1E', $ata);
    t('Squads vault PDA matches mainnet', Squads::vault('18onMhodLeNPhnPrdVedsjPp2nzWqJXSL38snsojQq9') === '5bwoSNtDkpUsD6Sw77mohdLkeWPSeMjJY78YE9NTx4fC');
} else {
    t('gmp available', false, 'install the gmp extension');
}

section('Solana Attestation Service encoding');
$verdict = ['mint' => 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263', 'level' => 'Low', 'score' => 5, 'figures' => 96, 'traced' => 96, 'report' => 'abc123', 'hash' => str_repeat('a', 64)];
t('verdict encode/decode roundtrip', Attest::decode(Attest::encode($verdict)) === $verdict);
t('daily nonce is 32 bytes and changes by date', strlen(Attest::nonce('x', '2026-12-06')) === 32 && Attest::nonce('x', '2026-12-06') !== Attest::nonce('x', '2026-12-07'));

section('Squads message compiler');
$vault = '5bwoSNtDkpUsD6Sw77mohdLkeWPSeMjJY78YE9NTx4fC';
$m = Squads::compileMessage([['programId' => Solana::MEMO, 'accounts' => [['pubkey' => $vault, 'isSigner' => true, 'isWritable' => true], ['pubkey' => Solana::USDC, 'isSigner' => false, 'isWritable' => false]], 'data' => base64_encode('hi')]], $vault, ['DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263' => [Solana::USDC]]);
t('one signer, vault first, lookup used for a table account', ord($m[0]) === 1 && ord($m[1]) === 1 && substr($m, 4, 32) === b58_decode($vault) && ord($m[3]) === 2, bin2hex(substr($m, 0, 4)));

section('Rules, routing and parsing');
$rr = Watcher::parseRule('BONK drops 10% or liquidity falls 25%');
t('natural-language rule', $rr['q'] === 'BONK' && $rr['move_pct'] == 10 && $rr['liq_drop_pct'] == 25 && $rr['dir'] === 'down', json_encode($rr));
$rr = Watcher::parseRule('alert me when WIF pumps 20%');
t('rule direction up', $rr['q'] === 'WIF' && $rr['dir'] === 'up' && $rr['move_pct'] == 20);
t('compare terms', Compare::terms('BONK vs WIF vs PENGU') === ['BONK', 'WIF', 'PENGU']);
t('intent: move', Agent::baseIntent('why did WIF pump today?') === 'move');
t('intent: compare', Agent::baseIntent('BONK vs WIF') === 'compare');
t('intent: guard', Agent::baseIntent('guard 1 SOL of JUP') === 'guard');
t('intent: brief', Agent::baseIntent('solana market brief') === 'brief');
t('intent: wallet', Agent::baseIntent('x-ray my wallet') === 'wallet');
t('intent: token', Agent::baseIntent('BONK') === 'token');
t('ticker terms skip filler words', Resolver::terms('is $BONK safe to buy?')[0] === 'BONK');

section('Trading agent and new skills');
t('intent: backtest', Agent::baseIntent('backtest the trader on WIF') === 'backtest');
t('intent: post-mortem', Agent::baseIntent('post-mortem on XYZ') === 'postmortem');
t('intent: narratives', Agent::baseIntent('which narratives are heating up?') === 'narrative');
t('intent: peg check', Agent::baseIntent('stablecoin peg check') === 'depeg');
t('backtest wording still finds the ticker', Resolver::terms('Backtest the trader on WIF')[0] === 'WIF');
// A versioned transaction with one signer: the agent's signature must verify over the message bytes.
$kp2 = sodium_crypto_sign_keypair();
$msgV = chr(0x80) . str_repeat("\x01", 120);
$unsigned = base64_encode(chr(1) . str_repeat("\0", 64) . $msgV);
$signed = base64_decode(\Proofhound\Trader::signVersioned($unsigned, sodium_crypto_sign_secretkey($kp2)));
t('trader signs a versioned transaction as fee payer', sodium_crypto_sign_verify_detached(substr($signed, 1, 64), substr($signed, 65), sodium_crypto_sign_publickey($kp2)) && substr($signed, 65) === $msgV);
$payTo = 'C2rBpvVfxmexR67zQhLbQuT2sBytqFfqY9QXguC77JjU';
$ref = 'FwBfST1k6WnGYaPHr6Vjtf79CZumdUbk9SdenjbHmoFr';
$ptx = ['meta' => ['err' => null], 'transaction' => ['message' => [
    'accountKeys' => [['pubkey' => 'MfDuWeqSHEqTFVYZ7LoexgAK9dxk7cy4DFJWjWMGVWa'], ['pubkey' => $payTo], ['pubkey' => $ref], ['pubkey' => Solana::SYSTEM]],
    'instructions' => [['program' => 'system', 'parsed' => ['type' => 'transfer', 'info' => ['source' => 'MfDuWeqSHEqTFVYZ7LoexgAK9dxk7cy4DFJWjWMGVWa', 'destination' => $payTo, 'lamports' => 1000000]]]],
]]];
t('x402: a transfer with the reference pays', \Proofhound\Paywall::checkTransfer($ptx, $payTo, 1000000, $ref)['ok']);
t('x402: too little does not pay', !\Proofhound\Paywall::checkTransfer($ptx, $payTo, 2000000, $ref)['ok']);
$noRef = $ptx;
$noRef['transaction']['message']['accountKeys'][2]['pubkey'] = Solana::USDC;
t('x402: a transfer without the reference does not pay', !\Proofhound\Paywall::checkTransfer($noRef, $payTo, 1000000, $ref)['ok']);
$wrongTo = $ptx;
$wrongTo['transaction']['message']['instructions'][0]['parsed']['info']['destination'] = Solana::USDC;
t('x402: a transfer to someone else does not pay', !\Proofhound\Paywall::checkTransfer($wrongTo, $payTo, 1000000, $ref)['ok']);
$L5 = new Ledger();
$c5 = $L5->addCall(['source' => 'solana-rpc', 'label' => 't', 'endpoint' => 'getBlock', 'url' => 'u', 'status' => 200, 'ok' => true, 'ms' => 1, 'cached' => false, 'fetched_at' => 'now', 'age' => 0], []);
$lf = ['early_wallets' => $L5->derive('w', 6, 'count', 'f', []), 'early_pct' => $L5->derive('p', 31.5, 'pct_abs', 'f', []), 'creator_now' => $L5->add($c5, 'h', 45.0, 'pct_abs', 'x')];
$lc = \Proofhound\Skills\Launch::checks($L5, $lf, ['creator' => 'MfDuWeqSHEqTFVYZ7LoexgAK9dxk7cy4DFJWjWMGVWa']);
t('launch: six wallets taking 31.5% is a bundle', $lc[0]['key'] === 'bundle' && $lc[0]['status'] === 'fail');
t('launch: a deployer holding 45% fails', $lc[1]['key'] === 'deployer' && $lc[1]['status'] === 'fail');
t('markdown: internal links render, script links do not', strpos(Markdown::inline('[a](/r/x1)'), '<a href="/r/x1">a</a>') !== false && strpos(Markdown::inline('[b](javascript:alert(1))'), '<a') === false);
$L6 = new Ledger();
$c6 = $L6->addCall(['source' => 'x', 'label' => 't', 'endpoint' => '/x', 'url' => 'u', 'status' => 200, 'ok' => true, 'ms' => 1, 'cached' => false, 'fetched_at' => 'now', 'age' => 0], []);
$e6 = $L6->add($c6, 'Liq', 74000000, 'usd_c', 'a');
t('verifier: a shortened address is not a ratio (regression: 89x8...)', Verifier::check("Another token (89x8\u{2026}wYkP) has \$74M [$e6].", $L6)['ok']);
t('verifier: an invented ratio is still caught', !Verifier::check('It moved 89x overnight.', $L6)['ok']);
if (function_exists('gmp_init')) {
    t('Pyth SOL/USD price account matches mainnet', \Proofhound\Pyth::account('SOL') === '7UVimffxr9ow1uXYxsr4LHAcV58mLzhmwaeKvJ1pjLiE');
}

// AI trader guardrails: the model's draft is parsed, normalized and held to the ledger before anything trades.
$ai = function ($m, ...$a) {
    $r = new ReflectionMethod(\Proofhound\Skills\AiTrade::class, $m);
    $r->setAccessible(true);
    return $r->invoke(null, ...$a);
};
$L7 = new Ledger();
$c7 = $L7->addCall(['source' => 'x', 'label' => 't', 'endpoint' => '/x', 'url' => 'u', 'status' => 200, 'ok' => true, 'ms' => 1, 'cached' => false, 'fetched_at' => 'now', 'age' => 0], []);
$e7a = $L7->add($c7, 'MIHAO: 24h volume', 572000, 'usd_c', 'a');
$e7b = $L7->add($c7, 'MIHAO: Price impact of the buy', 0.34, 'pct_abs', 'b');
$e7c = $L7->add($c7, 'MIHAO: Round-trip cost', 1.27, 'pct_abs', 'c');
$mint7 = 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN';
$j7 = $ai('parse', "Here is my decision:\n{\"view\": \"Calm.\", \"decisions\": [{\"action\": \"BUY\", \"symbol\": \"\$mihao\", \"thesis\": \"t\"}, {\"action\": \"short\", \"mint\": \"$mint7\"}, {\"action\": \"buy\", \"mint\": \"$mint7\", \"thesis\": \"again\"}]}");
t('ai trader: JSON is found inside surrounding text', is_array($j7) && $j7['view'] === 'Calm.');
$n7 = $ai('normalize', $j7, ['seen' => [$mint7 => 'MIHAO'], 'open' => []]);
t('ai trader: a ticker resolves to a seen mint, unknown actions and duplicates are dropped', count($n7) === 1 && $n7[0]['mint'] === $mint7 && $n7[0]['action'] === 'buy' && $n7[0]['symbol'] === 'MIHAO');
$d7 = [
    ['action' => 'buy', 'mint' => $mint7, 'symbol' => 'MIHAO', 'thesis' => "Volume \$572K [$e7a] and a round-trip cost of 1.27% [$e7c]."],
    ['action' => 'buy', 'mint' => $mint7, 'symbol' => 'MIHAO', 'thesis' => "Round-trip cost 1.27% [$e7b]."],
    ['action' => 'buy', 'mint' => $mint7, 'symbol' => 'MIHAO', 'thesis' => 'It looks strong.'],
    ['action' => 'hold', 'mint' => $mint7, 'symbol' => 'MIHAO', 'thesis' => 'Nothing changed since entry.'],
];
$b7 = $ai('audit', "Volume was \$572K [$e7a].", $d7, $L7);
t('ai trader: a fully traced thesis passes', !isset($b7[0]) && !isset($b7['view']));
t('ai trader: a figure with the tag of a different figure is thrown out (the live MIHAO case)', isset($b7[1]) && $b7[1][0]['figure'] === '1.27%');
t('ai trader: a buy with no figure at all is thrown out, a hold without figures is fine', isset($b7[2]) && $b7[2] === [] && !isset($b7[3]));
t('ai trader: a stored thesis keeps no evidence tags', $ai('plainThesis', "Volume \$572K [$e7a], cost 1.27% [$e7c].") === 'Volume $572K, cost 1.27%.');
t('intent: "run the ai trader" is the AI trader', \Proofhound\Agent::baseIntent('run the ai trader') === 'aitrade');

// Registry: every skill is complete and addressable once, everywhere.
$reg = \Proofhound\Skills\Registry::all();
t('registry: all twenty agents plus the swap load', count($reg) === 21, implode(',', array_keys($reg)));
t('locale: upper-casing a symbol keeps UTF-8 intact (Windows starts PHP in code page 1252)', strtoupper("\u{5927}a") === "\u{5927}A");
$bad = [];
foreach ($reg as $k => $m) {
    foreach (['kind', 'label', 'needs', 'cmd', 'mcp', 'plan', 'blurb', 'emoji'] as $key) {
        if (!isset($m[$key]) || $m[$key] === '') {
            $bad[] = $k . '.' . $key;
        }
    }
    if (!in_array($m['needs'], ['none', 'token', 'coin', 'wallet', 'query'], true) || preg_match('/[\x{2013}\x{2014}]/u', $m['blurb'] . $m['plan'] . $m['label'])) {
        $bad[] = $k . ' needs or dash';
    }
}
t('registry: every meta is complete, with no dashes', !$bad, implode(', ', $bad));
t('registry: every agent has its own emoji', count(array_unique(array_column($reg, 'emoji'))) === count($reg));
t('registry: kinds, commands and MCP names are unique', count(array_unique(array_column($reg, 'cmd'))) === count($reg) && count(array_unique(array_column($reg, 'mcp'))) === count($reg));
$routes = ['rug pull watch BONK' => ['liquidity', 'BONK'], 'top traders of JUP' => ['traders', 'JUP'], 'money trail 5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1' => ['trail', '5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1'], 'what is this wallet buying 5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1' => ['trades', '5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1'], 'supply check JUP' => ['supply', 'JUP'], 'price swings WIF' => ['swings', 'WIF'], 'chart check BONK' => ['chart', 'BONK'], 'is solana congested?' => ['network', ''], 'busiest DEXes' => ['dexes', ''], 'pump.fun tokens about to graduate' => ['launchpad', ''], 'SOL funding' => ['derivs', 'SOL'], 'Where to sell JUP?' => ['venues', 'JUP'], 'Whales of BONK' => ['whales', 'BONK'], 'New listings' => ['listings', ''], 'BONK' => ['token', null], 'why did WIF move' => ['move', null], 'risk on BONK' => ['token', null]];
$miss = [];
foreach ($routes as $q => $want) {
    $k = \Proofhound\Agent::intent($q);
    $m = \Proofhound\Skills\Registry::get($k);
    if ($k !== $want[0] || ($want[1] !== null && (!$m || \Proofhound\Skills\Registry::argFrom($q, $m) !== $want[1]))) {
        $miss[] = $q . ' -> ' . $k;
    }
}
t('registry: plain requests reach the right agent with the right argument, and token questions stay token questions', !$miss, implode('; ', $miss));
t('registry: a wallet address never triggers a market-wide agent', \Proofhound\Skills\Registry::intent('treasury check 5Q544fKrFoe6tsEbD7S8EmxGTJYAKtTVhAW5Q5pge4j1') === null);

// Demo account accounting, offline: a sale releases its share of cost, a buy carries the value paid.
$dc = 'f' . str_repeat('9', 31);
\Proofhound\Demo::reset($dc);
\Proofhound\Db::exec('INSERT INTO demo_accounts (client, created_at) VALUES (?, ?)', [$dc, time()]);
\Proofhound\Db::exec('INSERT INTO demo_balances (client, mint, symbol, decimals, amount, cost_usd, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$dc, \Proofhound\Solana::WSOL, 'SOL', 9, 10, 600, time()]);
\Proofhound\Demo::settle($dc, ['mint' => \Proofhound\Solana::WSOL, 'symbol' => 'SOL'], ['mint' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 'symbol' => 'JUP', 'decimals' => 6], 2.5, 300, 150, null, 'you');
$sol = \Proofhound\Demo::row($dc, \Proofhound\Solana::WSOL);
$jup = \Proofhound\Demo::row($dc, 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN');
t('demo: a swap moves balances and cost basis', abs($sol['amount'] - 7.5) < 1e-9 && abs($sol['cost_usd'] - 450) < 1e-6 && abs($jup['amount'] - 300) < 1e-9 && abs($jup['cost_usd'] - 150) < 1e-6);
\Proofhound\Demo::settle($dc, ['mint' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 'symbol' => 'JUP'], ['mint' => \Proofhound\Solana::WSOL, 'symbol' => 'SOL', 'decimals' => 9], 300, 2.6, 156, null, 'you');
t('demo: selling a whole position removes it and records two trades', !\Proofhound\Demo::row($dc, 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN') && count(\Proofhound\Demo::history($dc)) === 2);
$mm = \Proofhound\Demo::setMandate($dc, ['on' => true, 'max_trade_sol' => 99, 'max_positions' => 0, 'risk' => 'Anything', 'stop_loss' => 1, 'every' => 5]);
t('demo: a mandate is clamped to safe bounds', $mm['max_trade_sol'] === 5.0 && $mm['max_positions'] === 1 && $mm['risk'] === 'Moderate' && $mm['stop_loss'] === 3.0 && $mm['every'] === 30);
\Proofhound\Demo::reset($dc);

// Catalog: every feature has a guide, every registry agent is listed automatically, A to Z.
$cat = \Proofhound\Catalog::all();
$labels = array_column($cat, 'label');
$sorted = $labels;
usort($sorted, 'strcasecmp');
t('catalog: entries are listed A to Z', $labels === $sorted);
$missing = [];
foreach (\Proofhound\Skills\Registry::all() as $k => $m) {
    if (empty($m['hidden']) && !isset($cat[$k])) {
        $missing[] = $k;
    }
}
t('catalog: every registry agent appears without being listed by hand', !$missing, implode(',', $missing));
$noGuide = [];
foreach ($cat as $s => $e) {
    if (empty($e['does']) || empty($e['use']) || empty($e['read']) || !in_array($e['cat'], \Proofhound\Catalog::CATS, true) || preg_match('/[\x{2013}\x{2014}]/u', json_encode($e, JSON_UNESCAPED_UNICODE))) {
        $noGuide[] = $s;
    }
}
t('catalog: every entry has a guide (what it does, how to use it, how to read it) and no dashes', !$noGuide, implode(',', $noGuide));
$src = \Proofhound\Catalog::sources(\Proofhound\Catalog::get('regime')['classes']);
t('catalog: data sources are read from the code', in_array('/global/market_cap_chart', $src['coingecko'], true));

// Token card: compact prices and ages read the way traders write them.
$tg = function ($m, ...$a) {
    $r = new ReflectionMethod(\Proofhound\Telegram::class, $m);
    $r->setAccessible(true);
    return $r->invoke(null, ...$a);
};
t('card: a tiny price is written with its zero count ($0.0₄1048)', $tg('px', 0.00001048) === "\$0.0\u{2084}1048" && $tg('px', 0.0000007153, 'SOL') === "0.0\u{2086}7153 SOL");
t('card: normal prices stay plain', $tg('px', 1.26) === '$1.26' && $tg('px', 0.0123) === '$0.0123');
$longLinks = str_repeat('<a href="https://t.me/proofhoundbot?start=b_abcdefghij_12">' . "\u{1F534}" . '</a>', 70);
t('card: seventy linked squares are never cut, since Telegram counts only the visible text', $tg('cut', $longLinks) === $longLinks);
t('card: ages read 12m, 7h, 3d', $tg('age', 0.2) === '12m' && $tg('age', 7.4) === '7h' && $tg('age', 80) === '3d');

// The bot speaks plainly: every agent has a plain name and description, and no screen text uses dashes.
// One name per agent everywhere (docs/VOCABULARY.md): the website, MCP and the bot all read meta().
$vocab = ['regime' => 'Market mood', 'derivs' => 'Futures bets', 'listings' => 'New coins', 'venues' => 'Best place to sell', 'xstocks' => 'Stocks on Solana', 'treasuries' => 'Companies holding SOL', 'whales' => 'Whale watch', 'nft' => 'NFT check', 'coach' => 'Portfolio coach', 'timemachine' => 'What if I had bought', 'liquidity' => 'Rug pull watch', 'traders' => 'Top traders', 'trail' => 'Money trail', 'trades' => 'Wallet trades', 'supply' => 'Supply check', 'swings' => 'Price swings', 'chart' => 'Chart check', 'network' => 'Network check', 'dexes' => 'Busiest DEXes', 'launchpad' => 'About to graduate'];
$plainMissing = [];
foreach (\Proofhound\Skills\Registry::all() as $k => $m) {
    if (empty($m['hidden']) && (!isset($vocab[$k]) || $m['label'] !== $vocab[$k] || trim((string) $m['blurb']) === '')) {
        $plainMissing[] = $k . '=' . $m['label'];
    }
}
t('vocabulary: every agent carries its plain name and a description', !$plainMissing, implode(', ', $plainMissing));
t('bot: no en or em dashes anywhere in the bot', !preg_match('/[\x{2013}\x{2014}]/u', file_get_contents(PH_ROOT . '/src/Telegram.php')));

// The plain feature names people now see also work as requests.
$ix = function ($q) {
    return \Proofhound\Agent::baseIntent($q);
};
t('intent: plain names route to their feature', $ix("Test the robot's rules on WIF") === 'backtest' && $ix('check before I buy 1 SOL JUP') === 'guard' && $ix('why it crashed PINU') === 'postmortem' && $ix('hot themes') === 'narrative' && $ix("today's summary") === 'brief' && $ix('AI robot') === 'aitrade' && $ix('is BONK safe?') === 'token');

// Rate limits: every wait format the provider uses is understood, including milliseconds.
t('llm: rate-limit waits read in ms, s and m+s', abs(\Proofhound\Llm::waitSeconds('Please try again in 585ms. Need more') - 0.585) < 1e-9 && \Proofhound\Llm::waitSeconds('try again in 12.5s') === 12.5 && abs(\Proofhound\Llm::waitSeconds('Please try again in 3m9.216s.') - 189.216) < 1e-9 && \Proofhound\Llm::waitSeconds('no hint') === null);

// Check labels read naturally mid-sentence: names keep their spelling.
t('labels: lower-cased in a sentence, names kept', label_lc('Big holders') === 'big holders' && label_lc('Listed on CoinGecko') === 'listed on CoinGecko' && label_lc('GeckoTerminal trust score') === 'GeckoTerminal trust score' && label_lc('USDC holding its value') === 'USDC holding its value');

// Dry run: the transaction reader finds the signer, the programs and a signature that verifies.
$kp = sodium_crypto_sign_keypair();
$memo = \Proofhound\Solana::memoTx(sodium_crypto_sign_secretkey($kp), b58_encode(str_repeat("\x07", 32)), 'proofhound dry run');
$px = \Proofhound\DryRun::parse($memo['tx']);
t('dry run: a signed memo reads back its signer and program', $px['signers'] === [b58_encode(sodium_crypto_sign_publickey($kp))] && $px['programs'] === [\Proofhound\Solana::MEMO]);
t('dry run: the signature read back verifies against the message', sodium_crypto_sign_verify_detached(base64_decode($px['sig0']), $px['message'], sodium_crypto_sign_publickey($kp)));

// Chat: the wallet tools exist only in a chat that knows a wallet, and chat answers never reach public lists.
$tn = function (array $opt) {
    return array_map(function ($t) {
        return $t['function']['name'];
    }, \Proofhound\Skills\Ask::tools($opt, 'what is in my wallet'));
};
$jw = 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN';
t('chat: wallet tools only in a chat with a connected wallet', in_array('my_wallet', $tn(['chat' => 'c1', 'wallet_known' => $jw]), true) && in_array('wallet_swap', $tn(['chat' => 'c1', 'wallet' => $jw]), true) && !in_array('my_wallet', $tn(['chat' => 'c1']), true) && !in_array('my_wallet', $tn(['wallet_known' => $jw]), true));
$leaks = array_filter(array_merge(\Proofhound\Store::recent(300), \Proofhound\Store::recent(100, 'ask'), \Proofhound\Store::recent(100, 'swap')), function ($r) {
    return $r['source'] === 'chat';
});
t('chat: chat answers stay out of public report lists', !$leaks, count($leaks) . ' chat runs listed');

fwrite(STDOUT, "\n$pass passed, $fail failed\n");
exit($fail ? 1 : 0);
