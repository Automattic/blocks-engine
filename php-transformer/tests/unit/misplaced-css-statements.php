<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A browser ignores an @namespace or @import that follows a style rule. When
// projection prunes the rules before it, the statement must not move to the
// front of the emitted stylesheet, where it would apply: a default namespace
// stops every untyped selector from matching HTML, and an @import loads a
// stylesheet the source never applied.

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) throw new RuntimeException($message);
};

$page = static fn (string $title): string => '<html><head><link rel="stylesheet" href="/site.css"></head><body><main><h1>' . $title . '</h1><div class="row"><p class="note">one</p><p>two</p></div></main></body></html>';

$stylesheets = static function (string $css, array $extra = array()) use ($page): string {
    $files = array( 'index.html' => $page('Home'), 'about/index.html' => $page('About'), 'site.css' => $css ) + $extra;
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray();
    if ( 'failed' === $result['status'] ) throw new RuntimeException('site compiles');
    $out = '';
    foreach ( $result['source_reports']['wordpress_site_plan']['assets'] ?? array() as $asset ) {
        // The projections of site.css: the shared sheet and any page copies.
        if ( str_starts_with(basename((string) ($asset['target_path'] ?? '')), 'site.') && is_string($asset['content'] ?? null) ) $out .= $asset['content'] . "\n";
    }
    return $out;
};

foreach ( array(
    'namespace after a pruned rule' => array(
        '.unused{color:red}@namespace "Widget";.row{display:flex;gap:10px}',
        array(),
        array( '.row{display:flex' ),
        array( '@namespace' ),
    ),
    'namespace after a kept rule' => array(
        '.row{gap:10px}@namespace "Widget";.note{text-indent:3px}',
        array(),
        array( '.row{gap:10px}', '.note{text-indent:3px}' ),
        array( '@namespace' ),
    ),
    'import after a pruned rule' => array(
        '.unused{color:red}@import url("late.css");.row{display:flex}',
        array( 'late.css' => '.note{outline:3px solid red}' ),
        array( '.row{display:flex' ),
        array( '@import' ),
    ),
    'leading namespace' => array(
        '@namespace svg url(http://www.w3.org/2000/svg);svg|rect{fill:red}.row{display:flex}',
        array(),
        array( '@namespace svg url(http://www.w3.org/2000/svg);', '.row{display:flex' ),
        array(),
    ),
) as $case => [ $css, $extra, $present, $absent ] ) {
    $out = $stylesheets($css, $extra);
    foreach ( $present as $needle ) $assert(str_contains($out, $needle), $case . ': emits ' . $needle . ' in ' . $out);
    foreach ( $absent as $needle ) $assert(! str_contains($out, $needle), $case . ': does not emit ' . $needle . ' in ' . $out);
}

echo "misplaced-css-statements: ok\n";
