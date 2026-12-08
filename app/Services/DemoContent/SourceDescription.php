<?php

namespace App\Services\DemoContent;

final class SourceDescription
{
    /** Image licensing never supplies the rights for accompanying text. */
    public static function capture(mixed $value, string $field, string $url, ?string $language = null,
        ?string $license = null, ?string $credit = null): array
    {
        $text = self::plain($value);
        $allowed = $text !== '' && in_array($license, ['CC0', 'CC BY 4.0', 'CC BY-SA 4.0'], true)
            && ($license === 'CC0' || trim($credit ?? '') !== '');

        return [$allowed ? $text : null, ['kind' => 'source_description', 'field' => $field, 'source_url' => $url,
            'language' => $language, 'available' => $text !== '', 'license' => $allowed ? $license : null,
            'attribution' => $allowed ? $credit : null, 'reuse' => $allowed ? 'allowed' : 'unverified']];
    }

    private static function plain(mixed $value): string
    {
        $text = is_string($value) ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $text = preg_replace('~<(?:script|style)\b[^>]*>.*?</(?:script|style)>~is', '', $text);
        $text = strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], ' ', $text));

        return mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? ''), 0, 1800);
    }
}
