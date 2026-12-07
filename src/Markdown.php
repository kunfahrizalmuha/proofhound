<?php
namespace Proofhound;

// A deliberately small Markdown renderer. Input is escaped first, so neither
// API data nor model output can inject HTML. Supports paragraphs, "- " lists,
// "### " headings, **bold**, internal [links](/path), evidence tags [E12], rule values ⟦x⟧ and quoted figures ⟪x⟫.
class Markdown
{
    public static function render(string $md): string
    {
        $md = str_replace("\r\n", "\n", trim($md));
        if ($md === '') {
            return '';
        }
        $blocks = preg_split("/\n{2,}/", $md);
        $html = '';
        foreach ($blocks as $block) {
            $lines = explode("\n", $block);
            $isList = true;
            foreach ($lines as $l) {
                if (!preg_match('/^\s*[-*]\s+/', $l)) {
                    $isList = false;
                    break;
                }
            }
            if ($isList) {
                $html .= '<ul>';
                foreach ($lines as $l) {
                    $html .= '<li>' . self::inline(preg_replace('/^\s*[-*]\s+/', '', $l)) . '</li>';
                }
                $html .= '</ul>';
            } elseif (preg_match('/^#{2,4}\s+(.*)$/', $lines[0], $m) && count($lines) === 1) {
                $html .= '<h4>' . self::inline($m[1]) . '</h4>';
            } else {
                $html .= '<p>' . implode('<br>', array_map([self::class, 'inline'], $lines)) . '</p>';
            }
        }
        return $html;
    }

    public static function inline(string $s): string
    {
        $s = e($s);
        $s = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s);
        // Internal links only: [text](/path). "//host" or "/\host" would leave the site, so a second slash or a
        // backslash right after the first is refused and the text stays plain.
        $s = preg_replace('#\[([^\]\[]{1,80})\]\((/(?![/\\\\])[A-Za-z0-9/_\-?=.;&]*)\)#', '<a href="$2">$1</a>', $s);
        $s = preg_replace_callback('/\[((?:E\d+)(?:\s*,\s*E\d+)*)\]/', function ($m) {
            $out = '';
            foreach (preg_split('/\s*,\s*/', $m[1]) as $id) {
                $out .= '<button type="button" class="cite" data-e="' . $id . '" aria-label="Evidence ' . $id . '">' . $id . '</button>';
            }
            return $out;
        }, $s);
        $s = preg_replace('/⟦([^⟧]*)⟧/u', '<span class="rule" title="Proofhound rule threshold, not data">$1</span>', $s);
        $s = preg_replace('/⟪([^⟫]*)⟫/u', '$1', $s);
        return $s;
    }

    // Plain text with markers removed, for meta descriptions and notifications.
    public static function plain(string $md): string
    {
        $s = preg_replace('/\s*\[(?:E\d+)(?:\s*,\s*E\d+)*\]/', '', $md);
        $s = preg_replace('#\[([^\]\[]{1,80})\]\((/[^)\s]*)\)#', '$1', $s);
        $s = str_replace(['**', '⟦', '⟧', '⟪', '⟫'], '', $s);
        $s = preg_replace('/^\s*[-*]\s+/m', '', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
