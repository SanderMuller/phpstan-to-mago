# Dependencies with known conflicts

## `rector/type-perfect` is deliberately absent

The repo-init baseline ships both `rector/type-perfect` and `tomasvotruba/type-coverage`. Since type-coverage
2.3 absorbed type-perfect's rules under the same namespace, both register
`Rector\TypePerfect\Reflection\MethodNodeAnalyser`, and PHPStan aborts before analysing with "Multiple
services of type ... found". `hihaho/phpstan-rules` v3.15.1 fixed this the same way. Do not re-add it.

## The rule packages are installed to be read, not run

All four — `symplify/phpstan-rules`, `hihaho/phpstan-rules`, `tomasvotruba/type-coverage`,
`tomasvotruba/cognitive-complexity` — are dev dependencies so that CI resolves the same corpus a contributor
does, which is what makes the census meaningful. `hihaho/phpstan-rules` is listed under
`extra."phpstan/extension-installer".ignore`, because registering a corpus's rules against this repository's
own source is not what a corpus is for. Add a new corpus package the same way.

## `tomasvotruba/cognitive-complexity` stays on 1.2

1.3 counts differently: a `match` scores, a run of `&&` and `||` scores once per change of operator, and a
ternary nests. Nothing here got more complex, and every number in `phpstan-baseline.neon` stops matching while a
dozen classes and methods cross a limit they were under. The limits were chosen against 1.2, so the version is
part of the limit. Moving to 1.3 means choosing them again, in a change of its own.

## `sandermuller/rector-preset` and PHPStan move together

Rector runs on the installed PHPStan. PHPStan 2.4 reads a field of a `@phpstan-type` tag that Rector 2.8 does not
fill, and every file declaring or importing such a type then fails with `array_values(): Argument #1 ($array) must
be of type array, null given`. The preset pins one Rector minor per release, so it has to allow the 2.9 line.
