<?php
// Short helpers for templates in views/.

use Proofhound\Format;
use Proofhound\Markdown;

function icon(string $name, string $cls = ''): string
{
    return '<svg class="icon' . ($cls ? ' ' . $cls : '') . '" aria-hidden="true" focusable="false"><use href="#i-' . $name . '"/></svg>';
}

function md(string $s): string
{
    return Markdown::render($s);
}

function inline_md(string $s): string
{
    // Reports stored before 1.5.15 say "1 [E71] other tokens copy the ticker"; the stored text and its receipt
    // hash stay as they are, only the words on screen are fixed.
    $s = preg_replace('/\b1 (\[E\d+\] )?other tokens copy the ticker/', '1 $1other token copies the ticker', $s);
    return Markdown::inline($s);
}

function status_badge(string $st): string
{
    $map = [
        'pass' => ['circle-check', 'Pass'],
        'warn' => ['triangle-alert', 'Caution'],
        'fail' => ['circle-x', 'Fail'],
        'unknown' => ['circle-dashed', 'No data'],
    ];
    $m = isset($map[$st]) ? $map[$st] : $map['unknown'];
    return '<span class="st st-' . e($st) . '">' . icon($m[0]) . '<span>' . $m[1] . '</span></span>';
}

function level_badge($level, $score = null): string
{
    if (!$level) {
        return '';
    }
    $cls = strtolower((string) $level);
    return '<span class="lvl lvl-' . e($cls) . '"><span class="lvl-word">' . e($level) . ' risk</span>' . ($score !== null ? '<span class="lvl-score">' . (int) $score . '/100</span>' : '') . '</span>';
}

function cite_list(array $ids): string
{
    $out = '';
    foreach ($ids as $id) {
        if (preg_match('/^E\d+$/', (string) $id)) {
            $out .= '<button type="button" class="cite" data-e="' . e($id) . '" aria-label="Evidence ' . e($id) . '">' . e($id) . '</button>';
        }
    }
    return $out;
}

function chg($v): string
{
    $v = num($v);
    if ($v === null) {
        return '<span class="muted">n/a</span>';
    }
    $cls = abs($v) < 0.005 ? 'flat' : ($v > 0 ? 'up' : 'down');
    // The sign and the colour show the direction; no triangle glyphs (keyboard characters only).
    return '<span class="chg ' . $cls . '">' . e(Format::pct($v)) . '</span>';
}

function usd($v, bool $compact = false): string
{
    return e(Format::usd($v, $compact));
}

function kind_label(string $k): string
{
    $m = ['token' => 'Token check', 'move' => 'Why it moved', 'wallet' => 'Wallet scan', 'scout' => 'New tokens, checked', 'compare' => 'Comparison', 'guard' => 'Check before you buy', 'brief' => "Today's summary", 'ask' => 'Answer to a question', 'trade' => 'Rule robot decision', 'backtest' => "Test of the robot's rules", 'postmortem' => 'Why it crashed', 'narrative' => 'Hot themes', 'depeg' => 'Stablecoin check', 'smart' => 'Smart money', 'news' => 'News that moves prices', 'aitrade' => 'AI robot decision', 'autopilot' => 'Autopilot', 'swap' => 'Practice trade'];
    if (!isset($m[$k]) && ($rg = \Proofhound\Skills\Registry::get($k))) {
        return (string) $rg['label'];
    }
    return isset($m[$k]) ? $m[$k] : ucfirst($k);
}

function token_img($src, string $alt = '', int $size = 28, string $letter = ''): string
{
    if (!$src || !preg_match('#^https://#', (string) $src)) {
        // No logo: the first letter of the ticker stands in, so the circle is never empty.
        $l = mb_strtoupper(mb_substr(ltrim(trim($letter), '$'), 0, 1));
        return '<span class="tok tok-empty' . ($l !== '' ? ' tok-letter' : '') . '" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . (int) round($size * 0.46) . 'px" aria-hidden="true">' . e($l) . '</span>';
    }
    return '<img class="tok" src="' . e($src) . '" alt="' . e($alt) . '" width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
}

