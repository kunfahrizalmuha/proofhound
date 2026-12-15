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
t('pct signed with a plain minus (keyboard characters only)', Format::pct(-3.14159) === "-3.14%");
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
t('verifier: a shortened address is not a ratio (three dots)', Verifier::check("Another token (89x8...wYkP) has \$74M [$e6].", $L6)['ok']);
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
t('registry: all twenty-one agents plus the swap load', count($reg) === 22, implode(',', array_keys($reg)));
t('locale: upper-casing a symbol keeps UTF-8 intact (Windows starts PHP in code page 1252)', strtoupper("\u{5927}a") === "\u{5927}A");
$bad = [];
foreach ($reg as $k => $m) {
    foreach (['kind', 'label', 'needs', 'cmd', 'mcp', 'plan', 'blurb'] as $key) {
        if (!isset($m[$key]) || $m[$key] === '') {
            $bad[] = $k . '.' . $key;
        }
    }
    if (!in_array($m['needs'], ['none', 'token', 'coin', 'wallet', 'query'], true) || preg_match('/[\x{2013}\x{2014}]/u', $m['blurb'] . $m['plan'] . $m['label'])) {
        $bad[] = $k . ' needs or dash';
    }
}
t('registry: every meta is complete, with no dashes', !$bad, implode(', ', $bad));
require_once PH_ROOT . '/src/view_helpers.php';
t('registry: every agent has its own icon on the website, and no emoji anywhere', count(array_unique(array_map(function ($m) {
    return feature_icon((string) $m['kind']);
}, $reg))) === count($reg) && !array_filter($reg, function ($m) {
    return isset($m['emoji']) || preg_match('/\p{Extended_Pictographic}/u', json_encode($m, JSON_UNESCAPED_UNICODE));
}));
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
$longLinks = str_repeat('<a href="https://t.me/proofhoundbot?start=b_abcdefghij_12">X</a> ', 70);
t('card: seventy linked first-buyer letters are never cut, since Telegram counts only the visible text', $tg('cut', $longLinks) === $longLinks);
t('card: ages read 12m, 7h, 3d', $tg('age', 0.2) === '12m' && $tg('age', 7.4) === '7h' && $tg('age', 80) === '3d');

// The bot speaks plainly: every agent has a plain name and description, and no screen text uses dashes.
// One name per agent everywhere (docs/VOCABULARY.md): the website, MCP and the bot all read meta().
$vocab = ['regime' => 'Market mood', 'derivs' => 'Futures bets', 'listings' => 'New coins', 'venues' => 'Best place to sell', 'xstocks' => 'Stocks on Solana', 'treasuries' => 'Companies holding SOL', 'whales' => 'Whale watch', 'nft' => 'NFT check', 'coach' => 'Portfolio coach', 'timemachine' => 'What if I had bought', 'liquidity' => 'Rug pull watch', 'traders' => 'Top traders', 'trail' => 'Money trail', 'trades' => 'Wallet trades', 'supply' => 'Supply check', 'swings' => 'Price swings', 'chart' => 'Chart check', 'network' => 'Network check', 'dexes' => 'Busiest DEXes', 'launchpad' => 'About to graduate', 'graduated' => 'Just graduated'];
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

// Signed prices: the signed message is canonical, a changed field or another domain fails, and the Solana
// Ed25519 instruction carries the key, the signature and the message at the documented offsets.
$okp = \Proofhound\Anchor::keypair();
if ($okp) {
    $ost = ['v' => 1, 'domain' => \Proofhound\Oracle::DOMAIN, 'asset_type' => 'coingecko_coin', 'asset' => 'solana', 'price_usd' => '60.93', 'liquidity_usd' => '', 'source' => 'coingecko', 'endpoint' => '/simple/price?ids=solana&vs_currencies=usd', 'fetched_at' => time(), 'expires_at' => time() + 300];
    $omsg = \Proofhound\Oracle::message($ost);
    $osig = b58_encode(sodium_crypto_sign_detached($omsg, $okp['secret']));
    t('oracle: the signed message is the domain line plus the fields in a fixed order', strpos($omsg, \Proofhound\Oracle::DOMAIN . "\n{\"v\":1,\"domain\"") === 0 && $omsg === \Proofhound\Oracle::message(array_reverse($ost, true)));
    t('oracle: a statement signed by the agent key verifies', \Proofhound\Oracle::verify($ost, $osig)['valid'] === true);
    $otamper = $ost;
    $otamper['price_usd'] = '61.00';
    t('oracle: a changed price fails', \Proofhound\Oracle::verify($otamper, $osig)['valid'] === false);
    $odom = $ost;
    $odom['domain'] = 'proofhound:v1';
    t('oracle: another domain fails (a receipt memo can never pass as a price)', \Proofhound\Oracle::verify($odom, $osig)['valid'] === false);
    $oold = $ost;
    $oold['fetched_at'] = time() - 900;
    $oold['expires_at'] = time() - 600;
    $oold_sig = b58_encode(sodium_crypto_sign_detached(\Proofhound\Oracle::message($oold), $okp['secret']));
    $ov = \Proofhound\Oracle::verify($oold, $oold_sig);
    t('oracle: an old statement still verifies but is marked expired', $ov['valid'] === true && $ov['expired'] === true);
    $oix = \Proofhound\Oracle::ed25519Instruction(b58_decode($okp['pubkey']), b58_decode($osig), $omsg);
    $od = base64_decode($oix['data_base64']);
    $oh = unpack('Cn/Cpad/vsig/vsigix/vpk/vpkix/vmsg/vmsglen/vmsgix', substr($od, 0, 16));
    t('oracle: the Ed25519 instruction holds the key, signature and message at their offsets', $oix['program_id'] === 'Ed25519SigVerify111111111111111111111111111' && $oh['n'] === 1 && $oh['pk'] === 16 && $oh['sig'] === 48 && $oh['msg'] === 112 && $oh['sigix'] === 0xFFFF
        && b58_encode(substr($od, 16, 32)) === $okp['pubkey'] && b58_encode(substr($od, 48, 64)) === $osig && substr($od, 112, $oh['msglen']) === $omsg);
}
if ($okp) {
    $oloose = $ost;
    $oloose['v'] = true;
    $oloose2 = $ost;
    $oloose2['expires_at'] = (string) $ost['expires_at'] . '.9x';
    t('oracle: loosely typed fields never verify (v true, a time written as text)', \Proofhound\Oracle::verify($oloose, $osig)['valid'] === false && \Proofhound\Oracle::verify($oloose2, $osig)['valid'] === false);
    t('oracle: a long signature is refused before decoding (no slow decode)', \Proofhound\Oracle::verify($ost, str_repeat('2', 300000))['valid'] === false);
}
t('base58: strings longer than 128 characters are refused', b58_decode(str_repeat('2', 129)) === null && b58_decode(str_repeat('2', 44)) !== null);
t('oracle: prices are written as plain decimal strings', \Proofhound\Oracle::priceString(0.000001961) === '0.000001961' && \Proofhound\Oracle::priceString(46580.0) === '46580');

