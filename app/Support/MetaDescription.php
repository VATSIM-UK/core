<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

class MetaDescription
{
    public static function fromHtml(?string $html): ?string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?(?:</\1>|$)#is', '', (string) $html) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/(?:\s|\x{00A0})+/u', ' ', $text) ?? '');

        return $text === '' ? null : Str::limit($text, 157);
    }
}
