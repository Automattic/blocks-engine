<?php
declare(strict_types=1);

// A heading written as <h2><p>Title</p></h2> must stay one heading even when
// a site-wide stage parses and reserializes the page before conversion. The
// route-state pass does that for pages whose menu marks the current page, and
// a plain libxml round trip split the heading there, so the heading lost its
// level and the class that defines its custom properties.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };

$heading = '<h2 class="role-title"><p style="text-align:center"><span style="font-weight:var(--role-weight)">Check out</span></p></h2>';

// The parser keeps the browser's tree: the paragraph stays in the heading.
$document = HtmlSerialization::parseFragment('<main>' . $heading . '<p>Body.</p></main>');
$roundTrip = (string) HtmlSerialization::documentHtml($document);
$assert(str_contains($roundTrip, '<h2 class="role-title"><p style="text-align:center">'), 'a parse and reserialize keeps the paragraph inside the heading');
$assert(!str_contains($roundTrip, 'data-blocks-engine-heading-paragraph'), 'the parser leaves no marker behind');

// Each page's menu paints the current page's link, so the route-state pass
// reserializes every page before conversion.
$page = static function (string $current) use ($heading): string {
    $nav = '';
    foreach (array('/' => 'Home', '/about/' => 'About', '/contact/' => 'Contact') as $href => $label) {
        $nav .= '<a href="' . $href . '"><span style="color:' . ($href === $current ? '#c00' : '#333') . '">' . $label . '</span></a>';
    }
    return '<!doctype html><html><head><style>.role-title{--role-weight:700}</style></head><body><header><nav>' . $nav . '</nav></header><main>' . $heading . '<p>Body.</p></main></body></html>';
};
$files = array('index.html' => $page('/'), 'about/index.html' => $page('/about/'), 'contact/index.html' => $page('/contact/'));
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$pages = array_column((new WordPressSitePlan())->fromCompilerResult($result)['pages'], null, 'source_path');
foreach (array_keys($files) as $path) {
    $markup = (string) ($pages[$path]['canonical_block_markup'] ?? '');
    $assert(1 === preg_match('/<!-- wp:heading \{[^}]*"className":"role-title"[^}]*"level":2[^>]*-->\s*<h2 class="[^"]*has-text-align-center[^"]*role-title[^"]*"[^>]*>Check out<\/h2>/', $markup), $path . ' keeps one level-2 heading with its role class, alignment and text');
    $assert(!str_contains($markup, '<h2 class="wp-block-heading role-title blocks-engine-empty-source-paragraph"></h2>'), $path . ' has no empty heading');
}

echo "heading paragraph reserialized page: ok\n";