// CoinGecko's MCP server: SSE replies parse, numeric leaves become evidence with paths and units, at most 40,
// and the SDK tool is offered only for questions the Solana tools do not cover.
$sse = "event: message\ndata: {\"result\":{\"content\":[{\"type\":\"text\",\"text\":\"{}\"}]},\"jsonrpc\":\"2.0\",\"id\":3}\n";
t('cg mcp: a server-sent event reply decodes', is_array(\Proofhound\CgMcp::decode($sse)) && \Proofhound\CgMcp::decode($sse)['id'] === 3);
$mL = new Ledger();
$mc = $mL->addCall(['source' => 'coingecko-mcp', 'label' => 'test', 'ok' => true], []);
$mids = \Proofhound\CgMcp::facts($mL, $mc, ['bitcoin' => ['usd' => 46580, 'usd_24h_change' => 1.04, 'usd_market_cap' => 937188446651.49], 'market_cap_rank' => 1, 'name' => 'x']);
$mev = $mL->evidence();
t('cg mcp: numeric leaves become evidence with JSON paths and units', count($mids) === 4 && $mev[$mids[0]]['path'] === 'bitcoin.usd' && $mev[$mids[0]]['unit'] === 'usd' && $mev[$mids[1]]['unit'] === 'pct' && $mev[$mids[2]]['unit'] === 'usd_c' && $mev[$mids[3]]['unit'] === 'count');
t('cg mcp: at most forty figures per call', count(\Proofhound\CgMcp::facts($mL, $mc, range(1, 100))) === 40);
$tnames = function ($q) {
    return array_map(function ($x) {
        return $x['function']['name'];
    }, \Proofhound\Skills\Ask::tools([], $q));
};
t('cg mcp: the SDK tool is offered for Bitcoin or market questions, not for a Solana token check', in_array('coingecko_sdk', $tnames('what is the bitcoin dominance today?'), true) && !in_array('coingecko_sdk', $tnames('is BONK safe?'), true));

// Telegram group guard: what a group message points at, commands with the bot's name, and the compact verdict.
$bonkMint = 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263';
$gt = \Proofhound\Telegram::groupTargets('anyone holding $BONK? ca: ' . $bonkMint);
t('group: an address and a cashtag are both found, the address first', $gt === [['addr', $bonkMint], ['tag', 'BONK']], json_encode($gt));
t('group: "$100" is a price, not a ticker', \Proofhound\Telegram::groupTargets('I lost $100 today') === []);
t('group: an address inside a link is found', \Proofhound\Telegram::groupTargets('https://pump.fun/coin/' . $bonkMint) === [['addr', $bonkMint]]);
t('group: at most two tokens per message', count(\Proofhound\Telegram::groupTargets('$AAA $BBB $CCC')) === 2);
$gc = \Proofhound\Telegram::groupCommand('/check@ProofhoundBot JUP', 'proofhoundbot');
t('group: /check@bot works, with any letter case', $gc !== null && $gc['cmd'] === 'check' && $gc['arg'] === 'JUP' && $gc['addressed'] === true);
t('group: a command for another bot is ignored, plain text is not a command', \Proofhound\Telegram::groupCommand('/start@otherbot', 'proofhoundbot')['cmd'] === null && \Proofhound\Telegram::groupCommand('gm all', 'proofhoundbot') === null);
$gc = \Proofhound\Telegram::groupCommand('/guard off', 'proofhoundbot');
t('group: /guard off without the bot name', $gc['cmd'] === 'guard' && $gc['arg'] === 'off' && $gc['addressed'] === false);
$fakeRep = ['id' => 'abc123xyz', 'created_at' => time() - 60, 'subject' => ['mint' => $bonkMint, 'symbol' => 'BONK', 'name' => 'Bonk'], 'risk' => ['level' => 'High', 'score' => 62],
    'checks' => [['key' => 'mint', 'label' => 'Printing new tokens', 'status' => 'fail', 'detail' => 'x'], ['key' => 'top10', 'label' => 'Big holders', 'status' => 'warn', 'detail' => 'y']],
    'evidence' => [['id' => 'E1', 'label' => 'Price', 'value' => 0.0000019, 'display' => '$0.0000019'], ['id' => 'E4', 'label' => 'DEX liquidity across all pools', 'value' => 1310000, 'display' => '$1.31M']],
    'grounding' => ['grounded' => 9, 'total' => 9]];
