<?php

declare(strict_types=1);

namespace MdViewer\Markdown;

/**
 * Refuses user-supplied Markdown whose single line is long enough to make
 * inline parsing quadratic.
 *
 * Measured on PHP 8.5.14 with league/commonmark 2.10.15: 100 kB on ONE line of
 * `*b* ` takes ~10 s (links ~5.6 s, code spans ~4.6 s), while the same bytes as
 * plain text take 44 ms. A byte-size cap alone does not stop this: 256 kB of
 * emphasis on one line is about a minute of CPU for one request, reachable
 * through the public clipboard preview (4 MB cap) and the machine render API
 * (256 kB cap). User input with a line over MAX_LINE_LENGTH is therefore
 * refused at the entry points (render API, clipboard preview/save, admin
 * preview, reader upload). Documents already on disk are not scanned here.
 */
final class InputGuard
{
    /** Longest single line accepted from user input, in bytes. */
    public const int MAX_LINE_LENGTH = 4000;

    /** 1-based number of the first line over the limit, or null when accepted. */
    public static function tooLongLine(string $markdown): ?int
    {
        $lines = preg_split('/\r\n|\n|\r/', $markdown);
        if ($lines === false) {
            return null;
        }
        foreach ($lines as $index => $line) {
            if (strlen($line) > self::MAX_LINE_LENGTH) {
                return $index + 1;
            }
        }

        return null;
    }

    public static function accepts(string $markdown): bool
    {
        return self::tooLongLine($markdown) === null;
    }
}
