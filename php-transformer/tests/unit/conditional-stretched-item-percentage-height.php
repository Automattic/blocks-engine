<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/*
 * A project page lays its cover out as the second column of a grid that only
 * exists at desktop widths. The grid stretches the cover to the row height
 * (its `min-height:100vh`), so an unconditional `height:100%` on the wrappers
 * inside the cover resolves against that box, and the object-fit image fills
 * it. Rewriting the wrappers to `height:auto` drops the box back to the
 * image's intrinsic ratio. The auto-sized percentage-height projection must
 * read the stretch chain under the condition stacks the author declared on it,
 * whether that is a `@media` or a `@container` query.
 */

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( $condition ) {
        return;
    }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
};

$rulesFor = static function (string $html, string $selector): array {
    $css = '';
    foreach ( ( new HtmlTransformer() )->transform($html)->toArray()['assets'] ?? array() as $asset ) {
        if ( is_array($asset) && 'css' === ($asset['kind'] ?? '') ) {
            $css .= (string) ($asset['content'] ?? '');
        }
    }
    preg_match_all('/(?<![\w-])' . preg_quote($selector, '/') . '\{[^}]*\}/', $css, $matches);

    return $matches[0];
};

$page = static fn (string $css): string => '<!doctype html><html><head><style>'
    . '.cover{position:relative;overflow:hidden}'
    . '.gallery{width:100%;height:100%}'
    . '.frame{position:relative;width:100%;height:100%;aspect-ratio:16/9}'
    . '.frame img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
    . $css
    . '</style></head><body><main><section class="wrap"><div class="layout">'
    . '<div class="info"><h1>Project title</h1><p>A short description of the project.</p></div>'
    . '<div class="cover"><div class="gallery"><div class="frame"><img src="https://example.com/photo.jpg" alt="Photo" width="1600" height="900"></div></div></div>'
    . '</div></section></main></body></html>';

$stretched = '.layout{display:grid;grid-template-columns:1fr 1fr}.cover{height:100%;min-height:100vh}';
$cases = array(
    'media-query grid' => '@media (min-width:800px){' . $stretched . '}',
    'container-query grid' => '.wrap{container-type:inline-size}@container (min-width:800px){' . $stretched . '}',
);
foreach ( $cases as $label => $css ) {
    foreach ( array( '.gallery', '.frame' ) as $selector ) {
        $rules = $rulesFor($page($css), $selector);
        $assert(
            str_contains(implode(' ', $rules), 'height:100%') && ! str_contains(implode(' ', $rules), 'height:auto'),
            "{$label}: {$selector} keeps height:100% inside the stretched cover, got " . implode(' ', $rules)
        );
    }
}

// Without a grid the cover is a block with auto height in every domain, so
// the percentage stays indefinite and still collapses to auto.
$rules = $rulesFor($page('@media (min-width:800px){.cover{min-height:100vh}}'), '.gallery');
$assert(
    str_contains(implode(' ', $rules), 'height:auto') && ! str_contains(implode(' ', $rules), 'height:100%'),
    'a percentage inside an unstretched auto-height cover still collapses, got ' . implode(' ', $rules)
);

if ( $failures > 0 ) {
    fwrite(STDERR, "Conditional stretched item percentage height: {$failures} failed\n");
    exit(1);
}

echo "Conditional stretched item percentage height passed\n";
