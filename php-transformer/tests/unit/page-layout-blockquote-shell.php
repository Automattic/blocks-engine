<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Hand-written pages wrap the whole body in a blockquote only to indent it.
// The layout-table header at its top is the same on every page. The wrapper
// is not a quotation: the header becomes the shared header part, the page
// sections stay editable blocks, and the indent survives as spacing. A real
// quotation inside the page stays core/quote.
$header = '<table width="600" align="center"><tr><td><a href="index.html">Home</a> <a href="a.html">A</a> <a href="b.html">B</a></td></tr><tr><td><hr></td></tr></table>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title></head><body><blockquote>' . $header
    . '<table width="600" align="center"><tr><td><h1>' . $title . '</h1>' . $body . '</td></tr></table></blockquote></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', '<p>Welcome text.</p>'),
    'a.html' => $page('Page A', '<p>Body text of page A.</p><blockquote><p>Quoted words.</p></blockquote>'),
    'b.html' => $page('Page B', '<p>Body text of page B.</p>'),
)))->toArray();
$plan = (new WordPressSitePlan())->fromResult($result);

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers) && str_contains($headers[0]['canonical_block_markup'], 'href="/a"'), 'The repeated header table must become the header part.');
$shell = '"slug":"' . $headers[0]['slug'] . '"';
foreach ($plan['templates'] as $template) {
    $markup = $template['canonical_block_markup'];
    if (!str_contains($markup, 'wp:post-content')) continue;
    $assert(str_contains($markup, $shell), "Template {$template['slug']} must place the header part: $markup");
}
$css = json_encode($plan, JSON_UNESCAPED_SLASHES);
$assert(1 === preg_match('/margin-left:40px/', (string) $css), 'The blockquote indent must survive as spacing.');
foreach ($plan['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    $assert(!str_contains($markup, 'href="/a"'), "Page {$page['slug']} must not copy the header: $markup");
    $assert(str_contains($markup, '<!-- wp:heading'), "Page {$page['slug']} must keep its sections as blocks: $markup");
    $quotes = substr_count($markup, '<!-- wp:quote');
    $assert(('a' === $page['slug'] ? 1 : 0) === $quotes, "Page {$page['slug']} must only keep its real quotation as core/quote: $markup");
    if ('a' === $page['slug']) $assert(1 === preg_match('/<!-- wp:quote[^>]*-->\s*<blockquote[^>]*>\s*<!-- wp:paragraph -->\s*<p>Quoted words\.<\/p>/', $markup), "The real quotation must keep its paragraph: $markup");
}

// Not every page wraps the header in the blockquote: some start with the bare
// header table, some have no header at all, and none has a heading to mark
// where the content starts. The header still renders from the templates of
// every page that has it, and leaves page content.
$header = '<table width="600" align="center"><tr><td><a href="/index.html">Home</a> <a href="/a.html">A</a> <a href="/b.html">B</a> <a href="/c.html">C</a></td></tr></table>';
$content = static fn(string $text): string => '<table width="600" align="center"><tr><td><p><b>' . $text . '</b></p><p>Body text of ' . $text . '.</p></td></tr></table>';
$document = static fn(string $body): string => '<html><head><title>Site</title></head><body>' . $body . '</body></html>';
$withHeader = array('index.html', 'a.html', 'b.html', 'c.html', 'd.html');
$plan = (new WordPressSitePlan())->fromResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $document('<blockquote>' . $header . $content('home') . '<form action="/search"><input name="q"></form></blockquote>'),
    'a.html' => $document('<blockquote>' . $header . $content('page a') . '</blockquote>'),
    'b.html' => $document('<blockquote>' . $header . $content('page b') . '</blockquote>'),
    'c.html' => $document($header . $content('page c')),
    'd.html' => $document($header . $content('page d')),
    'e.html' => $document('<blockquote><p><img src="one.jpg" width="72" height="72"></p>' . $content('page e') . '</blockquote>'),
    'f.html' => $document('<blockquote><p><img src="one.jpg" width="72" height="72"></p>' . $content('page f') . '</blockquote>'),
)))->toArray());
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers) && str_contains($headers[0]['canonical_block_markup'], 'href="/a"'), 'The repeated header table must become one header part.');
$templates = ThemeTemplates::rendered($plan);
foreach ($plan['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    $assert(!str_contains($markup, 'href="/a"') && !str_contains($markup, 'wp:template-part') && !str_contains($markup, 'wp:quote'), "Page {$page['source_path']} must keep only its own content: $markup");
    $assert(str_contains($markup, 'Body text of'), "Page {$page['source_path']} must keep its content: $markup");
    $slug = TemplateSlugs::forPage($page);
    $template = $templates[$slug] ?? $templates[$page['entrypoint'] ? 'front-page' : 'page'] ?? $templates['page'];
    $assert(in_array($page['source_path'], $withHeader, true) === str_contains($template, '"slug":"' . $headers[0]['slug'] . '"'), "The template of {$page['source_path']} must place the header only when the page has it: $template");
}
fwrite(STDOUT, "Page layout blockquote shell tests passed\n");