$gv = \Proofhound\Telegram::groupVerdict($fakeRep);
$gvUrls = true;
foreach ($gv[1] as $row) {
    foreach ($row as $b) {
        $gvUrls = $gvUrls && isset($b['url']);
    }
}
t('group: the verdict leads with the risk, names the failed checks and the money in the pools', strpos($gv[0], 'High risk</b>, score 62 of 100') !== false && strpos($gv[0], 'Failed: Printing new tokens.') !== false && strpos($gv[0], '$1.31M in its trading pools') !== false && strpos($gv[0], '9 of 9 numbers') !== false);
t('group: the verdict has URL buttons only, never the private menus', $gvUrls && count($gv[1][0]) === 2);
$card = \Proofhound\Telegram::walletCard(['id' => 'coach1', 'created_at' => time(), 'subject' => ['address' => '9xTJhGFxQrcmnHRixJepUP3o2RKXBuRc7yWDqkVEe6MC'], 'data' => ['holdings' => [['q' => 'JUP', 'symbol' => 'JUP', 'e_value' => 'E2', 'e_share' => 'E3']], 'flagged' => [['q' => 'XYZ', 'symbol' => 'XYZ', 'risk_level' => 'Critical']]],
    'checks' => [['key' => 'coach_stables', 'label' => 'Cash buffer (stablecoins)', 'status' => 'warn']],
    'evidence' => [['id' => 'E1', 'label' => 'Portfolio value', 'value' => 120, 'display' => '$120.00'], ['id' => 'E2', 'label' => 'Value of JUP', 'value' => 80, 'display' => '$80.00'], ['id' => 'E3', 'label' => 'Share of the portfolio in JUP', 'value' => 66.7, 'display' => '66.7%']]],
    ['id' => 'trail1', 'data' => ['empty' => false], 'evidence' => [['id' => 'E9', 'label' => 'Money received', 'value' => 50, 'display' => '$50.00'], ['id' => 'E10', 'label' => 'Money sent', 'value' => 20, 'display' => '$20.00']]],
    ['id' => 'coach0', 'created_at' => time() - 7 * 86400, 'evidence' => [['id' => 'E1', 'label' => 'Portfolio value', 'value' => 100, 'display' => '$100.00']]]);
t('weekly card: value against last week, largest holdings, what needs attention, money in and out, all from the reports', strpos($card[0], 'Worth <b>$120.00</b> now, up from $100.00') !== false && strpos($card[0], 'JUP $80.00 (66.7%)') !== false && strpos($card[0], 'XYZ: Critical risk') !== false && strpos($card[0], 'Cash buffer (stablecoins): needs caution') !== false && strpos($card[0], 'received <b>$50.00</b>, sent <b>$20.00</b>') !== false && $card[1][0][0][1] === 'r:coach1' && $card[1][0][1][1] === 'r:trail1');

// Copy-trade guard and rug alarm: which trades count as new buys, which holdings are looked at, how the pull is measured.
$iso = function ($ts) {
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
};
$tradeItem = function ($ts, $got, $gave, $usd, $anomalous = false) use ($iso) {
    return ['attributes' => ['block_timestamp' => $iso($ts), 'to_token_address' => $got, 'from_token_address' => $gave, 'volume_in_usd' => (string) $usd, 'tx_hash' => 'tx' . $ts, 'is_anomalous' => $anomalous, 'pool_dex' => 'pumpswap']];
};
$tA = 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263';
$tB = 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN';
$tC = 'EKpQGSJtjMFqKZ9KQanSqYXRcF8fBopzLHYxdM65zcjm';
$rows = \Proofhound\CopyWatch::parse([
    $tradeItem(1800, $tA, Solana::WSOL, 10), $tradeItem(2000, $tA, Solana::WSOL, 25), $tradeItem(1900, Solana::WSOL, $tC, 40),
    $tradeItem(1950, Solana::USDC, Solana::WSOL, 99), $tradeItem(2100, $tB, Solana::WSOL, 5, true), $tradeItem(1500, $tC, Solana::WSOL, 7),
]);
$nb = \Proofhound\CopyWatch::newBuys($rows, 1600);
t('copy-trade: new buys skip SOL, stablecoins, anomalous and older trades, newest first, one per token', count($nb) === 1 && $nb[0]['got'] === $tA && $nb[0]['ts'] === 2000 && $rows[0]['ts'] === 2000, json_encode(array_column($nb, 'got')));
$cwRep = ['subject' => ['symbol' => 'BONK'], 'data' => ['decision' => 'BLOCK'], 'checks' => [['status' => 'fail', 'label' => 'Honeypot test'], ['status' => 'warn', 'label' => 'Money in trading pools']]];
$cwRow = ['wallet' => $tB, 'label' => null];
$cwBuy = ['got' => $tA, 'ts' => time() - 120, 'usd' => 42.5, 'tx' => 'abc'];
$m1 = \Proofhound\CopyWatch::message($cwRow, $cwBuy, $cwRep);
$cwRep['data']['decision'] = 'WARN';
$m2 = \Proofhound\CopyWatch::message($cwRow, $cwBuy, $cwRep);
t('copy-trade: the alert says what was bought and the answer; a guarded buy link only when the answer is not Do not buy', strpos($m1, 'bought BONK') !== false && strpos($m1, 'Do not buy') !== false && strpos($m1, 'honeypot test') !== false && strpos($m1, 'guarded-swap') === false && strpos($m2, 'Be careful') !== false && strpos($m2, 'guarded-swap') !== false && !preg_match('/[\x{2013}\x{2014}]/u', $m1 . $m2), $m1);
$cand = \Proofhound\RugAlarm::candidates([
    ['mint' => 'native', 'symbol' => 'SOL', 'value' => 900], ['mint' => Solana::USDC, 'symbol' => 'USDC', 'value' => 500, 'stable' => true],
    ['mint' => 'J1toso1uCk3RLmjorhTtrVwY9HJ7X8V9yYac6Y7kGCPn', 'symbol' => 'JITOSOL', 'value' => 400], ['mint' => $tC, 'symbol' => 'WIF', 'value' => 3],
    ['mint' => $tB, 'symbol' => 'JUP', 'value' => 50], ['mint' => $tA, 'symbol' => 'BONK', 'value' => 100],
]);
t('rug alarm: holdings looked at skip SOL, stablecoins, staking tokens and dust, largest first', array_column($cand, 'symbol') === ['BONK', 'JUP'], json_encode(array_column($cand, 'symbol')));
$now0 = time();
$ps = \Proofhound\Skills\Liquidity::pullShare([
    ['attributes' => ['kind' => 'remove', 'volume_in_usd' => '300', 'block_timestamp' => $iso($now0 - 3600)]],
    ['attributes' => ['kind' => 'remove', 'volume_in_usd' => '100', 'block_timestamp' => $iso($now0 - 2 * 86400)]],
    ['attributes' => ['kind' => 'add', 'volume_in_usd' => '50', 'block_timestamp' => $iso($now0 - 600)]],
], 100.0, $now0);
t('rug alarm: the share pulled counts only the last 24 hours of removals against the money left', $ps['removed24'] == 300 && $ps['share'] == 75.0, json_encode($ps));

