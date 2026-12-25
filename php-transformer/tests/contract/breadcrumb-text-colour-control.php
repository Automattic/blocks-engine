<?php
declare(strict_types=1);

// Core renders a trail's current item afresh, so the source's colour for it is
// put on Core's own parts. A block around the trail, or the trail itself, that
// is given a text colour in the editor still shows it; until then the current
// item keeps the source's colour, also inside a block the source coloured.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/breadcrumb-item-rules/index.html');
$measure = static function (string $rules, string $wrapper, string $trail, string $box) use ($html): string {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><h1>Home</h1></main>',
        'goods/lamps/index.html' => str_replace(array('.breadcrumb-item.active{color:#8a8a8a}', 'class="wide"', 'class="narrow"'), array($rules, 'class="wide"' . $box, 'class="narrow"' . $box), $html),
    )))->toArray();
    $sheet = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css') && ! str_contains($write['target_path'], 'editor')) $sheet .= "\n" . ($write['payload']['data'] ?? '');
    }
    $page = '<!doctype html><style>' . $sheet . '</style>'
        . '<div class="wp-block-group"' . $wrapper . '><nav class="wp-block-breadcrumbs"' . $trail . '><ol><li><a href="/">Home</a></li><li><a href="/goods/">Goods</a></li><li><span aria-current="page">Lamps</span></li></ol></nav></div>'
        . '<script>document.body.innerHTML="<pre id=measurement>"+getComputedStyle(document.querySelector("nav span")).color+"</pre>"</script>';
    $page = str_replace('"wp-block-group" class="', '"wp-block-group ', str_replace('"wp-block-breadcrumbs" class="', '"wp-block-breadcrumbs ', $page));
    $file = HeadlessChrome::tempDirectory() . '/trail-text-' . getmypid() . '.html';
    file_put_contents($file, $page);
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};
$owned = ' class="has-text-color" style="color:#0b1c10"';
$rest = 'rgb(138, 138, 138)';
$edited = 'rgb(11, 28, 16)';
foreach (array(
    'a rule for the current item' => array('.breadcrumb-item.active{color:#8a8a8a}', $edited),
    'a rule with other declarations' => array('.breadcrumb-item.active{color:#8a8a8a;font-weight:700}', $edited),
    'a rule for every item' => array('.breadcrumb-item{color:#8a8a8a}', $edited),
    'a rule for the list' => array('.breadcrumb{color:#8a8a8a}', $edited),
    // The source overrides a colour it set around the trail itself.
    'a rule inside a box imported with a colour' => array('.breadcrumb-item.active{color:#8a8a8a}', $rest, ' style="color:#c00"'),
) as $name => $case) {
    [$rules, $expected] = $case;
    foreach (array('at rest' => array('', '', $rest), 'in a block with a text colour' => array($owned, '', $expected), 'with its own text colour' => array('', $owned, $expected)) as $state => [$wrapper, $trail, $color]) {
        $actual = $measure($rules, $wrapper, $trail, $case[2] ?? '');
        if ($color !== $actual) throw new RuntimeException("Current item painted by $name, $state: expected $color, got $actual");
    }
}
echo "Breadcrumb text colour control passed\n";
