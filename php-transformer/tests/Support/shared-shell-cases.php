<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Rows are keyed by name: [input, expected-outcome assertion, 'compile' => false (optional)].
// Cache only repeated whole-compilation inputs. Staged and repeatability checks
// run explicitly in their assertions, rather than comparing a result to itself.
return static function (array $cases): void {
    $keys = $remaining = $compiled = array();
    foreach ($cases as $name => $row) {
        if (false === ($row['compile'] ?? true)) {
            continue;
        }
        $key = hash('sha256', serialize($row[0]));
        $keys[$name] = $key;
        $remaining[$key] = ($remaining[$key] ?? 0) + 1;
    }

    $compiler = new ArtifactCompiler();
    foreach ($cases as $name => $row) {
        [$input, $check] = $row;
        $assert = static function (bool $condition, string $message, mixed $detail = null) use ($name): void {
            if (!$condition) {
                throw new RuntimeException($name . ': ' . $message . (null === $detail ? '' : ' — ' . (is_string($detail) ? $detail : json_encode($detail))));
            }
        };
        try {
            if (!isset($keys[$name])) {
                $check($input, $assert);
                continue;
            }
            $key = $keys[$name];
            $result = $compiled[$key] ?? $compiler->compile($input);
            if (--$remaining[$key] > 0) {
                $compiled[$key] = $result;
            } else {
                unset($compiled[$key]);
            }
            $check($result, $assert, $input);
        } catch (Throwable $error) {
            throw new RuntimeException('Shared-shell case failed: ' . $name, 0, $error);
        }
    }
};