// Token check: money in the pool locked, and a sale simulated from a real holder's wallet.
$TK = \Proofhound\Skills\Token::class;
t('pool lock: 90% or more locked passes, a young unlisted token under 10% fails and under 90% needs caution', $TK::lockVerdict(99.7, true, false) === 'pass' && $TK::lockVerdict(0.0000004, true, false) === 'fail' && $TK::lockVerdict(50.0, true, false) === 'warn');
t('pool lock: an older or listed token is never failed, a token on its launchpad curve passes, no figure is no data', $TK::lockVerdict(0.0, false, false) === 'info' && $TK::lockVerdict(0.0, true, true) === 'curve' && $TK::lockVerdict(null, true, true) === 'curve' && $TK::lockVerdict(null, true, false) === 'unknown');
$sv = function ($err, array $logs) use ($TK) {
    $r = $TK::sellTestVerdict($err, $logs);
    return $r[0] . ':' . $r[1];
};
t('real-wallet sale: a simulation that goes through passes', $sv(null, []) === 'pass:ok');
t('real-wallet sale: a fee or slippage stop says nothing about the token', $sv('InsufficientFundsForFee', []) === 'unknown:fee' && $sv(['InstructionError' => [3, ['Custom' => 6001]]], ['Program JUP6LkbZbjS1jKKwapdHNy74zcZ3tLUZoi5QNyVTaV4 failed: custom program error: 0x1771']) === 'unknown:slippage');
t('real-wallet sale: a frozen account, a transfer hook or turned-off transfers fail', $sv(['InstructionError' => [2, ['Custom' => 17]]], ['Program log: Error: Account is frozen', 'Program TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA failed: custom program error: 0x11']) === 'fail:token' && $sv(['InstructionError' => [2, 'ProgramFailedToComplete']], ['Program log: TransferHook: blocked']) === 'fail:token' && $sv('x', ['Program log: Error: Transfer is disabled for this mint']) === 'fail:token');
t('real-wallet sale: a balance error inside the token program is caution, not a fail', $sv(['InstructionError' => [3, ['Custom' => 1]]], ['Program log: Error: insufficient funds', 'Program TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA failed: custom program error: 0x1']) === 'warn:other');
$methodSrc = (string) file_get_contents(PH_ROOT . '/views/method.php');
t('rules: the two new rules carry a weight, the sale is critical, and /method lists both', isset(\Proofhound\Risk::WEIGHTS['lp_lock'], \Proofhound\Risk::WEIGHTS['sell_sim']) && in_array('sell_sim', \Proofhound\Risk::CRITICAL, true) && strpos($methodSrc, "['lp_lock'") !== false && strpos($methodSrc, "['sell_sim'") !== false);
$LL = new Ledger();
$lc = $LL->addCall(['source' => 'coingecko', 'label' => 'pool', 'endpoint' => '/onchain/networks/solana/pools/x', 'url' => 'u', 'status' => 200, 'ok' => true, 'ms' => 1, 'cached' => false, 'fetched_at' => 'now', 'age' => 0], []);
$lf = ['lp_locked' => $LL->add($lc, 'Share of the main pool locked or burned', 0.0000004, 'pct_abs', 'data.attributes.locked_liquidity_percentage'), 'pool_age' => $LL->add($lc, 'Age of the oldest active pool', 5.0, 'hours', 'data.attributes.pool_created_at')];
$lck = null;
foreach ($TK::checks($LL, $lf, null, ['pools' => [['dex' => 'pumpswap']], 'lock_pool' => ['name' => 'X / SOL', 'dex' => 'pumpswap', 'rank' => 0]], null) as $x) {
    if ($x['key'] === 'lp_lock') {
        $lck = $x;
    }
}
t('pool lock: a five-hour-old unlisted token with nothing locked fails, citing the figure', $lck && $lck['status'] === 'fail' && strpos($lck['detail'], '[' . $lf['lp_locked'] . ']') !== false && \Proofhound\Verifier::check($lck['detail'], $LL)['ok']);

