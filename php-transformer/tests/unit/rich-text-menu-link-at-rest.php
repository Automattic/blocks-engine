<?php
declare(strict_types=1);

/**
 * A store mega menu nests a third level, so its panel lowers to lists whose
 * links are rich text. The source marks the served page's link `activePage`;
 * saved at rest, that link is current only on its own route, and every route
 * shares one header.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationAnchorRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static function (string $served): string {
    $link = static fn (string $class, string $href, string $label): string => '<a class="' . $class . ($href === $served || ('/' !== $href && str_ends_with($class, 'has-subMenu') && str_starts_with($served, $href)) ? ' activePage' : '') . '" href="' . $href . '">' . $label . '</a>';
    $child = static fn (string $href, string $label): string => '<li class="childList-item">' . $link('childList-action', $href, $label) . '</li>';
    $sub = static fn (string $href, string $label, string $children = ''): string => '<li class="subMenu-item">' . $link('subMenu-action', $href, $label) . $children . '</li>';
    return '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body><header><a class="logo" href="/">Logo</a><nav class="navPages"><div class="quickSearch"><form action="/search.php"><label for="q">Search</label><input id="q" name="search_query"><input type="submit" value="Go"></form></div><ul class="navPages-list">'
        . '<li class="navPages-item">' . $link('navPages-action', '/', 'Home') . '</li>'
        . '<li class="navPages-item">' . $link('navPages-action has-subMenu', '/shop/', 'Shop') . '<div class="subMenu"><ul class="subMenu-list">'
        . $sub('/shop/servers/', 'Servers', '<ul class="childList">' . $child('/shop/servers/rack/', 'Rack') . $child('/shop/servers/tower/', 'Tower') . '</ul>')
        . $sub('/shop/storage/', 'Storage') . $sub('/shop/laptops/', 'Laptops') . '</ul></div></li>'
        . '<li class="navPages-item">' . $link('navPages-action', '/contact/', 'Contact') . '</li></ul></nav></header>'
        . '<main><h1>' . $served . '</h1></main><footer><p>© Store</p></footer></body></html>';
};
$files = array( 'site.css' => '.navPages-list{display:flex}.subMenu{display:none}.navPages-item:hover .subMenu{display:block}.subMenu-action{color:#123}.activePage{color:#c00}' );
foreach (array( '/', '/contact/', '/shop/storage/', '/shop/laptops/' ) as $route) $files[ltrim($route, '/') . 'index.html'] = $page($route);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray());

$header = array_column($plan['template_parts'], null, 'slug')['header'] ?? null;
if (null === $header) throw new RuntimeException('Every route shares one header part.');
if (array() !== ($header['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('No route keeps its own header: ' . json_encode($header['placement']['excluded_template_slugs']));
$markup = $header['canonical_block_markup'];
if (preg_match('/\sclass="[^"]*\bactivePage\b/', $markup)) throw new RuntimeException('The shared header saves every link at rest.');

// On its own route each link, in a list item or a paragraph, is current again.
final class WP_HTML_Tag_Processor
{
    private DOMDocument $document; private array $nodes; private int $position = -1;
    public function __construct(string $html) { $this->document = new DOMDocument(); @$this->document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>'); $this->nodes = iterator_to_array($this->document->getElementsByTagName('body')->item(0)->getElementsByTagName('*')); }
    public function next_tag(): bool { return isset($this->nodes[++$this->position]); }
    public function get_tag(): string { return strtoupper($this->nodes[$this->position]->tagName); }
    public function get_attribute(string $name): ?string { return $this->nodes[$this->position]->hasAttribute($name) ? $this->nodes[$this->position]->getAttribute($name) : null; }
    public function set_attribute(string $name, string $value): void { $this->nodes[$this->position]->setAttribute($name, $value); }
    public function remove_attribute(string $name): void { $this->nodes[$this->position]->removeAttribute($name); }
    public function get_updated_html(): string { $html = ''; foreach ($this->document->getElementsByTagName('body')->item(0)->childNodes as $node) $html .= $this->document->saveHTML($node); return $html; }
}
function add_filter(string $name, callable $callback): void { $GLOBALS['render_block'] = $callback; }
function get_queried_object_id(): int { return 1; }
function is_front_page(): bool { return false; }
function get_post_type(int $id): string { return 'page'; }
function get_page_uri(int $id): string { return $GLOBALS['served']; }
function safecss_filter_attr(string $value): string { return $value; }
eval(\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy::source() . NavigationAnchorRuntime::retainedLabelSource());
foreach (array('shop/laptops' => 'Laptops', 'contact' => 'Contact') as $served => $label) {
    $GLOBALS['served'] = $served; $current = array();
    preg_match_all('~<!-- wp:(paragraph|list-item)\b[^>]*?-->(.*?)<!-- /wp:\1 -->~s', $markup, $blocks, PREG_SET_ORDER);
    foreach ($blocks as [, $name, $content]) {
        preg_match_all('/<a\b[^>]*>([^<]*)/', ($GLOBALS['render_block'])($content, array('blockName' => 'core/' . $name, 'attrs' => array())), $links, PREG_SET_ORDER);
        foreach ($links as [$link, $text]) if (preg_match('/\sclass="[^"]*\bactivePage\b/', $link)) $current[] = $text;
    }
    if (array($label) !== $current) throw new RuntimeException("Only {$label} is current on /{$served}/: " . json_encode($current));
}

echo "rich-text-menu-link-at-rest: passed\n";
