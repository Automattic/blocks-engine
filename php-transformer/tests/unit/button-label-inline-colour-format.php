<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A coloured span in a link's button label is the editor's text-colour format.
 *
 * Its colour stayed in the theme stylesheet, so the editor showed no control
 * for it and a colour set on the button did not reach that text.
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$label = static function (string $css, string $label = '<strong>First</strong><span>Ask us</span>') use ($assert): string {
    $html = '<!doctype html><html><head><title>T</title><style>:root{--muted:#3d5163}body{margin:0;color:#16324a;background:#fff}'
        . '.offer{display:grid;gap:2px;padding:14px 16px;border:1px solid #ccd;background:#eef5fb;color:#16324a;text-decoration:none}'
        . $css . '</style></head><body><main><h1>Plans</h1><p>Hello there</p><a class="offer" href="#a">' . $label . '</a></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array(
        'entry_path' => 'website/index.html',
        'files'      => array(array('path' => 'website/index.html', 'content' => $html)),
    ))->toWordPressSitePlanView()['wordpress_site_plan'];
    $markup = (string) $plan['pages'][0]['canonical_block_markup'];
    $assert(1 === preg_match('~<a\b[^>]*wp-block-button__link[^>]*>(.*?)</a>~s', $markup, $match), 'The link is a button. Got: ' . $markup);
    return $match[1];
};
$format = '~<strong>First</strong><mark style="background-color:rgba\(0, 0, 0, 0\)[^"]*" class="has-inline-color has-[\w-]+-color[^"]*"[^>]*>Ask us</mark>~';

$got = $label('.offer span{color:var(--muted);font-size:.88rem}');
$assert(1 === preg_match($format, $got), 'A colour from a custom property is the text-colour format. Got: ' . $got);
$assert(str_contains($got, '--blocks-engine-richtext-marker:'), 'The run keeps the marker its other rules select. Got: ' . $got);
$got = $label('.offer span{color:#a1235f}');
$assert(1 === preg_match($format, $got), 'A literal colour is the text-colour format. Got: ' . $got);

// The format holds one colour for every width and state, and clears the background.
foreach (array(
    'hover'      => '.offer span{color:#a1235f}.offer:hover span{color:#fff}',
    'breakpoint' => '.offer span{color:#a1235f}@media(max-width:600px){.offer span{color:#000}}',
    'background' => '.offer span{color:#a1235f;background:#fee}',
) as $case => $css) {
    $got = $label($css);
    $assert(! str_contains($got, 'has-inline-color'), "A run with its own $case rule keeps the rule. Got: " . $got);
}

echo "button-label-inline-colour-format: ok\n";
