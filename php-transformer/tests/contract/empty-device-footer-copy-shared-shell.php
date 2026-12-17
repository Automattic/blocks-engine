<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// Every route serves a desktop and a mobile document. The footer content (a
// list of topic links) only shows on mobile; the desktop footer is empty.
// Some routes captured the desktop footer as a bare `<footer></footer>`,
// others kept its empty wrapper frame. Neither desktop copy renders any
// content, so every route shares one footer part.
$css = '.site-footer{padding:16px}.footer-outer{margin:0 auto}.data-blocks-engine-capture-mobile-document{display:none!important}@media(max-width:767px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}';
$header = static fn(string $suffix): string => '<header id="masthead' . $suffix . '" class="site-header"><p class="site-name"><a href="/">Example Notes</a></p></header>';
$topics = static function (): string {
    $items = '';
    foreach (array('alpha' => 'Alpha', 'beta' => 'Beta', 'gamma' => 'Gamma', 'delta' => 'Delta') as $slug => $label) $items .= '<li><a href="/topics/' . $slug . '/">' . $label . '</a> <span>(2)</span></li>';
    return '<ul>' . $items . '</ul>';
};
$desktopFooter = static fn(bool $frame): string => $frame
    ? '<footer><div class="footer-outer"><div class="footer-inner"><div class="foot section" id="footer-1"></div><div class="foot section" id="footer-2"></div></div></div></footer>'
    : '<footer></footer>';
$mobileFooter = static fn(bool $frame): string => '<footer><div class="footer-outer footer-inner"><div class="foot section" id="footer-1' . ($frame ? '--data-blocks-engine-capture-mobile" data-blocks-engine-capture-responsive-fragment="footer-1' : '') . '"><div class="widget topics"><h2>Topics</h2>' . $topics() . '</div></div></div></footer>';
$document = static fn(string $class, string $suffix, string $title, string $footer): string => '<div class="' . $class . '" data-blocks-engine-capture-document-scope="">' . $header($suffix) . '<main id="main' . $suffix . '"><h1>' . $title . '</h1><p>' . $title . ' body copy.</p></main>' . $footer . '</div>';
$routes = array(
    'index.html' => array('Home', true),
    'notes/first-note.html' => array('First note', false),
    'notes/second-note.html' => array('Second note', false),
    'notes/third-note.html' => array('Third note', false),
    'notes/fourth-note.html' => array('Fourth note', true),
    'about.html' => array('About', true),
);
$files = array('site.css' => $css);
foreach ($routes as $path => [$title, $frame]) {
    $files[$path] = '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>'
        . $document('data-blocks-engine-capture-desktop-document', '', $title, $desktopFooter($frame))
        . $document('data-blocks-engine-capture-mobile-document mobile', '--data-blocks-engine-capture-mobile', $title, $mobileFooter($frame))
        . '</body></html>';
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

foreach ($plan['diagnostics'] as $diagnostic) {
    if ('wordpress_site_plan_shell_extracted' === ($diagnostic['code'] ?? null) && 'footer' === ($diagnostic['area'] ?? null)) {
        $assert(array() === ($diagnostic['exclusions'] ?? array()), 'Every route joins the footer cluster: ' . json_encode($diagnostic['exclusions'] ?? null));
    }
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains((string) $page['canonical_block_markup'], '"tagName":"footer"'), "{$page['source_path']}: the footer leaves page content.");
}
$parts = array_column($plan['template_parts'], null, 'slug');
$footers = array_keys(array_filter($parts, static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
$assert(1 === count($footers), 'One footer part serves every route: ' . json_encode($footers));
$assert(str_contains((string) $parts[$footers[0]]['canonical_block_markup'], 'Gamma'), 'The footer part keeps the topic links.');

echo "empty-device-footer-copy-shared-shell: ok\n";
