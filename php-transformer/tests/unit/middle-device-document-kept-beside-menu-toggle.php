<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A capture with three device documents (desktop, a middle width band, and
// mobile). The middle copy shows a link-list menu; the mobile copy has only an
// empty "Open menu" toggle. The middle root is a document boundary like the
// desktop and mobile roots, so the toggle cannot adopt the hidden middle
// document as its menu panel and every copy is kept on a front page and a
// plain page.
$document = static function (string $title): string {
    $copy = static fn(string $device, string $header): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="">' . $header . '<main><h1>' . $title . '</h1><p>' . $title . ' text.</p></main></div>';
    return '<!doctype html><html><head><link rel="stylesheet" href="/gate.css"></head><body>'
        . $copy('desktop', '')
        . $copy('middle', '<header><nav aria-label="Main navigation"><ul><li><a href="/blog/">Blog</a></li><li><a href="/#newsletter">Newsletter</a></li></ul></nav></header>')
        . $copy('mobile', '<header><nav aria-label="Main navigation"><div role="button" tabindex="0" aria-label="Open menu"></div></nav></header>')
        . '</body></html>';
};
$files = array(
    'gate.css' => '.data-blocks-engine-capture-mobile-document{display:none!important}.data-blocks-engine-capture-middle-document{display:none!important}'
        . '@media(min-width:576px) and (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-middle-document{display:contents!important}}'
        . '@media(max-width:575px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}',
    'index.html' => $document('Home'),
    'about/index.html' => $document('About'),
);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$pages = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
foreach (array('index.html', 'about/index.html') as $path) {
    $markup = (string) ($pages[$path] ?? '');
    foreach (array('desktop', 'middle', 'mobile') as $device) {
        if (!str_contains($markup, 'class="wp-block-group data-blocks-engine-capture-' . $device . '-document"')) throw new RuntimeException("{$path} keeps its {$device} document: {$markup}");
    }
    $middle = substr($markup, (int) strpos($markup, 'class="wp-block-group data-blocks-engine-capture-middle-document"'));
    $middle = substr($middle, 0, (int) strpos($middle, 'class="wp-block-group data-blocks-engine-capture-mobile-document"'));
    $title = 'index.html' === $path ? 'Home' : 'About';
    if (!str_contains($middle, '>' . $title . '</h1>') || !str_contains($middle, '"slug":"header"')) throw new RuntimeException("{$path} keeps the middle document's content and header: {$middle}");
}
// The middle menu stays a plain link list; it does not become the mobile toggle's drawer.
$header = (string) (array_column($plan['template_parts'], 'canonical_block_markup', 'area')['header'] ?? '');
if (!str_contains($header, '"overlayMenu":"never"')) throw new RuntimeException("The middle header keeps its inline menu: {$header}");

fwrite(STDOUT, "Middle device document kept beside a mobile menu toggle.\n");
