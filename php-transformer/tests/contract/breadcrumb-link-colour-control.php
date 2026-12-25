<?php
declare(strict_types=1);

// Core renders a trail's links afresh, so the source's link colours are put on
// Core's own parts. A block around the trail, or the trail itself, that is
// given a link colour in the editor still shows it; until then the trail rests
// and hovers as the source does.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/breadcrumb-item-rules/index.html');
$measure = static function (string $rules, string $wrapper, string $trail) use ($html): string {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><h1>Home</h1></main>',
        'goods/lamps/index.html' => str_replace('.breadcrumb-item a{color:#333}', $rules, $html),
    )))->toArray();
    $sheet = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css') && ! str_contains($write['target_path'], 'editor')) $sheet .= "\n" . ($write['payload']['data'] ?? '');
    }
    // What Core renders for the block, and what its elements support prints.
    $page = '<!doctype html><style>.probe a:where(:not(.wp-element-button)){color:#0b1c10}</style><style>' . $sheet . '</style>'
        . '<div class="wp-block-group ' . $wrapper . '"><nav class="wp-block-breadcrumbs ' . $trail . '"><ol><li><a href="/">Home</a></li><li><a href="/goods/">Goods</a></li><li><span aria-current="page">Lamps</span></li></ol></nav></div>'
        . '<script>document.body.innerHTML="<pre id=measurement>"+[...document.querySelectorAll("nav a")].map(a=>{const s=getComputedStyle(a);return s.color+"/"+s.textDecorationLine}).join(" ")+"</pre>"</script>';
    $file = HeadlessChrome::tempDirectory() . '/trail-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, $page);
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};
$twice = static fn (string $value): string => $value . ' ' . $value;
$cases = array(
    'a rule for the trail' => array('a{color:#007bff;text-decoration:none}.breadcrumb-item a{color:#333}', 'rgb(51, 51, 51)/none'),
    'a rule for all links only' => array('a{color:#007bff;text-decoration:none}', 'rgb(0, 123, 255)/none'),
    'a rule through an ancestor' => array('a{color:#007bff;text-decoration:none}nav .breadcrumb a{color:#333}', 'rgb(51, 51, 51)/none'),
);
foreach ($cases as $name => [$rules, $rest]) {
    $failures = array();
    foreach (array('at rest' => array('', '', $rest), 'in a block with a link colour' => array('probe has-link-color', '', 'rgb(11, 28, 16)/none'), 'with its own link colour' => array('', 'probe has-link-color', 'rgb(11, 28, 16)/none')) as $state => [$wrapper, $trail, $expected]) {
        $actual = $measure($rules, $wrapper, $trail);
        if ($twice($expected) !== $actual) $failures[] = "$state: expected " . $twice($expected) . ", got $actual";
    }
    if ($failures) throw new RuntimeException("Trail links painted by $name, " . implode('; ', $failures));
}
echo "Breadcrumb link colour control passed\n";