// The SVG icon of an agent or feature on the website, by catalog slug or report kind. Every icon comes from one
// SVG set (views/partials/icons.php); the Telegram bot uses plain words, no emoji.
function feature_icon(string $key): string
{
    static $map = [
        // Catalog entries, by slug.
        'launchpad' => 'rocket', 'ai-trader' => 'bot', 'operator-agent' => 'message-circle', 'ask-report' => 'message-square-text',
        'autopilot' => 'plane', 'venues' => 'store', 'blinks' => 'mouse-pointer-click', 'dexes' => 'arrow-left-right',
        'orders' => 'calendar-clock', 'chart' => 'chart-candlestick', 'swap-guard' => 'shield-check', 'treasuries' => 'building-2',
        'compare' => 'scale', 'launch-forensics' => 'fingerprint', 'copy-trade-guard' => 'bell-plus', 'derivs' => 'trending-up-down',
        'benchmark' => 'flask-conical', 'narrative-radar' => 'flame', 'track-record' => 'target', 'graduated' => 'graduation-cap',
        'regime' => 'gauge', 'mcp' => 'plug', 'trail' => 'route', 'network' => 'network', 'listings' => 'badge-plus',
        'pool-scout' => 'radar', 'news' => 'newspaper', 'nft' => 'image', 'x402' => 'credit-card', 'coach' => 'lightbulb',
        'post-with-sources' => 'pen-line', 'demo-account' => 'piggy-bank', 'swings' => 'waves', 'market-pulse' => 'activity',
        'receipts' => 'receipt', 'rug-alarm' => 'siren', 'liquidity' => 'droplets', 'trading-agent' => 'list-checks',
        'exit' => 'log-out', 'signed-price' => 'signature', 'smart-money' => 'users', 'peg-check' => 'anchor',
        'xstocks' => 'landmark', 'supply' => 'chart-pie', 'squads' => 'users-round', 'telegram' => 'send',
        'group-guard' => 'messages-square', 'backtest' => 'history', 'market-brief' => 'clipboard-list', 'watchlist' => 'eye',
        'due-diligence' => 'search-check', 'dossier' => 'folder-open', 'traders' => 'trophy', 'attestations' => 'stamp',
        'treasury-watch' => 'bell-ring', 'wallet-xray' => 'scan-search', 'trades' => 'arrow-right-left', 'weekly-card' => 'calendar-check',
        'whales' => 'fish', 'timemachine' => 'hourglass', 'agent-log' => 'scroll-text', 'post-mortem' => 'skull',
        'why-it-moved' => 'zap', 'mainnet-wallet' => 'wallet',
        // Report kinds whose name differs from the slug.
        'token' => 'search-check', 'move' => 'zap', 'scout' => 'radar', 'brief' => 'clipboard-list', 'guard' => 'shield-check',
        'trade' => 'list-checks', 'aitrade' => 'bot', 'narrative' => 'flame', 'depeg' => 'anchor', 'smart' => 'users',
        'postmortem' => 'skull', 'ask' => 'message-circle', 'wallet' => 'scan-search', 'swap' => 'repeat',
    ];
    return isset($map[$key]) ? $map[$key] : 'file-text';
}

// The round mark of a report in a list: the token's logo when it has one, otherwise the icon of the agent that
// wrote it, so no row shows an empty circle.
function report_icon(array $r, int $size = 28): string
{
    if (!empty($r['image']) && preg_match('#^https://#', (string) $r['image'])) {
        return token_img($r['image'], '', $size);
    }
    $kind = isset($r['kind']) ? (string) $r['kind'] : '';
    return '<span class="tok tok-ico" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true">' . icon(feature_icon($kind)) . '</span>';
}

function cg_credit(string $extra = ''): string
{
    return '<p class="credit">Data by <a href="https://www.coingecko.com/en/api" rel="noopener" target="_blank">CoinGecko API</a>' . ($extra ? ' ' . $extra : '') . '</p>';
}

