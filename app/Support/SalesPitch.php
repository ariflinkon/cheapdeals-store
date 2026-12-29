<?php

namespace App\Support;

/**
 * Reads the parts of a product sales page out of content written in the admin: the headline, lead and promises of the
 * short description, and how each page section should look.
 */
class SalesPitch
{
    public const LOOKS = ['auto', 'check', 'chips', 'problem'];

    /**
     * A short description written as "bold line, text, list" becomes headline, lead and points. Anything else comes back
     * whole in "rest", so no text of the owner is ever lost.
     *
     * @return array{headline: string, lead: string, points: list<string>, rest: string}
     */
    public static function parse(?string $html): array
    {
        $html = (string) str((string) $html)->sanitizeHtml();
        $pitch = ['headline' => '', 'lead' => '', 'points' => [], 'rest' => trim($html)];

        if (preg_match('~^\s*<p>\s*<strong>(.+?)</strong>\s*</p>\s*(?:<p>(.*?)</p>)?\s*(?:<ul>(.*?)</ul>)?\s*$~us', $html, $m)) {
            preg_match_all('~<li>(.*?)</li>~us', $m[3] ?? '', $items);
            $pitch = ['headline' => static::text($m[1]), 'lead' => static::text($m[2] ?? ''),
                'points' => array_values(array_filter(array_map(static::text(...), $items[1]))), 'rest' => ''];
        }

        return $pitch;
    }

    /**
     * CSS classes for one resolved page section. Lists of short names become chips unless the owner chose a look.
     *
     * @param  array{type: string, data: array<string, mixed>}  $block
     */
    public static function look(array $block): string
    {
        $data = $block['data'];
        if ($block['type'] === 'features') {
            return 'sx-features '.(count($data['items'] ?? []) <= 4 ? 'few' : 'many');
        }
        if ($block['type'] !== 'rich_text') {
            return 'sx-'.$block['type'];
        }
        $look = in_array($data['look'] ?? null, self::LOOKS, true) ? $data['look'] : 'auto';
        if ($look === 'auto') {
            preg_match_all('~<ul>.*?</ul>~us', (string) $data['content'], $lists);
            preg_match_all('~<li>(.*?)</li>~us', implode('', $lists[0]), $items);
            $lengths = array_map(fn (string $item) => mb_strlen(static::text($item)), $items[1]);
            $look = count($lengths) >= 4 && max($lengths) <= 24 ? 'chips' : 'check';
        }

        return 'sx-text look-'.$look;
    }

    private static function text(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }
}
