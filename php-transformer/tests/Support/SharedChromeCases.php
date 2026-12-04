<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Closure;
use RuntimeException;
use Throwable;

final class SharedChromeCases
{
    /**
     * Row keys name the cases. The default operation compiles an artifact;
     * direct selector/projection cases supply their own operation. An expected
     * value is compared strictly, or a closure checks a compound outcome.
     *
     * @param array<string, array{input: mixed, options?: mixed, actual?: Closure, expected: mixed}> $cases
     */
    public static function run(array $cases): void
    {
        $compiler = new ArtifactCompiler();
        $assert = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };

        foreach ($cases as $name => $case) {
            try {
                $options = $case['options'] ?? null;
                $actual = isset($case['actual'])
                    ? $case['actual']($case['input'], $options)
                    : $compiler->compile($case['input']);
                $expected = $case['expected'];
                if ($expected instanceof Closure) {
                    $expected($actual, $assert, $options);
                } else {
                    $assert($expected === $actual, 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
                }
            } catch (Throwable $failure) {
                throw new RuntimeException($name . ': ' . $failure->getMessage(), 0, $failure);
            }
        }

        printf("Shared chrome: %d cases passed.\n", count($cases));
    }
}
