<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago\Tests\Support;

/**
 * The 1-based line a finding in Mago's JSON report starts on, which is how PHPStan counts them.
 *
 * Mago changed how it counts here. Up to 1.60 a position in the JSON report was `{offset, line}` with the line
 * counted from zero, while its own listing counted from one. From 1.61 it is `{offset, line, column}` with the
 * line counted from one. This repository supports both, so the correction has to depend on the report.
 *
 * Decided by `column`, which arrived together with the new count, rather than by the installed version: the
 * report being read is the thing in question, and it carries the answer. Every reader comes through here
 * because the correction used to be a `+ 1` copied to each of them, and all of them went wrong at once.
 */
final readonly class MagoLine
{
    /**
     * @param array{line?: int, column?: int, ...}|null $start the `span.start` of an annotation
     */
    public static function of(?array $start): int
    {
        $line = $start['line'] ?? 0;

        return isset($start['column']) ? $line : $line + 1;
    }
}