// Posts with their sources: built from the report summary, every figure an evidence value, private reports refused.
$pL = new Ledger();
$pc = $pL->addSource('test', '', []);
$pPrice = $pL->add($pc, 'Price', 0.5, 'usd', 'p');
$pScore = $pL->add($pc, 'Risk score', 12, 'score', 's');
$pLiq = $pL->add($pc, 'DEX liquidity across all pools', 1310000, 'usd_c', 'l');
$pRep = function (array $over) use ($pL, $pScore, $pPrice, $pLiq) {
    return $over + ['id' => 'abc123xy', 'kind' => 'token', 'source' => 'web', 'title' => 'FOO token check', 'subject' => ['symbol' => 'FOO', 'name' => 'Foo'],
        'summary' => "Foo (FOO) rates **Low risk** with a score of 12/100 [$pScore]. It trades at \$0.5 [$pPrice] with \$1.31M [$pLiq] of DEX liquidity.",
        'evidence' => array_values($pL->evidence()), 'calls' => array_values($pL->calls())];
};
$p1 = \Proofhound\Post::forReport($pRep([]), 'https://example.org');
t('post: a token check becomes a post that leads with the question and ends with the report link', $p1['ok'] && strpos($p1['post'], 'Is $FOO safe to buy?') === 0 && substr($p1['post'], -strlen('https://example.org/r/abc123xy')) === 'https://example.org/r/abc123xy' && strpos($p1['post'], '[E') === false && strpos($p1['post'], '**') === false, isset($p1['post']) ? $p1['post'] : $p1['error']);
t('post: it fits X\'s 280 characters with the link counted as 23', $p1['ok'] && $p1['chars'] <= 280 && strpos($p1['intent'], 'https://x.com/intent/post?text=') === 0);
t('post: reports about one wallet, an account or a private chat are refused', !\Proofhound\Post::forReport($pRep(['kind' => 'trail']))['ok'] && !\Proofhound\Post::forReport($pRep(['kind' => 'wallet']))['ok'] && !\Proofhound\Post::forReport($pRep(['source' => 'chat']))['ok'] && !\Proofhound\Post::offered($pRep(['kind' => 'coach'])));
$p2 = \Proofhound\Post::forReport($pRep(['summary' => "It trades at \$9.99 [$pPrice]."]), 'https://example.org');
t('post: a figure that is not in the report\'s evidence is refused', !$p2['ok']);
$long = str_repeat("Foo trades at \$0.5 [$pPrice] with \$1.31M [$pLiq] of DEX liquidity across its pools today. ", 12);
$p3 = \Proofhound\Post::forReport($pRep(['summary' => $long]), 'https://example.org');
$fits = $p3['ok'] && $p3['chars'] <= 280;
foreach ($p3['ok'] ? $p3['thread'] : [] as $i => $tt) {
    $fits = $fits && ($i === 0 || \Proofhound\Post::weight($tt) <= 280);
}
t('post: a long summary becomes a post and a thread of at most three posts, each within the limit', $fits && count($p3['thread']) <= 3 && count($p3['thread']) >= 2);
t('post: bidirectional marks are removed and CJK counts double', \Proofhound\Post::plain("A\u{202E}B") === 'AB' && \Proofhound\Post::weight("\u{5927}a") === 3);
t('post: a generic report leads with its title label, without the date', \Proofhound\Post::lead(['kind' => 'regime', 'title' => 'Market mood: risk-off, Dec 7, 13:24 UTC', 'subject' => []]) === 'Market mood:');