function nav_current(string $page, string $item): string
{
    return $page === $item ? ' aria-current="page"' : '';
}

// JSON for <script type="application/json"> blocks: "<" and ">" are escaped so data can never close the tag.
function json_script($data): string
{
    $out = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return $out === false ? 'null' : $out;
}

function source_label($src): string
{
    $m = ['cron' => 'Started by the agent\'s schedule', 'watch' => 'Started by an alert check', 'cli' => 'Started from the command line', 'web' => 'Asked by a person', 'mcp' => 'Called by another AI agent (MCP)', 'blink' => 'Requested through a Blink', 'api' => 'Called through the API', 'telegram' => 'Asked on Telegram', 'trader' => 'Decided by the rule robot', 'paid' => 'Paid for by another agent (x402)'];
    return isset($m[$src]) ? $m[$src] : 'Asked by a person';
}

// One cell of a generic report table. A cell is plain text or an array:
// e (evidence tag), t (text), chg (signed percent), badge (pass|warn|fail|unknown),
// level (risk level), tok (token: symbol, name, image), href + t (link),
// run (mint to investigate), addr (Solana address), num (right-aligned flag).
function cell($c, array $evidenceById = []): string
{
    if (!is_array($c)) {
        return e((string) $c);
    }
    $out = '';
    if (isset($c['tok'])) {
        $tk = $c['tok'];
        $out .= '<span class="cell-tok">' . token_img(isset($tk['image']) ? $tk['image'] : null, '', 22, isset($tk['symbol']) ? (string) $tk['symbol'] : '') . '<span><span class="cell-main">' . e(isset($tk['symbol']) ? $tk['symbol'] : '') . '</span>' . (!empty($tk['name']) ? '<span class="cell-sub">' . e($tk['name']) . '</span>' : '') . '</span></span>';
    }
    if (isset($c['badge'])) {
        $out .= isset($c['t']) ? '<span class="st st-' . e($c['badge']) . '">' . icon(['pass' => 'circle-check', 'warn' => 'triangle-alert', 'fail' => 'circle-x'][$c['badge']] ?? 'circle-dashed') . '<span>' . e($c['t']) . '</span></span>' : status_badge($c['badge']);
    } elseif (isset($c['level'])) {
        $out .= level_badge($c['level']);
    } elseif (isset($c['chg'])) {
        $out .= chg($c['chg']);
    } elseif (isset($c['href'])) {
        $out .= '<a href="' . e($c['href']) . '"' . (preg_match('#^https?://#', $c['href']) ? ' target="_blank" rel="noopener"' : '') . '>' . e(isset($c['t']) ? $c['t'] : 'Open') . '</a>';
    } elseif (isset($c['run'])) {
        $out .= '<a class="btn btn-ghost sm act" href="/?q=' . e(rawurlencode($c['run'])) . '" data-run-link data-kind="token" data-mint="' . e($c['run']) . '"><svg class="icon" aria-hidden="true" focusable="false"><use href="#i-search"/></svg><span class="act-label">' . e(isset($c['t']) ? $c['t'] : 'Investigate') . '</span></a>';
    } elseif (isset($c['addr'])) {
        $out .= '<a class="mono" href="https://explorer.solana.com/address/' . e($c['addr']) . '" target="_blank" rel="noopener">' . e(short_addr($c['addr'], 5, 5)) . '</a>';
    } elseif (isset($c['e']) && !isset($c['t'])) {
        $ev = isset($evidenceById[$c['e']]) ? $evidenceById[$c['e']] : null;
        $out .= $ev ? e($ev['display']) : '<span class="muted">n/a</span>';
    } elseif (isset($c['t'])) {
        $out .= e($c['t']);
    }
    if (isset($c['sub'])) {
        $out .= '<span class="cell-sub">' . e($c['sub']) . '</span>';
    }
    if (!empty($c['e'])) {
        $out .= ' ' . cite_list([$c['e']]);
    }
    return $out;
}

