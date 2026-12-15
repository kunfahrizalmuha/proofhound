<?php
namespace Proofhound;

class View
{
    public static function page(string $name, array $vars, array $meta): void
    {
        require_once __DIR__ . '/view_helpers.php';
        header('Content-Type: text/html; charset=utf-8');
        $meta += [
            'title' => 'Proofhound',
            'description' => 'Solana token due diligence with a receipt for every number.',
            'path' => '/',
            'type' => 'website',
            'image' => null,
            'noindex' => false,
        ];
        $vars['meta'] = $meta;
        ob_start();
        self::inc($name, $vars);
        $content = ob_get_clean();
        self::inc('layout', ['content' => $content, 'meta' => $meta, 'page' => $name]);
    }

    public static function partial(string $name, array $vars): void
    {
        require_once __DIR__ . '/view_helpers.php';
        header('Content-Type: text/html; charset=utf-8');
        self::inc($name, $vars);
    }

    public static function inc(string $name, array $vars): void
    {
        extract($vars, EXTR_SKIP);
        include PH_ROOT . '/views/' . $name . '.php';
    }

    public static function theme(): string
    {
        return isset($_COOKIE['ph_theme']) && $_COOKIE['ph_theme'] === 'light' ? 'light' : 'dark';
    }

    // Research mode: 'on' shows the source tag of every number, the ledger and the raw data; 'off' is the simple
    // view with the answer in plain words. null until the visitor has chosen (the page then shows the choice).
    public static function research()
    {
        $v = isset($_COOKIE['ph_research']) ? (string) $_COOKIE['ph_research'] : '';
        return $v === 'on' || $v === 'off' ? $v : null;
    }

