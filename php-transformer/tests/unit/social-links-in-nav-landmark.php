<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Issue #4725: a nav holding nothing but social icons is one core/social-links
// block that paints the source glyphs, sprite references included. Any other
// link, or visible text, keeps the menu.

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$css = static fn (array $result): string => rawurldecode(implode("\n", array_column($result['assets'] ?? array(), 'content')));

$style = '<style>.row{display:flex;gap:12px}.item{display:block;width:32px;height:32px}.item svg{width:100%;height:100%;fill:#fafafa}.menu{list-style:none}</style>';
$symbols = '<symbol id="one" viewBox="0 0 64 64"><path d="M34 47V33h9z"/></symbol>'
    . '<symbol id="two" viewBox="0 0 64 64"><path d="M10 10h40v40z"/></symbol>'
    . '<symbol id="line" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="3"><path d="M4 4h20"/></symbol>'
    . '<symbol id="duo" viewBox="0 0 64 64"><path fill="#ff0000" d="M1 1h9v9z"/><path fill="#00ff00" d="M9 9h9v9z"/></symbol>';
$sprite = '<svg xmlns="http://www.w3.org/2000/svg" style="display:none">' . $symbols . '</svg>';
$link = static fn (string $url, string $label, string $content): string => '<a class="item" href="' . $url . '" aria-label="' . $label . '">' . $content . '</a>';
$use = static fn (string $id, string $viewBox = ' viewBox="0 0 64 64"', string $file = ''): string => '<svg' . $viewBox . '><use xlink:href="' . $file . '#' . $id . '"></use></svg>';
$facebook = $link('https://www.facebook.com/example', 'Facebook', $use('one'));
$tiktok = $link('https://www.tiktok.com/@example', 'TikTok', $use('two'));
$gitlab = $link('https://gitlab.com/example', 'GitLab', $use('two'));
$path = '<svg viewBox="0 0 64 64"><path d="M34 47V33h9z"/></svg>';
$nav = static fn (string $content): string => '<nav class="row">' . $content . '</nav>';
$convert = static fn (string $html): array => ( new HtmlTransformer() )->transform('<!doctype html><html><head>' . $style . '</head><body>' . $sprite . $html . '<main><h1>Lorem</h1><p>Ipsum.</p></main></body></html>')->toArray();

// name => nav, services in order, source glyphs the icons must paint
$social = array(
    'sprite icons' => array( $nav($facebook . $tiktok), array( 'facebook', 'tiktok' ), array( 'M34 47V33h9z', 'M10 10h40v40z' ) ),
    'single icon' => array( $nav($facebook), array( 'facebook' ), array( 'M34 47V33h9z' ) ),
    'inline icons' => array( $nav($link('https://www.facebook.com/example', 'Facebook', $path) . $tiktok), array( 'facebook', 'tiktok' ), array( 'M34 47V33h9z', 'M10 10h40v40z' ) ),
    'service without a core icon' => array( $nav($gitlab . $facebook), array( 'gitlab', 'facebook' ), array( 'M10 10h40v40z', 'M34 47V33h9z' ) ),
    'profile and email' => array( $nav($facebook . $link('mailto:hello@example.com', 'Email', $use('two'))), array( 'facebook', 'mail' ), array( 'M34 47V33h9z', 'M10 10h40v40z' ) ),
    'list items' => array( $nav('<ul class="menu"><li>' . $facebook . '</li><li>' . $tiktok . '</li></ul>'), array( 'facebook', 'tiktok' ), array( 'M34 47V33h9z', 'M10 10h40v40z' ) ),
    'symbol that owns the viewBox' => array( $nav($link('https://www.facebook.com/example', 'Facebook', $use('one', '')) . $tiktok), array( 'facebook', 'tiktok' ), array( 'viewBox="0 0 64 64"><g><g><path d="M34 47V33h9z"' ) ),
);
foreach ( $social as $name => [ $html, $services, $glyphs ] ) {
    $result = $convert($html);
    $blocks = $result['serialized_blocks'];
    $styles = $css($result);
    $assert(1 === substr_count($blocks, '<!-- wp:social-links ') && ! str_contains($blocks, 'wp:navigation'), $name . ': one core/social-links block replaces the menu');
    preg_match_all('/<!-- wp:social-link \{.*?"service":"([a-z]+)"/', $blocks, $found);
    $assert($services === $found[1], $name . ': services in source order, got ' . json_encode($found[1]));
    $assert(str_contains($blocks, 'is-style-logos-only') && str_contains($blocks, '"iconColorValue":"#fafafa"'), $name . ': logos only, in the source icon colour');
    $assert(! str_contains($blocks, '"size"') && 1 === preg_match('/>a>svg\)[^{]*\{width:100%;height:100%\}/', $styles) && 1 === preg_match('/\.item\.wp-block-social-link-anchor[^{]*\{display:block;width:32px;height:32px\}/', $styles), $name . ': the source icon size');
    foreach ( $glyphs as $glyph ) {
        $assert(1 === preg_match('/>svg\{[^}]*mask:url\("data:image\/svg\+xml,[^}]*' . preg_quote($glyph, '/') . '/', $styles), $name . ': the source glyph is painted: ' . $glyph);
    }
    $assert('pass' === $result['source_reports']['wp_block_validity']['status'], $name . ': valid blocks');
}

