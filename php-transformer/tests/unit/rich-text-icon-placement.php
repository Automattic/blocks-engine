<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An inline SVG inside a link becomes a RichText image, which no `svg` tag
// selector matches. Where such a rule put the icon has to travel with it.
$cases = array(
    'spacing' => array('svg{margin-right:12px}', array('{margin-right:12px}')),
    'offset' => array('svg{position:relative;top:4px}', array('{position:relative;top:4px}')),
    'transform' => array('svg{transform:rotate(90deg)}', array('{transform:rotate(90deg)}')),
    'per width' => array('svg{margin-right:12px}@media(max-width:600px){svg{margin-right:4px}}', array('{margin-right:12px}', '@media(max-width:600px){img%s{margin-right:4px}}')),
    'centred in its own box' => array(
        '.text{display:none}.bar{display:flex;height:57px}.bar a{position:relative;display:flex;flex-direction:column;flex-grow:1;padding:5px 0;background:#fff}.icon{position:relative;flex-grow:1;flex-basis:21px}.icon svg{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%)}',
        array('{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%)}'),
        '<div class="bar"><a href="/a"><div class="icon"><svg width="20" height="12" viewBox="0 0 20 12"><path d="M0 0h20v12z"/></svg></div><div class="text">Call</div></a><a href="/b">B</a></div>',
    ),
);
$link = '<p>Read <a href="/a"><span class="icon"><svg width="20" height="12" viewBox="0 0 20 12"><path d="M0 0h20v12z"/></svg></span>Call us</a></p>';
foreach ( $cases as $name => $case ) {
    [$css, $expected] = $case;
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . ($case[2] ?? $link) . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $sheet = implode("\n", array_column($plan['assets'], 'content'));
    preg_match('/<img[^>]*class="[^"]*(be-inline-geometry-[0-9a-f]+)/', $plan['pages'][0]['canonical_block_markup'], $carrier);
    foreach ( $expected as $rule ) {
        $class = '.' . ($carrier[1] ?? 'none');
        $rule = str_contains($rule, '%s') ? sprintf($rule, $class) : 'img' . (str_starts_with($rule, '{margin') ? $class : ":where({$class})") . $rule;
        if ( ! str_contains($sheet, $rule) ) {
            preg_match_all('/[^}]*' . ($carrier[1] ?? 'none') . '[^}]*\}/', $sheet, $found);
            throw new RuntimeException($name . ': missing ' . $rule . ' in ' . implode("\n", $found[0]));
        }
    }
}
echo "Rich text icon placement passed\n";
