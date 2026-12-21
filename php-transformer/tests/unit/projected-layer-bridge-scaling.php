<?php
declare(strict_types=1);

/**
 * The projected Core layer bridge scales with rules, not rules squared.
 *
 * For each layered rule, the bridge asks of every source element the rule
 * reaches whether all author rules that declare a property family on that
 * element are layered. Answering scans every rule that declares the family,
 * yet the answer depends only on the element and the family. Asking again
 * for every rule made a utility stylesheet whose rules reach the same
 * elements cost rules x rules x elements: a 1,554-element homepage spent a
 * fifth of its compile there. The answer is remembered for the projection
 * pass, so quadrupling the rules quadruples the work instead of multiplying
 * it by sixteen.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if ( ! $condition ) {
        fwrite(STDERR, $message . ('' === $detail ? '' : "\n" . substr($detail, 0, 1500)) . "\n");
        exit(1);
    }
};

$transform = static function (string $css, string $body): array {
    $html = '<!DOCTYPE html><html><head><title>Layered</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $start = getrusage();
    $result = (new HtmlTransformer())->transform($html, array())->toArray();
    $end = getrusage();
    return array(
        'css' => implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')),
        'blocks' => $result['serialized_blocks'],
        'cpu' => ($end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec']) * 1e6 + $end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec'],
    );
};

$images = static function (int $count, string $class): string {
    $body = '';
    for ( $i = 0; $i < $count; ++$i ) {
        $body .= '<p>Card ' . $i . '</p><img class="' . $class . '" src="https://example.com/card-' . $i . '.jpg" alt="Card ' . $i . '">';
    }
    return $body;
};

// Remembered answers stay per element: an unlayered rule on one image vetoes
// every bridge reaching it, even after a rule that reaches only the other
// images has asked the same family about them.
$veto = $transform(
    '@layer components{.pic{border-radius:4px}.solo{border-radius:8px}}.veto{border-radius:0}',
    $images(2, 'pic solo') . '<img class="pic veto" src="https://example.com/veto.jpg" alt="Veto">'
);
preg_match_all('/:root:root:root :is\(([^{}]*)\)\{border-radius:revert-layer\}/', $veto['css'], $bridges);
$assert(array() !== $bridges[1], 'The rule that never reaches the unlayered image bridges its family without copying a value.', $veto['css']);
foreach ( $bridges[1] as $selector ) {
    $assert(str_contains($selector, '.solo') && ! str_contains($selector, '.pic'), 'A rule reaching the unlayered image must not bridge its family.', $veto['css']);
}

// Every layered rule reaches every image and declares the same family.
$measure = static function (int $rules) use ($transform, $images): array {
    $css = '@layer components{';
    for ( $i = 0; $i < $rules; ++$i ) {
        $css .= '.pic:not(.absent-' . $i . '){border-radius:' . ( $i + 1 ) . 'px}';
    }
    $css .= '}';
    $body = $images(8, 'pic');
    $runs = array();
    for ( $repeat = 0; $repeat < 3; ++$repeat ) {
        $runs[] = $transform($css, $body);
    }
    $times = array_column($runs, 'cpu');
    sort($times);
    return array( 'bridges' => substr_count($runs[0]['css'], 'border-radius:revert-layer'), 'cpu' => $times[1] );
};

$small = $measure(60);
$large = $measure(240);
$assert($small['bridges'] >= 60 && 4 * $small['bridges'] === $large['bridges'], 'Each layered rule keeps its bridges.', json_encode(array( $small['bridges'], $large['bridges'] )));
// Linear work is about 4x; rules x rules work is about 16x (measured 11x
// once fixed per-transform costs are included).
$ratio = $large['cpu'] / max(1, $small['cpu']);
$assert($ratio < 7.0, sprintf('Quadrupling the layered rules took %.2fx CPU time.', $ratio));
printf("Projected layer bridge: %.2fx CPU time at four times the rules.\n", $ratio);