// The run control for a catalog entry: a Run button, a small form for its argument, or a link to its page.
function catalog_run(array $e, string $size = 'sm'): string
{
    $ph = ['token' => 'BONK or a mint address', 'coin' => 'JUP, a CoinGecko id or a mint', 'wallet' => 'A wallet address, or empty for your practice account', 'query' => 'What to look at'];
    $sm = $size === 'sm' ? ' sm' : '';
    if ($e['kind'] && $e['needs'] === 'none') {
        return '<a class="btn btn-secondary' . $sm . '" href="/?kind=' . e($e['kind']) . '">' . icon('play') . '<span>Run now</span></a>';
    }
    if ($e['kind'] && $e['needs']) {
        $id = 'run-' . e($e['slug']) . '-' . substr(md5(uniqid('', true)), 0, 5);
        $hint = !empty($e['example']) ? $e['example'] : (!empty($e['ex'][0]) ? $e['ex'][0] : $ph[$e['needs']]);
        $req = empty($e['optional']) && $e['needs'] !== 'wallet' ? ' required' : '';
        return '<form class="inline-form" action="/" method="get"><input type="hidden" name="kind" value="' . e($e['kind']) . '"><label class="sr" for="' . $id . '">' . e($e['label']) . ': ' . e($ph[$e['needs']]) . '</label><input id="' . $id . '" name="q" type="text" maxlength="200" autocomplete="off" spellcheck="false" placeholder="' . e($hint) . '"' . $req . (in_array($e['needs'], ['token', 'coin'], true) ? ' data-suggest="' . $e['needs'] . '" data-suggest-pick="run"' : '') . '><button type="submit" class="btn btn-secondary' . $sm . '">' . icon('play') . '<span>Run</span></button></form>';
    }
    return $e['url'] ? '<a class="btn btn-secondary' . $sm . '" href="' . e($e['url']) . '">' . icon('external-link') . '<span>Open</span></a>' : '';
}


