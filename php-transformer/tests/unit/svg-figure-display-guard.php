<?php
declare(strict_types=1);

// A source `img` display rule takes part on image figures when some rule hides
// one image. A figure drawn from an inline SVG was never an `img`, so the rule
// must not reach it: as `inline-block` it gained a line box and grew its row.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$result = (new HtmlTransformer())->transform(
    '<!doctype html><html><head><style>img{display:inline-block}.photo.is-off{display:none}.icon{width:24px;height:24px}</style></head><body>'
    . '<div class="row"><div class="icon"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></div><div>19 Metro Areas</div></div>'
    . '<div class="gallery"><img class="photo is-off" src="a.png" alt="A"></div><div class="gallery"><img class="photo" src="b.png" alt="B"></div>'
    . '</body></html>',
    array()
)->toArray();
$css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));

preg_match_all('/:where\(:where\(figure\)[^{}]*blocks-engine-synthetic-image-figure[^{}]*\{display:\s*inline-block\}/', $css, $rules);
$failures = array();
if ( array() === $rules[0] ) {
    $failures[] = 'the source img display rule must still take part on image figures';
}
foreach ( $rules[0] as $rule ) {
    if ( ! str_contains($rule, ':not(:where(:has( > img[src*="/inline-svg-"]') ) {
        $failures[] = 'the rule must leave out figures drawn from an inline SVG: ' . $rule;
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "svg-figure-display-guard: ok\n";
