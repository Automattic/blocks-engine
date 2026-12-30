<?php
declare(strict_types=1);

/**
 * Each device document holds a page's header, content and footer in one
 * positioned wrapper, and a
 * "back to top" link sits at its bottom edge. The header and footer become
 * template parts, so the wrapper left in the content ends where the footer
 * starts. The template root is as tall as the source wrapper was: it becomes
 * the containing block, and the link stays at the end of the page.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WholePageWrappers;

$compile = static function (string $extraCss, string $beside = '', string $control = 'to-top docked'): array {
    $css = '<style>.site{position:relative;min-height:95vh}.to-top{position:fixed;right:20px;bottom:0;height:48px}.to-top.docked{position:absolute}.site-foot{position:relative;background:#123;color:#fff;padding:24px}.chat{position:fixed;right:0;bottom:80px}'
        . '@media (max-width:600px){.data-blocks-engine-capture-desktop-document{display:none!important}}@media (min-width:600.02px){.data-blocks-engine-capture-mobile-document{display:none!important}}' . $extraCss . '</style>';
    $site = static fn(string $title, string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope=""><div class="site"><header class="site-head ' . $device . '-head"><a href="/">Acme</a><nav><a href="/about/">About</a><a href="/news/">News</a></nav></header>'
        . '<div class="' . ('News' === $title ? 'to-top docked' : $control) . '"><p>Back to top</p></div><main><h1>' . $title . '</h1><p>Body of ' . $title . ' on ' . $device . '.</p></main>'
        . '<footer class="site-foot ' . $device . '-foot"><p>Acme Co, 1 Main St</p><a href="/about/">About us</a></footer></div>' . $beside . '</div>';
    $page = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title>' . $css . '</head><body>' . $site($title, 'desktop') . $site($title, 'mobile') . '</body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Home'),
        'about/index.html' => $page('About'),
        'news/index.html' => $page('News'),
    )))->toArray()['source_reports']['wordpress_site_plan'];
};

// One page is captured with the control docked.
// name => [extra CSS, markup beside the wrapper, wrapper hands its role over, classes of the control]
$cases = array(
    'relative wrapper' => array('', '', true),
    'fixed widget beside the wrapper' => array('', '<div class="chat"><p>Chat</p></div>', true),
    'important utility' => array('.site{position:relative!important}', '', true),
    'device document without a box' => array('@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:contents}}', '', true),
    'boxless wrapper' => array('@media (max-width:600px){.site{display:contents}}', '', false),
    'form control states' => array('.btn:not(:disabled):not(.disabled){cursor:pointer}.btn:disabled{opacity:.65}:where(.tile > img:hover){transform:scale(1.1)}.field:-moz-focusring{opacity:1}', '', true),
    'control a script docks at the end' => array('', '', true, 'to-top'),
    'fixed control that never docks' => array('.other.docked{position:absolute}.to-top.docked{position:fixed}', '', false, 'to-top still'),
    'nothing placed by the wrapper' => array('.to-top.docked{position:static}', '', false),
    'nearer positioned ancestor' => array('.to-top{position:static}.to-top.docked{position:static}.to-top p{position:absolute;bottom:0}.to-top.docked{position:relative}', '', false),
    'wrapper positioned at some widths' => array('@media (min-width:600px){.site{position:static}}', '', false),
    'stacked wrapper' => array('.site{z-index:1}', '', false),
    'clipping wrapper' => array('.site{overflow:hidden}', '', false),
    'narrow wrapper' => array('.site{max-width:900px}', '', false),
    'content beside the wrapper' => array('', '<div class="note"><p>After the page</p></div>', false),
    'absolute element beside the wrapper' => array('.badge{position:absolute;bottom:0}', '<div class="badge"><p>Badge</p></div>', false),
);
foreach ($cases as $name => $case) {
    [$extraCss, $beside, $expected] = $case;
    $plan = $compile($extraCss, $beside, $case[3] ?? 'to-top docked');
    $functions = (string) (array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '');
    foreach ($plan['pages'] as $page) {
        $markup = $page['canonical_block_markup'];
        if ($expected && str_contains($markup, '<footer')) throw new RuntimeException($name . ': the footer leaves ' . $page['source_path'] . '.');
        $marked = substr_count($markup, WholePageWrappers::MARKER);
        // Once in the block comment and once in the saved class, per device.
        if (($expected ? 4 : 0) !== $marked) throw new RuntimeException($name . ': ' . $page['source_path'] . ' names the marker ' . $marked . ' times: ' . $markup);
    }
    if ($expected !== str_contains($functions, WholePageWrappers::MARKER)) throw new RuntimeException($name . ': the theme ships the rule only for a marked wrapper.');
}
echo "whole-page-wrapper-containing-block: ok\n";
