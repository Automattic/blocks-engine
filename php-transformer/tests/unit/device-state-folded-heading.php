<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$gate = ':where([data-blocks-engine-capture-device-document="desktop"])';
$css = $gate . ' #t :is(p,h1,span[data-marker]){font-size:36px !important}' . $gate . '.phone #t :is(p,h1,span[data-marker]){font-size:22px !important}';
// A phone puts `phone` on <body>. The heading is addressed by a marker of its own.
$roots = '<script data-blocks-engine-capture-device-body="">(function(){var roots={"desktop":{"body":{"class":""}},"mobile":{"body":{"class":"phone"}}};})();</script>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Posts</title><style>' . $css . '</style></head><body>' . $roots
        . '<div style="display:contents" data-blocks-engine-capture-device-document="desktop"><main>'
        . '<section><div class="box"><div id="t" class="rich" data-testid="richTextElement"><h1 class="title"><span class="text">All posts</span></h1></div></div></section><p>After</p>'
        . '</main></div></body></html>'),
))->toArray();
$styles = implode("\n", array_column($result['assets'] ?? array(), 'content'));
$assert(1 === preg_match('/<h1\b[^>]*class="([^"]*)"/', (string) $result['serialized_blocks'], $heading), 'The heading survives.');
/** @return list<string> Selectors of the size's rules that name a class of the heading block. */
$selectors = static function (string $size) use ($styles, $heading): array {
    preg_match_all('/([^{}]+)\{[^{}]*font-size:[^{};]*' . $size . '[^{}]*\}/', $styles, $rules);
    $found = array();
    foreach ( $rules[1] as $prelude ) {
        foreach ( preg_split('/,(?![^(]*\))/', $prelude) ?: array() as $selector ) {
            foreach ( explode(' ', $heading[1]) as $class ) {
                if ( str_starts_with($class, 'blocks-engine-attribute-') && str_contains($selector, '.' . $class) ) $found[] = trim($selector);
            }
        }
    }
    return array_values(array_unique($found));
};
$resting = $selectors('36px');
$phone = $selectors('22px');
$assert(1 === count($resting), 'The resting size follows the heading: ' . $styles);
$assert(1 === count($phone), 'So does the phone size: ' . $styles);
$assert(1 === preg_match('/^(:where\(\[[a-z-]+="desktop"\]\))\.phone( .+)$/', $phone[0], $match), 'The phone class stays a live condition: ' . $phone[0]);
$assert($match[1] . $match[2] === $resting[0], 'It adds only its own class to the resting rule\'s weight: ' . $phone[0]);

echo "device-state-folded-heading: ok\n";
