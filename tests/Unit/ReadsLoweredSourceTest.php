<?php

declare(strict_types=1);

namespace Sandermuller\PhpstanToMago\Tests\Unit;

use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandermuller\PhpstanToMago\SourceIndex;

/**
 * What a rule package's downgraded release is read back as.
 *
 * Asserted on the parsed source rather than on an emitted plugin, because the claim is that everything after the
 * parse sees the same rule whichever of the two spellings shipped. The spellings on the left are copied from
 * `symplify/phpstan-rules` 14.18, and the ones on the right from the same helpers in 14.12.
 *
 * The rows that must *not* move matter as much. Each is one condition away from the shape, and reading it as the
 * call would answer a different question from the one the code asks.
 */
final class ReadsLoweredSourceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function lowered(): iterable
    {
        yield 'a flag set by the first match' => [
            '$found = false; foreach (self::TYPES as $type) { if ($class->is($type)) { $found = true; break; } } return $found;',
            'return array_any(self::TYPES, fn($type) => $class->is($type));',
        ];
        yield 'the same flag, negated by its reader' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $found = true; break; } } if (! $found) { return []; } return $own;',
            'if (!array_any($names, fn($name) => $name === $own)) { return []; } return $own;',
        ];
        yield 'the left end of a longer condition' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $found = true; break; } } return $found && $own !== null;',
            'return array_any($names, fn($name) => $name === $own) && $own !== null;',
        ];
        yield 'a flag cleared by the first item that fails' => [
            '$found = true; foreach ($types as $type) { if (! $this->allows($type)) { $found = false; break; } } return $found;',
            'return array_all($types, fn($type) => $this->allows($type));',
        ];
        yield 'a flag cleared by a condition with nothing to unwrap' => [
            '$found = true; foreach ($types as $type) { if ($class->is($type)) { $found = false; break; } } return $found;',
            'return array_all($types, fn($type) => !$class->is($type));',
        ];
        yield 'an ending compared from the back' => [
            "return substr_compare(\$name, 'Trait', -strlen('Trait')) === 0;",
            "return str_ends_with(\$name, 'Trait');",
        ];
        yield 'a beginning that is not there' => [
            'return strncmp($name, self::PREFIX, strlen(self::PREFIX)) !== 0;',
            'return !str_starts_with($name, self::PREFIX);',
        ];
        yield 'a contained string, through a helper class' => [
            "return Strings::contains(\$text, 'Route');",
            "return str_contains(\$text, 'Route');",
        ];
        yield 'a lowered call inside a lowered loop' => [
            '$found = false; foreach (self::ENDS as $end) { if (substr_compare($file, $end, -strlen($end)) === 0) { $found = true; break; } } return $found;',
            'return array_any(self::ENDS, fn($end) => str_ends_with($file, $end));',
        ];
    }

    #[DataProvider('lowered')]
    public function test_a_lowered_spelling_reads_as_the_call_it_stands_for(string $lowered, string $written): void
    {
        $this->assertSame($this->read($written), $this->read($lowered));
    }

    /** @return iterable<string, array{string}> */
    public static function leftAlone(): iterable
    {
        yield 'a loop that keeps going after a match' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $found = true; } } return $found;',
        ];
        yield 'a match that does something else as well' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $this->seen($name); $found = true; break; } } return $found;',
        ];
        yield 'a loop variable read afterwards' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $found = true; break; } } if ($found) { return $name; } return null;',
        ];
        yield 'a flag read twice' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $found = true; break; } } if ($found) { return 1; } return $found;',
        ];
        yield 'a flag read after something else has run' => [
            '$found = false; foreach ($names as $name) { if ($name === $own) { $found = true; break; } } return $this->first() && $found;',
        ];
        yield 'a loop that looks at the key' => [
            '$found = false; foreach ($names as $key => $name) { if ($name === $own) { $found = true; break; } } return $found;',
        ];
        yield 'a loop variable an enclosing loop reads on its next turn' => [
            'foreach ($rows as $row) { $this->seen($name ?? null); $found = false; foreach ($row as $name) { if ($name) { $found = true; break; } } if ($found) { return 1; } } return 2;',
        ];
        yield "a length that is not the needle's" => ["return strncmp(\$name, 'Abstract', 3) === 0;"];
        yield 'a length of something else' => ['return strncmp($name, $prefix, strlen($name)) === 0;'];
        yield 'an offset counted from the front' => ["return substr_compare(\$name, 'Trait', strlen('Trait')) === 0;"];
        yield 'an ordering rather than an equality' => ["return strncmp(\$name, 'A', strlen('A')) > 0;"];
        yield 'an empty needle, which the two answer differently' => ["return substr_compare(\$name, '', -strlen('')) === 0;"];
    }

    #[DataProvider('leftAlone')]
    public function test_a_near_miss_stays_what_it_was(string $code): void
    {
        $read = $this->read($code);

        foreach (['array_any', 'array_all', 'str_starts_with', 'str_ends_with', 'str_contains'] as $call) {
            $this->assertStringNotContainsString($call, $read);
        }
    }

    private function read(string $body): string
    {
        $parsed = SourceIndex::parse('<?php class Probe { public function ask() { ' . $body . ' } }');
        $this->assertNotNull($parsed);

        return (new Standard())->prettyPrint($parsed);
    }
}
