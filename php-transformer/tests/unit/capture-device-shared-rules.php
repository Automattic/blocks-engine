<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A popup captured on two devices brings its stylesheet twice, once behind each
 * device document's scope. The rules both devices share are converted once;
 * each document keeps its own rules in its own order.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$attribute = 'data-blocks-engine-capture-selected-document';
$desktop = ':where(html[' . $attribute . '="desktop"],html:not([' . $attribute . ']))';
$mobile = ':where(html[' . $attribute . '="mobile"])';
$both = ':where(html:not([' . $attribute . '="tablet"]))';
$rules = static fn (string $scope, array $colors): string => implode("\n", array_map(static fn (string $color): string => $scope . ' .card { color: ' . $color . '; }', $colors));
$compile = static function (string $css, string $documents = '"documents":["desktop","mobile","tablet"],"defaultDocument":"desktop"'): string {
    $html = '<!doctype html><html lang="en"><head><title>Cards</title><style>' . $css . '</style>'
        . '<script data-blocks-engine-capture-device-selection="">(function(){var c={' . $documents . '};document.documentElement.setAttribute("data-blocks-engine-capture-selected-document",c.defaultDocument);})();</script>'
        . '</head><body><main><p class="card">Card copy</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    return implode("\n", array_map(
        static fn (array $asset): string => (string) ($asset['content'] ?? ''),
        array_filter($result['assets'] ?? array(), static fn ($asset): bool => is_array($asset) && 'css' === ($asset['kind'] ?? '') && 'engine-support' !== ($asset['source'] ?? ''))
    ));
};
/** The device scope and colour of every card rule, in output order. */
$cards = static function (string $css) use ($attribute): array {
    preg_match_all('/(:where\(html(?:[^()]|\([^()]*\))*\))[^{}]*\{\s*color:\s*([a-z]+)/', $css, $matches, PREG_SET_ORDER);
    return array_map(static fn (array $match): string => $match[2] . ' ' . $match[1], $matches);
};
$expect = static fn (array $pairs): array => array_map(static fn (array $pair): string => $pair[0] . ' ' . $pair[1], $pairs);

// Work count: 40 shared rules reach conversion once, not once per device.
$names = array_map(static fn (int $index): string => 'c' . strtr((string) $index, '0123456789', 'abcdefghij'), range(0, 39));
$count = count($cards($compile($rules($desktop, $names) . $rules($mobile, $names))));
$assert(40 === $count, 'Rules two devices share are converted once. Expected 40 rules, got ' . $count . '.');

// A rule of one device, and rules the devices order differently, keep their
// place in each document's cascade.
$got = $cards($compile($rules($desktop, array('red', 'green', 'blue', 'gold')) . $rules($mobile, array('red', 'pink', 'blue', 'green', 'gold'))));
$seen = static fn (array $list, string $device): array => array_values(array_map(static fn (string $card): string => strstr($card, ' ', true), array_filter($list, static fn (string $card): bool => str_contains($card, $both) || str_contains($card, '="' . $device . '"]'))));
$assert(array('red', 'green', 'blue', 'gold') === $seen($got, 'desktop'), 'The desktop document keeps its rules in order. Got: ' . implode(' | ', $got));
$assert(array('red', 'pink', 'blue', 'green', 'gold') === $seen($got, 'mobile'), 'The phone document keeps its rules in order. Got: ' . implode(' | ', $got));
$assert(6 === count($got), 'Only the rule the devices order differently is stated twice. Got: ' . implode(' | ', $got));

// No rule crosses one that applies to every document.
$apart = $expect(array(array('red', $desktop), array('red', $mobile)));
$css = $compile($rules($desktop, array('red')) . ' .card { color: navy; } ' . $rules($mobile, array('red')));
$assert($apart === $cards($css), 'An unscoped rule keeps the copies on either side of it. Got: ' . implode(' | ', $cards($css)));

// Without the list of documents, the joined scope could reach a device that
// was captured without these rules.
$css = $compile($rules($desktop, array('red')) . $rules($mobile, array('red')), '"defaultDocument":"desktop"');
$assert($apart === $cards($css), 'An undeclared document list leaves the sheet alone. Got: ' . implode(' | ', $cards($css)));

echo "capture-device-shared-rules: ok\n";