// Paint on the symbol itself reaches its shapes.
$outlined = $css($convert($nav($link('https://www.facebook.com/example', 'Facebook', str_replace('<svg', '<svg style="fill:none"', $use('line'))))));
$assert(str_contains($outlined, 'fill="none" stroke="#000" stroke-width="3"><path d="M4 4h20"'), 'an outlined symbol stays outlined');

// A captured sprite file resolves the same way.
$external = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array(
    array( 'path' => 'index.html', 'content' => '<!doctype html><html><head>' . $style . '</head><body><main><h1>Lorem</h1><p>Ipsum.</p>'
        . $nav($link('https://www.facebook.com/example', 'Facebook', $use('one', ' viewBox="0 0 64 64"', 'icons.svg')) . $link('https://www.tiktok.com/@example', 'TikTok', $use('two', ' viewBox="0 0 64 64"', 'icons.svg'))) . '</main></body></html>' ),
    array( 'path' => 'icons.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg">' . $symbols . '</svg>' ),
) ))->toArray();
$blocks = (string) $external['serialized_blocks'];
$assert(1 === substr_count($blocks, '<!-- wp:social-links ') && 2 === substr_count($blocks, '<!-- wp:social-link ') && ! str_contains($blocks, 'wp:navigation'), 'sprite file: one core/social-links block');
$assert(str_contains($css($external), 'M34 47V33h9z') && str_contains($css($external), 'M10 10h40v40z'), 'sprite file: the glyphs are painted');

// name => nav that keeps its menu, menu links
$menus = array(
    'text links' => array( $nav('<a href="https://www.facebook.com/example">Facebook</a><a href="https://www.tiktok.com/@example">TikTok</a>'), 2 ),
    'icon with visible text' => array( $nav($facebook . str_replace('</a>', '<span>TikTok</span></a>', $tiktok)), 2 ),
    'a page link among the icons' => array( $nav($facebook . $tiktok . $link('/about', 'About', $use('two'))), 3 ),
    'a site outside the known services' => array( $nav($facebook . $link('https://example.com/', 'Example', $use('two'))), 2 ),
    'email only' => array( $nav($link('mailto:hello@example.com', 'Email', $use('two'))), 1 ),
    'artwork in several colours' => array( $nav($facebook . $link('https://www.tiktok.com/@example', 'TikTok', $use('duo'))), 2 ),
);
foreach ( $menus as $name => [ $html, $links ] ) {
    $blocks = $convert($html)['serialized_blocks'];
    $assert(1 === substr_count($blocks, '<!-- wp:navigation ') && $links === substr_count($blocks, '<!-- wp:navigation-link ') && ! str_contains($blocks, 'wp:social-link'), $name . ': stays core/navigation');
}
$assert(str_contains($css($convert($menus['artwork in several colours'][0])), 'M9 9h9v9z'), 'several colours: the menu link draws the resolved glyph');

echo "Social links in a nav landmark passed.\n";
