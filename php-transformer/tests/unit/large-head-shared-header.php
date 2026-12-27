<?php
declare(strict_types=1);

/**
 * A page can carry more than a megabyte of inline styles. Its shared header is
 * still compiled with those styles: a menu strip that scrolls sideways keeps
 * its scrolling, and the header is the same as with a small head.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = '.bar{padding:12px}.strip{overflow-x:auto;width:100%}.strip ul{display:flex;list-style:none;margin:0;padding:0;white-space:nowrap}'
    . '.strip li{position:relative}.strip li ul{display:none;position:absolute;top:100%}.strip li:hover ul{display:block}';
$header = '<header class="bar"><nav class="strip"><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a>'
    . '<ul><li><a href="/team/">Team</a></li><li><a href="/history/">History</a></li></ul></li><li><a href="/contact/">Contact</a></li></ul></nav></header>';
$sharedHeader = static function (string $filler) use ($css, $header): array {
    $files = array();
    foreach (array('index' => 'Home', 'about' => 'About', 'contact' => 'Contact') as $slug => $title) {
        $files[] = array('path' => 'index' === $slug ? 'index.html' : $slug . '/index.html', 'content' => '<!doctype html><html><head><title>' . $title . '</title><style>/*' . $filler . '*/</style><style>' . $css . '</style></head><body>'
            . $header . '<main><h1>' . $title . '</h1><p>Copy</p></main></body></html>');
    }
    $shared = (new ArtifactCompiler())->prepareShared(array('entrypoint' => 'index.html', 'files' => $files))['shared_reduction']['inline_shell_compilation'];

    return array(
        array_column($shared['artifacts'], 'block_markup'),
        array_values(array_filter(array_column($shared['assets'], 'content'), static fn(mixed $content): bool => is_string($content) && !str_contains($content, 'xxxx'))),
    );
};
$small = $sharedHeader('x');
if (1 !== count($small[0])) throw new RuntimeException('The pages share one header, got ' . count($small[0]));
if ($small !== $sharedHeader(str_repeat('x', 1_200_000))) throw new RuntimeException('A large head changes the compiled shared header.');

echo "large-head-shared-header: passed\n";
