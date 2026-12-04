<?php

namespace App\Connectors\Support;

/** Cleans a description written in another system before it is put on a storefront. */
final class SafeHtml
{
    private const TAGS = '<p><br><ul><ol><li><strong><b><em><i><u><h1><h2><h3><h4><h5><h6><a><table><thead><tbody><tr><th><td><blockquote><hr><div><span>';

    /** Basic formatting only: no scripts, styles or attributes, except web links. Null when no words are left. */
    public static function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        $html = (string) preg_replace('#<(script|style|iframe|object)\b[^>]*>.*?</\1\s*>#is', '', $html);
        $html = strip_tags($html, self::TAGS);
        $html = (string) preg_replace_callback('#<([a-z][a-z0-9]*)\b((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>#i', function (array $m) {
            $tag = strtolower($m[1]);
            if ($tag === 'a' && preg_match('#\bhref\s*=\s*(["\'])(https?://[^"\']+)\1#i', $m[2], $href)) {
                return '<a href="'.htmlspecialchars(html_entity_decode($href[2], ENT_QUOTES), ENT_QUOTES).'">';
            }

            return '<'.$tag.'>';
        }, $html);

        return self::text($html) === null ? null : trim($html);
    }

    /** The words of a description, without any formatting. */
    public static function text(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        $text = (string) preg_replace('#<br\s*/?>|</(p|div|li|h[1-6]|tr)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\u{A0}", ' ', $text)));

        return $text === '' ? null : $text;
    }
}