    // Line chart: an SVG stretched to the plot box for the marks, HTML for every label so
    // text stays crisp and readable at any width. $series: [[unix, value], ...] oldest first.
    public static function chart(array $series, array $opt = []): string
    {
        $n = count($series);
        if ($n < 2) {
            return '<p class="muted">Not enough history to draw a chart.</p>';
        }
        $vals = array_map(function ($p) {
            return (float) $p[1];
        }, $series);
        $min = min($vals);
        $max = max($vals);
        if ($max == $min) {
            $max = $min * 1.01 + 1e-12;
        }
        $pad = ($max - $min) * 0.12;
        // Values that can go negative (returns, changes) keep their own floor; prices and counts stop at zero.
        $lo = $min < 0 ? $min - $pad : max(0, $min - $pad);
        $hi = $max + $pad;
        $W = 1000;
        $H = 300;
        $pts = [];
        foreach ($series as $i => $p) {
            $x = $i / ($n - 1) * $W;
            $y = $H - (((float) $p[1] - $lo) / ($hi - $lo)) * $H;
            $pts[] = [round($x, 2), round($y, 2)];
        }
        $line = 'M' . implode(' L', array_map(function ($p) {
            return $p[0] . ' ' . $p[1];
        }, $pts));
        $area = $line . ' L' . $W . ' ' . $H . ' L0 ' . $H . ' Z';
        $fmt = isset($opt['fmt']) ? $opt['fmt'] : function ($v) {
            return Format::usd($v);
        };
        // Axis labels sit in a 66 pixel column, so large dollar values take the short form ($1.78T) there;
        // the end label and the text for screen readers keep the full figure.
        $tickFmt = isset($opt['fmt']) ? $opt['fmt'] : function ($v) {
            return Format::usd($v, true);
        };
        $dateFmt = isset($opt['date']) ? $opt['date'] : 'M j';
        // Three clean ticks across the visible range.
        $ticks = [];
        for ($k = 0; $k < 3; $k++) {
            $v = $lo + ($hi - $lo) * (0.15 + 0.35 * $k);
            $ticks[] = [$v, 100 - (($v - $lo) / ($hi - $lo)) * 100];
        }
        $grid = '';
        $yl = '';
        foreach ($ticks as $t) {
            $grid .= '<line x1="0" x2="' . $W . '" y1="' . round($H * $t[1] / 100, 1) . '" y2="' . round($H * $t[1] / 100, 1) . '" />';
            $yl .= '<span style="top:' . round($t[1], 2) . '%">' . e($tickFmt($t[0])) . '</span>';
        }
        $last = $pts[$n - 1];
        $first = $series[0][0];
        $mid = $series[(int) floor(($n - 1) / 2)][0];
        $end = $series[$n - 1][0];
        $data = [];
        foreach ($series as $p) {
            $data[] = [(int) $p[0], (float) $p[1]];
        }
        $label = isset($opt['label']) ? $opt['label'] : 'Price';
        $aria = $label . ' from ' . gmdate('M j', $first) . ' to ' . gmdate('M j', $end) . ': starts at ' . $fmt($vals[0]) . ', ends at ' . $fmt($vals[$n - 1]) . ', low ' . $fmt($min) . ', high ' . $fmt($max) . '.';
        $chg = $vals[0] > 0 ? ($vals[$n - 1] / $vals[0] - 1) * 100 : 0;
        $dir = $chg > 0.005 ? 'up' : ($chg < -0.005 ? 'down' : 'flat');

        $h = '<div class="chart" data-chart=\'' . e(json_enc(['points' => $data, 'kind' => isset($opt['kind']) ? $opt['kind'] : 'usd', 'date' => $dateFmt === 'M j' ? 'day' : 'hour'])) . '\'>';
        $h .= '<div class="chart-plot" tabindex="0" role="img" aria-label="' . e($aria) . '">';
        $h .= '<div class="chart-y" aria-hidden="true">' . $yl . '</div>';
        $h .= '<svg class="chart-svg" viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
        $h .= '<g class="chart-grid">' . $grid . '</g>';
        $h .= '<path class="chart-area chart-' . $dir . '" d="' . $area . '" />';
        $h .= '<path class="chart-line chart-' . $dir . '" d="' . $line . '" vector-effect="non-scaling-stroke" />';
        $h .= '</svg>';
        foreach (isset($opt['marks']) ? $opt['marks'] : [] as $mk) {
            // $mk: [unix time, 'buy'|'sell']: placed on the nearest point.
            $best = 0;
            foreach ($series as $i => $p) {
                if (abs($p[0] - $mk[0]) < abs($series[$best][0] - $mk[0])) {
                    $best = $i;
                }
            }
            $h .= '<span class="chart-mark mk-' . e($mk[1]) . '" style="left:' . round($pts[$best][0] / $W * 100, 2) . '%;top:' . round($pts[$best][1] / $H * 100, 2) . '%" title="' . e(ucfirst($mk[1]) . ' ' . gmdate('M j, H:i', (int) $mk[0])) . '" aria-hidden="true"></span>';
        }
        $h .= '<span class="chart-dot chart-' . $dir . '" style="left:' . round($last[0] / $W * 100, 2) . '%;top:' . round($last[1] / $H * 100, 2) . '%" aria-hidden="true"></span>';
        $h .= '<span class="chart-end" style="top:' . round($last[1] / $H * 100, 2) . '%" aria-hidden="true">' . e($fmt($vals[$n - 1])) . '</span>';
        $h .= '</div>';
        $h .= '<div class="chart-x" aria-hidden="true"><span>' . gmdate($dateFmt, $first) . '</span><span>' . gmdate($dateFmt, $mid) . '</span><span>' . gmdate($dateFmt, $end) . '</span></div>';
        $h .= '<details class="chart-table"><summary>Show the data</summary><div class="table-scroll"><table class="t"><thead><tr><th scope="col">' . ($dateFmt === 'M j' ? 'Day (UTC)' : 'Hour (UTC)') . '</th><th scope="col" class="num">' . e($label) . '</th></tr></thead><tbody>';
        foreach (array_reverse($series) as $p) {
            $h .= '<tr><td>' . gmdate($dateFmt === 'M j' ? 'M j, Y' : 'M j, H:i', (int) $p[0]) . '</td><td class="num">' . e($fmt((float) $p[1])) . '</td></tr>';
        }
        $h .= '</tbody></table></div></details>';
        $h .= '</div>';
        return $h;
    }
}
