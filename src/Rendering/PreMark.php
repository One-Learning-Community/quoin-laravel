<?php

declare(strict_types=1);

namespace Quoin\Laravel\Rendering;

/**
 * The marker the compile-time hook puts after a pre tag's opening tag, and its removal where it ended up in text.
 *
 * @internal Engine detail, not public API. It may change in any release.
 */
final class PreMark
{
    public const string START = "\u{E000}";

    /**
     * Removes START where the compile-time hook left it in text that only mentions a pre tag (inside a
     * PHP string): right after something shaped like a pre opening tag, escaped or not. A U+E000 anywhere
     * else is the author's own character and stays.
     */
    public static function unmark(string $text): string
    {
        $prefix = config('quoin.prefix', 'doc');
        if (!is_string($prefix) || !str_contains($text, self::START)) {
            return $text;
        }
        $pattern = '/((?:<|&lt;)\s*x[-:]' . preg_quote($prefix, '/') . '::pre\b[^<>]*?(?:>|&gt;))' . self::START . '/u';

        return preg_replace($pattern, '$1', $text) ?? $text;
    }
}
