<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sandermuller\PhpstanToMago\Tests\Support\MagoLine;

/**
 * Both ways Mago has counted lines in its JSON report, as each version wrote the same finding.
 *
 * Pinned here because one installation only ever produces one of them, so the engine tests exercise half.
 */
final class ReadsMagoLinesTest extends TestCase
{
    public function test_a_position_without_a_column_counts_from_zero(): void
    {
        $this->assertSame(5, MagoLine::of(['offset' => 39, 'line' => 4]));
    }

    public function test_a_position_with_a_column_counts_from_one(): void
    {
        $this->assertSame(5, MagoLine::of(['offset' => 39, 'line' => 5, 'column' => 12]));
    }
}
