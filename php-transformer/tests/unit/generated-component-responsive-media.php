<?php
declare(strict_types=1);

/** A deep list keeps native text when one picture needs a responsive-media block. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$post = static fn (string $title, string $image): string => '<div class="post"><div class="shot">' . $image . '</div><div><h2>' . $title . '</h2><p>About ' . $title . '.</p></div></div>';
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$html = '<!doctype html><html><head><title>Blog</title><style>.post{padding:8px}.shot{width:100px;height:80px}</style></head><body>' . str_repeat('<div class="wrap">', 14)
    . '<div class="feed">'
    . $post('First', '<picture><source srcset="/a.png 1x, /b.png 2x" type="image/png"><source srcset="/a.png 1x, /b.png 2x" type="image/webp"><img src="/a.png" alt="One"></picture>')
    . $post('Second', '<img src="/b.png" alt="Two">')
    . $post('Third', '<img src="/a.png" alt="Three">')
    . '</div>' . str_repeat('</div>', 14) . '</body></html>';
$blocks = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'website/a.png', 'content_base64' => base64_encode($png)),
        array('path' => 'website/b.png', 'content_base64' => base64_encode($png)),
    ),
))->toArray()['serialized_blocks'];

$failures = array();
foreach (array('/responsive-media ' => 1, 'wp:heading' => 3, 'wp:paragraph' => 3, '/gallery-' => 0, '/collection-' => 0) as $name => $count) {
    $found = preg_match_all('~<!-- wp:\S*' . preg_quote(str_replace('wp:', '', $name), '~') . '~', $blocks);
    if ($found !== $count) $failures[] = $name . ': expected ' . $count . ', found ' . $found;
}
if ($failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n" . substr($blocks, 0, 3000) . "\n");
    exit(1);
}
echo "OK generated component responsive media\n";
