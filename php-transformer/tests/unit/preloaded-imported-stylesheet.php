<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A sheet that a <style> loads through @import, and that the head also names
// in a `rel="preload" as="style"` hint, applies only at the @import. The hint
// does not apply it, so it must not be enqueued as a page stylesheet of its
// own: that copy lands after the page's later rules and wins over them.
$enqueued = static function (string $head): array {
    $page = '<!doctype html><html><head>' . $head . '<style>@import url("/assets/base.css");</style><style>.inset{padding:0 24px}</style></head><body><main><div class="box inset"><p>Text</p></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'website/index.html',
        'files' => array(
            array('path' => 'website/index.html', 'kind' => 'html', 'content' => $page),
            array('path' => 'website/assets/base.css', 'kind' => 'css', 'content' => '.box{padding:0}'),
        ),
    ))->toArray();
    $bootstrap = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write) {
        if ('functions.php' === ($write['target_path'] ?? null)) $bootstrap = (string) ($write['payload']['data'] ?? '');
    }
    if ('' === $bootstrap) throw new RuntimeException('The theme bootstrap was not written.');
    preg_match_all("/'(assets\\/website\\/assets\\/base\\.css)'/", $bootstrap, $matches);
    return $matches[1];
};

if (array() !== $enqueued('<link rel="preload" href="/assets/base.css" as="style">')) {
    throw new RuntimeException('A preload hint must not enqueue a sheet that only an @import applies.');
}
if (array() === $enqueued('<link rel="stylesheet" href="/assets/base.css">')) {
    throw new RuntimeException('A sheet that a stylesheet link also applies keeps its own enqueue.');
}
echo "Preloaded imported stylesheet passed\n";
