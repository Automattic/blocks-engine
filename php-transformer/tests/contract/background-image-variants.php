<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$files = array('index.html' => <<<'HTML'
<style>
.bg-photo { height: 200px; background: #000002 url(/media/image-2.svg) no-repeat fixed top center; background-size: cover }
@media (max-width: 480px) { .bg-photo { background-image: url(img-480.svg) } }
@media (max-width: 640px) and (min-width: 481px) { .bg-photo { background-image: url("about:blank") } }
@media (max-width: 800px) and (min-width: 641px) { .bg-photo { background-image: url(img-800.svg) } }
@media (max-width: 1200px) and (min-width: 801px) { .bg-photo { background-image: url(img-1200.svg) } }
@media (min-width: 1201px) { .bg-photo { background-image: url(img-1600.svg) } }
</style><main><div class="bg-photo"></div></main>
HTML);
foreach (array('media/image-2.svg' => 1800, 'img-480.svg' => 480, 'img-800.svg' => 800, 'img-1200.svg' => 1200, 'img-1600.svg' => 1600) as $path => $width) {
    $files[$path] = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="200"><rect width="100%" height="100%"/></svg>';
}

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$themeUri = 'https://example.test/theme';
$plan = (new WordPressSitePlanResolver())->resolve($result['source_reports']['wordpress_site_plan'], array('theme_uri' => $themeUri));
$chrome = HeadlessChrome::find(true);
$dir = HeadlessChrome::tempDirectory() . '/background-image-variants-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    // Keep published CSS at its theme path so Chrome resolves its relative URLs.
    $links = '';
    foreach ($plan['writes'] as $write) {
        $path = $write['target_path'];
        if (!str_ends_with($path, '.css') && !str_ends_with($path, '.svg')) {
            continue;
        }
        if (!is_dir(dirname($dir . '/' . $path))) {
            mkdir(dirname($dir . '/' . $path), 0777, true);
        }
        file_put_contents($dir . '/' . $path, $write['payload']['data']);
        if (str_ends_with($path, '.css')) {
            $links .= '<link rel="stylesheet" href="' . $path . '">';
        }
    }
    $markup = str_replace($themeUri . '/', '', $plan['pages'][0]['resolved_block_markup']);
    file_put_contents($dir . '/page.html', '<!doctype html>' . $links . $markup);
    $probe = <<<'HTML'
<script>
function probe(frame) {
    const view = frame.contentWindow;
    const host = view.document.querySelector('.bg-photo');
    const image = host.querySelector('img');
    const background = view.getComputedStyle(host).backgroundImage;
    const paint = image?.getClientRects().length ? image.currentSrc : (background.match(/^url\("(.*)"\)$/)?.[1] ?? background);
    frame.dataset.paint = paint === 'about:blank' ? 'none' : paint.replace(new URL('.', view.location.href).href, '');
}
</script>
HTML;
    $expected = array(390 => 'img-480.svg', 600 => 'none', 768 => 'img-800.svg', 1024 => 'img-1200.svg', 1440 => 'img-1600.svg');
    foreach (array_keys($expected) as $width) {
        $probe .= '<iframe width="' . $width . '" height="240" src="page.html" onload="probe(this)"></iframe>';
    }
    file_put_contents($dir . '/test.html', '<!doctype html>' . $probe);
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --user-data-dir='
        . escapeshellarg($dir . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
    $published = array_column($plan['writes'], 'target_path', 'source_path');
    foreach ($expected as $width => $image) {
        preg_match('/<iframe width="' . $width . '"[^>]*data-paint="([^"]*)"/', $output, $match);
        $paint = $match[1] ?? 'no probe';
        $target = 'none' === $image ? 'none' : ($published[$image] ?? null);
        if ($target !== $paint) {
            throw new RuntimeException('Expected published paint ' . $image . ' at ' . $width . 'px, got ' . $paint);
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "background-image-variants: ok\n";
