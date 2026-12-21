<?php
declare(strict_types=1);

/**
 * Script-shaped text inside a <style> element is CSS text, not a script.
 *
 * Blog posts that paste a whole landing page into their body can carry an ad
 * snippet inside a `<style>` (`body<script>…</script><script src=…></script>{…}`).
 * A libxml round trip drops the embedded `</script>` end tags, leaving a bare
 * `<script src=…>` in the style text. Script removal before block conversion
 * used to match that text as an element running to the next real `</script>`,
 * deleting everything in between: the sidebar after main, the mobile capture
 * document, and the post body.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

$post = static fn (string $styleText): string => '<!doctype html><html><head><title>Post</title></head><body>'
    . '<main><article><h1>Post title</h1>'
    . '<div class="post-body"><style>.hero{color:red}' . $styleText . '{margin:0}</style>'
    . '<p>Post body paragraph</p></div></article></main>'
    . '<aside class="sidebar-container"><h3>Labels</h3><p>Sidebar widget text</p></aside>'
    . '<script>window.analytics = 1;</script>'
    . '</body></html>';

$cases = array(
    'reserialized ad snippet without end tags' => '<script>var atOptions = {};<script data-cfasync="false" src="https://ads.example/x.js">',
    'ad snippet with end tags' => '<script>var atOptions = {};</script><script data-cfasync="false" src="https://ads.example/x.js"></script>',
);

foreach ( $cases as $label => $styleText ) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            array('path' => 'index.html', 'content' => '<!doctype html><html><body><main><h1>Home</h1></main></body></html>'),
            array('path' => 'post.html', 'content' => $post($styleText)),
        ),
    ))->toArray();
    $markup = '';
    foreach ( $result['source_reports']['compiled_site']['pages'] ?? array() as $page ) {
        if ( 'post.html' === ($page['source_path'] ?? null) ) $markup = (string) ($page['block_markup'] ?? '');
    }
    $assert(str_contains($markup, 'Post body paragraph'), $label . ': post body content survives script removal');
    $assert(str_contains($markup, 'Sidebar widget text'), $label . ': sidebar after main survives script removal');
    $assert(!str_contains($markup, 'window.analytics'), $label . ': the real inline script is still removed');
}

if ( $failures > 0 ) {
    exit(1);
}

echo "script-text-inside-style-keeps-document: ok\n";