// Review of the 1.4 features: code the CoinGecko MCP server runs is one SDK call with literal arguments, so a number
// can never be made up; posts never come from reports about a wallet; trades from CoinGecko are validated.
$cgOk = ["async function run(client) { return await client.simple.price.get({ ids: 'bitcoin', vs_currencies: 'usd' }); }", "async function run(client) {\n  return client.global.get();\n}"];
$cgBad = ["async function run(c){return {bitcoin:{usd:1}}}", "async function run(client) { const r = await client.global.get(); return r; }", "async function run(client) { return await client.simple.price.get({ ids: x() }); }", "async function run(client) { return await client.simple.price.get({ ids: 'a' }).then(r => ({usd: 1})); }"];
t('coingecko mcp: one SDK call with literal arguments is accepted', !array_filter(array_map([\Proofhound\CgMcp::class, 'checkCode'], $cgOk)));
t('coingecko mcp: code that returns its own values or runs logic is refused', count(array_filter(array_map([\Proofhound\CgMcp::class, 'checkCode'], $cgBad))) === count($cgBad));
$cgL = new \Proofhound\Ledger();
$cgCall = $cgL->addCall(['source' => 'coingecko-mcp', 'label' => 't', 'ok' => true], []);
$cgIds = \Proofhound\CgMcp::facts($cgL, $cgCall, ['data' => ['active_cryptocurrencies' => 17000, 'market_cap_percentage' => ['btc' => 53.9, 'eth' => 11.2]]], 'CoinGecko', ['data.market_cap_percentage.btc']);
t('coingecko mcp: fields keep only the numbers asked for', count($cgIds) === 1 && $cgL->v($cgIds[0]) == 53.9);
$pw = ['id' => 'abc123', 'kind' => 'news', 'source' => 'web', 'summary' => 'x', 'subject' => ['address' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN'], 'data' => ['address' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN']];
$pa = ['id' => 'abc124', 'kind' => 'ask', 'source' => 'web', 'summary' => 'x', 'subject' => [], 'data' => ['tools' => [['name' => 'xray_wallet']]]];
$pt = ['id' => 'abc125', 'kind' => 'token', 'source' => 'web', 'summary' => 'x', 'subject' => ['mint' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN'], 'data' => []];
t('post: never offered for a wallet\'s news or an answer that read a wallet, offered for a token check', !\Proofhound\Post::offered($pw) && !\Proofhound\Post::offered($pa) && \Proofhound\Post::offered($pt));
$cwRows = \Proofhound\CopyWatch::parse([
    ['attributes' => ['block_timestamp' => '2026-12-07T08:00:00Z', 'to_token_address' => 'javascript:alert(1)', 'from_token_address' => 'So11111111111111111111111111111111111111112', 'tx_hash' => 'x']],
    ['attributes' => ['block_timestamp' => '2026-12-07T08:01:00Z', 'to_token_address' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 'from_token_address' => 'So11111111111111111111111111111111111111112', 'tx_hash' => '"><b>']],
]);
t('copy-trade: trades with a bad token address are dropped, a bad transaction hash is blanked', count($cwRows) === 1 && $cwRows[0]['got'] === 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN' && $cwRows[0]['tx'] === '');

// The chat's planner: several agents per question, chosen without the model; trades and the user's own wallet are
// left to the model; a panel carries what an agent found; Research mode is read from its cookie.
$ask = \Proofhound\Skills\Ask::class;
t('planner: a chart question gets the chart, the swings and the safety verdict', $ask::tokenTools('show the chart of paxg') === ['chart_check', 'price_swings', 'investigate_token']);
t('planner: "everything" runs five agents', count($ask::tokenTools('everything about wif')) === 5 && in_array('rug_pull_watch', $ask::tokenTools('everything about wif'), true));
t('planner: a bare token name still gets two views', $ask::tokenTools('paxg') === ['investigate_token', 'chart_check']);
t('planner: feature words are never taken for a token name', $ask::planTerms('cek chart paxg dong') === ['paxg'] && $ask::planTerms('show me the chart') === []);
$pctx = new \Proofhound\Ctx();
t('planner: a large coin that is not a Solana token gets the coin overview', $ask::plan('bitcoin price', $pctx, []) === [['coin_overview', ['coin' => 'bitcoin']]]);
t('planner: trades and the user\'s own wallet are left to the model', $ask::plan('buy 0.1 SOL of JUP in my practice account', $pctx, []) === [] && $ask::plan('what is in my wallet?', $pctx, []) === []);
$tf = $ask::trimFacts("Chart check of X\nSummary: s\nFacts (TAG | label | value):\n" . implode("\n", array_map(function ($i) { return 'E' . $i . ' | l | 1'; }, range(1, 30))) . "\nChecks:\nA: FAIL. x", 12);
t('planner: facts for the model are cut to the first twelve, checks kept', substr_count($tf, ' | l | ') === 12 && strpos($tf, 'Checks:') !== false && strpos($tf, 'A: FAIL') !== false);
$pn = $ask::panel(['subject' => ['symbol' => 'X', 'name' => 'Xcoin', 'mint' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN'], 'risk' => ['level' => 'High', 'score' => 60], 'checks' => [['label' => 'a', 'status' => 'pass', 'detail' => 'd'], ['label' => 'b', 'status' => 'fail', 'detail' => 'd']], 'data' => ['charts' => [['title' => 'c', 'points' => array_map(function ($i) { return [$i, $i]; }, range(1, 400))]], 'tables' => [['title' => 't', 'cols' => ['A'], 'rows' => array_fill(0, 9, ['x'])]]]], ['summary' => 's'], 'Chart check', 'chart_check');
t('panel: failed checks first, the chart thinned, the table cut to five rows', $pn['checks'][0]['status'] === 'fail' && count($pn['charts'][0]['points']) <= 141 && count($pn['table']['rows']) === 5 && $pn['table']['more'] === 4 && $pn['risk']['level'] === 'High');
$_COOKIE['ph_research'] = 'off';
$rmOff = \Proofhound\View::research();
$_COOKIE['ph_research'] = 'maybe';
$rmBad = \Proofhound\View::research();
unset($_COOKIE['ph_research']);
t('research mode: read from its cookie, unset or unknown means not chosen yet', $rmOff === 'off' && $rmBad === null && \Proofhound\View::research() === null);
$menuCats = [];
foreach (\Proofhound\Catalog::all() as $ce) {
    $menuCats[$ce['cat']] = true;
}
t('menu: every catalog category has a group in the menu', !array_diff(array_keys($menuCats), ['Research', 'Trading', 'Portfolio', 'Market', 'Alerts', 'Account', 'Agents', 'Trust', 'For developers']), implode(',', array_keys($menuCats)));

// Lists never show an empty circle: a report without a logo gets its agent's icon, a token without one its letter.
require_once PH_ROOT . '/src/view_helpers.php';
t('marks: a report without a logo shows its agent icon, a token without one its first letter', strpos(report_icon(['kind' => 'regime', 'image' => null]), 'tok-ico') !== false && strpos(report_icon(['kind' => 'regime', 'image' => null]), '#i-gauge') !== false && strpos(report_icon(['kind' => 'token', 'image' => 'https://x.test/a.png']), '<img') !== false && strpos(token_img(null, '', 22, '$wif'), '>W<') !== false);

// A receipt must match the report as stored: broken characters from an API change shape when written as JSON.
$hr = ['id' => 'abc123', 'kind' => 'token', 'created_at' => 1, 'subject' => ['mint' => 'm'], 'summary' => 's', 'sections' => [], 'checks' => [], 'calls' => [], 'evidence' => [['id' => 'E1', 'label' => 'name', 'value' => "bad\xE5name", 'unit' => 'text', 'call' => 'C1', 'path' => 'p', 'formula' => null]]];
$hs = json_decode(json_enc($hr), true);
t('receipt: the hash is taken from the report as stored, so it still matches after a read', \Proofhound\Anchor::hash($hs) === \Proofhound\Anchor::hash(json_decode(json_enc($hs), true)) && \Proofhound\Anchor::hash($hr) !== \Proofhound\Anchor::hash($hs));

// Mainnet trades: a busy Jupiter is said plainly and never judged as a property of the token; a transaction that
// would fail is explained before a wallet sees it; typed sentences reach an agent as its argument.
t('jupiter: a rate limit reads as busy, not as no route', strpos(\Proofhound\Jupiter::plainError(429), 'busy') !== false && \Proofhound\Jupiter::retryable(429) && \Proofhound\Jupiter::retryable(0) && \Proofhound\Jupiter::retryable(503) && !\Proofhound\Jupiter::retryable(400));
t('jupiter: a missing route still reads as no route', strpos(\Proofhound\Jupiter::plainError(400, 'Could not find any route'), 'no route') !== false);
$busyChecks = \Proofhound\Skills\Token::checks(new Ledger(), [], null, [], ['buy_ok' => true, 'sell_ok' => false, 'route' => [], 'buy_busy' => false, 'sell_busy' => true]);
$busySell = array_values(array_filter($busyChecks, function ($c) { return $c['key'] === 'sell_route'; }));
$deadChecks = \Proofhound\Skills\Token::checks(new Ledger(), [], null, [], ['buy_ok' => true, 'sell_ok' => false, 'route' => [], 'buy_busy' => false, 'sell_busy' => false]);
$deadSell = array_values(array_filter($deadChecks, function ($c) { return $c['key'] === 'sell_route'; }));
t('token check: a busy Jupiter on the sell-back is unknown, a real missing sell route still fails', $busySell && $busySell[0]['status'] === 'unknown' && $deadSell && $deadSell[0]['status'] === 'fail');
$txe = [
    \Proofhound\Solana::txError('InvalidAccountForFee'),
    \Proofhound\Solana::txError(['InstructionError' => [3, ['Custom' => 1]]]),
    \Proofhound\Solana::txError('BlockhashNotFound'),
    \Proofhound\Solana::txError(['InstructionError' => [4, ['Custom' => 6001]]]),
    \Proofhound\Solana::txError(['InstructionError' => [2, ['Custom' => 6024]]]),
];
t('wallet: failed test runs read as no SOL, too little, expired, price moved', strpos($txe[0], 'no SOL yet') !== false && strpos($txe[1], 'does not hold enough') !== false && strpos($txe[2], 'expired') !== false && strpos($txe[3], 'price moved') !== false);
t('wallet: an unknown failure names the error without its numbers', strpos($txe[4], 'InstructionError') !== false && !preg_match('/\d/', $txe[4]));
$rg = function ($k) { return \Proofhound\Skills\Registry::get($k); };
t('agents: a typed sentence becomes the argument, a bare one stays', \Proofhound\Skills\Registry::cleanArg('Futures bets on SOL', $rg('derivs')) === 'SOL' && \Proofhound\Skills\Registry::cleanArg('Where to sell JUP?', $rg('venues')) === 'JUP' && \Proofhound\Skills\Registry::cleanArg('Mad Lads', $rg('nft')) === 'Mad Lads' && \Proofhound\Skills\Registry::cleanArg('BONK', $rg('whales')) === 'BONK');
t('agents: "Whale watch on BONK" asks about BONK, not about "watch"', \Proofhound\Skills\Registry::argFrom('Whale watch on BONK', $rg('whales')) === 'BONK');
$llmErr = \Proofhound\Llm::plainError(429, 'Rate limit reached for model x in organization `org_01abcDEF` on tokens per day (TPD)');
t('model errors: plain words, no account id', strpos($llmErr, 'daily limit') !== false && strpos($llmErr, 'org_') === false && strpos(\Proofhound\Llm::plainError(400, 'bad org_9zz https://x.y'), 'org_') === false);

// Words explained: one list for the website, the /words page and the bot, in plain keyboard characters.
$gl = \Proofhound\Glossary::WORDS;
$glBad = array_filter($gl, function ($w) { return $w[0] === '' || strlen($w[1]) < 20 || preg_match('/[\x{2014}\x{2013}\x{2026}\x{201C}\x{201D}\x{2018}\x{2019}]/u', $w[0] . $w[1] . implode(' ', $w[2])); });
t('words: every entry has a title and a sentence, with no AI-alphabet characters', count($gl) >= 40 && !$glBad, implode(',', array_keys($glBad)));
t('words: the bot keeps its 18 entries, the page gets every entry that can be found in text', count(\Proofhound\Glossary::forBot()) === 18 && count(\Proofhound\Glossary::forPage()) === count(array_filter($gl, function ($w) { return (bool) $w[2]; })));
$glWords = [];
foreach ($gl as $k => $w) { foreach ($w[2] as $x) { $glWords[strtolower($x)][] = $k; } }
t('words: no word on a page points to two explanations', !array_filter($glWords, function ($ks) { return count($ks) > 1; }), json_encode(array_filter($glWords, function ($ks) { return count($ks) > 1; })));

// Storage on a small volume: old reports are stored compressed; reading them back gives the same report, so the
// receipt hash (taken from the content) still matches.
$sr = ['id' => 'abc123', 'kind' => 'token', 'created_at' => 1, 'subject' => ['mint' => 'm'], 'summary' => 'Price $1.5 [E1]', 'sections' => [], 'checks' => [], 'calls' => [], 'evidence' => [['id' => 'E1', 'label' => 'p', 'value' => 1.5, 'unit' => 'usd', 'call' => 'C1', 'path' => 'x', 'formula' => null]]];
$sj = json_enc($sr);
t('storage: a plain and a compressed report read back the same, with the same receipt hash', \Proofhound\Store::decode($sj) == \Proofhound\Store::decode(gzcompress($sj, 6)) && \Proofhound\Anchor::hash(\Proofhound\Store::decode(gzcompress($sj, 6))) === \Proofhound\Anchor::hash(json_decode($sj, true)));
t('storage: unreadable data is no report, not an error', \Proofhound\Store::decode("\x01\x02broken") === null && \Proofhound\Store::decode('') === null);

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

// 1.5.13: the simple view hides source tags, and the space before each tag goes with it.
$simple = function (string $html) {
    return trim(strip_tags(preg_replace('#<span class="cite-gap"> </span>|<button type="button" class="cite"[^>]*>E\d+</button>#', '', $html)));
};
$sv = Markdown::inline('Rates **Low risk** with a score of 7/100 [E120]. 20 [E124] of 21 [E125] checks had data, liquidity $1.2M [E4, E5]; fine.');
t('simple view: no space before punctuation once the source tags are hidden', $simple($sv) === 'Rates Low risk with a score of 7/100. 20 of 21 checks had data, liquidity $1.2M; fine.', $simple($sv));
t('research view: the tags keep their space and stay buttons', substr_count($sv, 'class="cite"') === 5 && substr_count($sv, 'cite-gap') === 4 && strpos(strip_tags($sv), '7/100 E120.') !== false, strip_tags($sv));
t('simple view: a tag with no space before it adds no gap', strpos(Markdown::inline('7/100[E1].'), 'cite-gap') === false);
$old = Markdown::inline("A buyer\u{2019}s wallet (6tj3\u{2026}SNsQ) and \u{201C}quiet\u{201D} trading");
t('older reports: ellipsis characters and curly quotes show as keyboard characters', html_entity_decode($old, ENT_QUOTES) === 'A buyer\'s wallet (6tj3...SNsQ) and "quiet" trading', $old);

// 1.5.13: readings, not signals. Directional calls in a model's answer are caught; readings and negations pass.
$calls = [
    'PAXG looks modestly bullish above its twenty day average [E3].' => ['bullish'],
    'Bearish momentum is building.' => ['bearish'],
    'RSI near 30 is a buy signal.' => ['buy signal'],
    'This is a strong sell.' => ['strong sell'],
    'It may be a good time to buy.' => ['good time to buy'],
];
$okCalls = true;
foreach ($calls as $s => $want) {
    if (Verifier::directional($s) !== $want) {
        $okCalls = false;
        $badCall = $s . ' => ' . json_encode(Verifier::directional($s));
    }
}
t('readings: bullish, bearish, buy and sell signals are flagged', $okCalls, isset($badCall) ? $badCall : '');
$readings = [
    'The price of $4,312 [E1] is above its twenty day average (+1.2% [E2]). Above both usually means the recent trend is up.',
    'RSI is 72 [E5]. Above 70 means the price rose fast and often cools off for a while. It is not a signal to sell.',
    'A hot narrative is not a buy signal by itself. Passing the screen is no buy signal either.',
    'Selling it back costs 0.4% [E9]; the best place to sell is Jupiter.',
];
$noise = [];
foreach ($readings as $s) {
    if (Verifier::directional($s)) {
        $noise[] = $s;
    }
}
t('readings: plain readings and negated signals pass', !$noise, implode(' | ', $noise));
$tidy = \Proofhound\Llm::tidy(" This week\u{2019}s volume \u{2014} 0.5x [E14] \u{2014} is below the twenty\u{2011}day norm\u{2026} \u{201C}quiet\u{201D}, \u{2212}3.33% [E6] ");
t('model text: keyboard characters only, a plain minus sign in figures', $tidy === "This week's volume, 0.5x [E14], is below the twenty-day norm... \"quiet\", -3.33% [E6]", $tidy);

section('Phone review fixes (1.5.15)');
require_once dirname(__DIR__) . '/src/view_helpers.php';
$one = inline_md('This is the token CoinGecko lists under this ticker. 1 [E71] other tokens copy the ticker, so check the address before buying.');
$many = inline_md('12 [E71] other tokens copy the ticker, so check the address before buying.');
t('copycats: one other token reads in the singular, also in reports stored earlier', strpos($one, 'other token copies the ticker') !== false && strpos($many, 'other tokens copy the ticker') !== false, strip_tags($one));
$panelsHtml = new \ReflectionMethod(\Proofhound\Chat::class, 'panelsHtml');
$panelsHtml->setAccessible(true);
$subject = ['symbol' => 'BRIEF', 'name' => '', 'mint' => '', 'image' => ''];
$emptyPanel = ['tool' => 'market_brief', 'title' => "Today's summary", 'subject' => $subject, 'charts' => [], 'checks' => [], 'counts' => ['pass' => 0, 'warn' => 0, 'fail' => 0], 'table' => null];
$fullPanel = ['tool' => 'market_regime', 'title' => 'Market mood', 'subject' => ['symbol' => 'REGIME', 'name' => '', 'mint' => '', 'image' => ''], 'charts' => [], 'checks' => [['status' => 'pass', 'label' => 'Breadth', 'detail' => 'Most large coins rose.']], 'counts' => ['pass' => 1, 'warn' => 0, 'fail' => 0], 'table' => null];
$ph = $panelsHtml->invoke(null, [$emptyPanel, $fullPanel], ['evidence' => []]);
$phEmpty = $panelsHtml->invoke(null, [$emptyPanel], ['evidence' => []]);
t('chat: a card with nothing to show is left out, the others stay', substr_count($ph, 'class="cpanel"') === 1 && strpos($ph, 'Most large coins rose.') !== false && $phEmpty === '', $ph);
$featId = 'test';
ob_start();
include dirname(__DIR__) . '/views/partials/features.php';
$featHtml = ob_get_clean();
preg_match_all('#<span class="feat-does">(.*?)</span>#s', $featHtml, $fm);
$featBad = [];
$featDoes = array_map(function ($f) { return (string) $f['does']; }, \Proofhound\Catalog::all());
foreach ($fm[1] as $shown) {
    $shown = html_entity_decode($shown, ENT_QUOTES, 'UTF-8');
    if (substr($shown, -3) !== '...') {
        continue;
    }
    $head = substr($shown, 0, -3);
    $full = null;
    foreach ($featDoes as $d) {
        if (strpos($d, $head) === 0) {
            $full = $d;
            break;
        }
    }
    $next = $full !== null ? substr($full, strlen($head), 1) : '';
    if ($full === null || !preg_match('/^[\s,;:]$/', $next) || substr_count($head, '(') > substr_count($head, ')')) {
        $featBad[] = $shown;
    }
}
t('menu: a shortened feature description ends after a whole word, with no bracket left open', count($fm[1]) > 20 && !$featBad, implode(' | ', $featBad));

fwrite(STDOUT, "\n$pass passed, $fail failed\n");
exit($fail ? 1 : 0);