// A token's figures at a glance, the same card the Telegram bot shows. Every value is a ledger entry with its tag.
function token_glance(array $r): string
{
    $d = $r['data'];
    $by = [];
    foreach ($r['evidence'] as $e) {
        $by[$e['label']] = $e;
    }
    $pf = function ($prefix) use ($by) {
        foreach ($by as $k => $e) {
            if (strpos($k, $prefix) === 0) {
                return $e;
            }
        }
        return null;
    };
    $cell = function ($label, $name = null) use ($by, $pf) {
        $e = isset($by[$label]) ? $by[$label] : $pf($label);
        if (!$e) {
            return '';
        }
        return '<div class="gl-row"><dt>' . e($name ?: $label) . '</dt><dd>' . e($e['display']) . ' ' . cite_list([$e['id']]) . '</dd></div>';
    };
    $box = function ($title, $icon, array $rows) {
        $rows = array_filter($rows);
        return $rows ? '<section class="gl-box"><h3>' . icon($icon) . '<span>' . e($title) . '</span></h3><dl>' . implode('', $rows) . '</dl></section>' : '';
    };
    $stats = [
        $cell('Price', 'Price'), $cell('Price in SOL', 'In SOL'), $cell('Market cap (onchain)', 'Market cap') ?: $cell('Fully diluted value', 'FDV'),
        $cell('24h DEX volume', 'Volume 24h'), $cell('1h volume in the deepest pool', 'Volume 1h'), $cell('DEX liquidity across all pools', 'Liquidity'),
        $cell('SOL side of the deepest pool, about half its liquidity', 'SOL pooled'), $cell('5m price change (deepest pool)', 'Move 5m'), $cell('1h price change (deepest pool)', 'Move 1h'),
        $cell('6h price change (deepest pool)', 'Move 6h'), $cell('1h buys in the deepest pool', 'Buys 1h'), $cell('1h sells in the deepest pool', 'Sells 1h'),
        $cell('24h unique buyers (deepest pool)', 'Buyers 24h'), $cell('All-time high', 'All-time high') ?: $cell('Highest price in the daily candles', 'Window high'),
        $cell('Rank in CoinGecko trending pools (Solana, 1h)', 'Trending'), $cell('CoinGecko users watching it', 'Watching on CoinGecko'),
    ];
    $sec = [
        $cell('Mint authority (onchain)', 'Mint authority'), $cell('Freeze authority (onchain)', 'Freeze authority'), $cell('Honeypot flag', 'Honeypot'),
        $cell('Round-trip cost', 'Sell-back cost'), $cell('SOL the simulated sale should return', 'Real-wallet sale'), $cell('Share of the main pool locked or burned', 'Pool money locked'),
        $cell('Supply held by the top 10 holders', 'Top 10'), $cell('Holder count', 'Holders'),
        $cell('Developer wallet holding', 'Developer holds'), $cell('Developer wallet SOL balance', 'Developer SOL'), $cell('Bonding curve progress', 'Bonding curve'),
        $cell('Graduated at', 'Graduated'), $cell('GeckoTerminal trust score', 'GT score'), $cell('Other Solana tokens using this ticker', 'Copycats'),
    ];
    $launch = [
        $cell('Supply bought in the first ', 'Bought in the first slots'), $cell('First buyers tracked now', 'First buyers'), $cell('First buyers who bought in the launch slot', 'Snipers'),
        $cell('First buyers holding what they bought', 'Hold'), $cell('First buyers who added', 'Added'), $cell('First buyers who sold part', 'Sold part'),
        $cell('First buyers who sold everything', 'Sold all'), $cell('Supply the first buyers bought', 'Their supply then'), $cell('Supply the first buyers hold now', 'Their supply now'),
        $cell('Deployer holding now', 'Deployer holds'), $cell('Deployer SOL balance', 'Deployer SOL'),
    ];
    $grid = '';
    if (!empty($d['launch']['first_buyers']['grid'])) {
        $cls = ['hold' => 'gb-hold', 'add' => 'gb-add', 'part' => 'gb-part', 'out' => 'gb-out'];
        $grid = '<div class="gb-grid" aria-label="The first buyers, in buy order: green holds, blue added, yellow sold part, red sold everything. Each square opens that wallet.">';
        $words = ['hold' => 'still holds what it bought', 'add' => 'added more', 'part' => 'sold part', 'out' => 'sold everything'];
        $list = isset($d['launch']['first_buyers']['list']) ? $d['launch']['first_buyers']['list'] : [];
        foreach ($d['launch']['first_buyers']['grid'] as $i => $x) {
            $b = isset($list[$i]) ? $list[$i] : null;
            if ($b) {
                $tip = 'Buyer ' . ($i + 1) . ', ' . short_addr($b['wallet']) . ': ' . $words[$x] . ($b['pct_bought'] !== null ? '. Bought ' . rtrim(rtrim(number_format($b['pct_bought'], 3, '.', ''), '0'), '.') . '% of supply' : '') . ((int) $b['slot'] === 0 ? ' in the launch slot' : '') . '. Open its portfolio brief.';
                $grid .= '<a class="' . $cls[$x] . '" href="/?kind=coach&amp;q=' . e($b['wallet']) . '" title="' . e($tip) . '" aria-label="' . e($tip) . '"></a>';
            } else {
                $grid .= '<span class="' . $cls[$x] . '"></span>';
            }
        }
        $grid .= '</div><p class="gb-key"><span class="gb-hold"></span>Hold <span class="gb-add"></span>Added <span class="gb-part"></span>Sold part <span class="gb-out"></span>Sold all</p>';
    }
    $html = $box('Stats', 'activity', $stats) . $box('Security', 'shield-check', $sec);
    $lb = $box('Launch and first buyers', 'users', $launch);
    if ($lb && $grid) {
        $lb = str_replace('</dl></section>', '</dl>' . $grid . '</section>', $lb);
    }
    return $html ? '<section class="rep-sec glance" aria-label="At a glance"><h2>At a glance</h2><div class="gl-grid">' . $html . $lb . '</div></section>' : '';
}
