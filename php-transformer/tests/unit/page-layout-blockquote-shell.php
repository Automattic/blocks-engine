<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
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
fwrite(STDOUT, "Page layout blockquote shell tests passed\n");
