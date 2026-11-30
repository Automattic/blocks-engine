<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ImageMapRuntime;

// A client-side image map (`<img usemap>` plus a `<map>` of `<area>` links)
// is navigation. core/image saves no usemap and has no place for the map, so
// the map rides in image metadata, its area links are rewritten to routes like
// other links, and the theme runtime restores both at render. An image left
// in raw markup takes its map along in the same markup.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = static function (string $body): array {
    $page = static fn (string $title, string $content): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $content . '</body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Home', $body),
        'page-a.html' => $page('A', '<p>A</p>'),
        'page-b.html' => $page('B', '<p>B</p>'),
        'nav.jpg' => 'jpeg',
    )))->toWordPressSitePlanView()['wordpress_site_plan'];
};
$imageMap = static function (array $plan): ?array {
    foreach ($plan['pages'] as $page) {
        if ('index.html' !== $page['source_path']) continue;
        if (!preg_match('/<!-- wp:image (\{.*?\}) -->(.*?)<!-- \/wp:image -->/s', $page['canonical_block_markup'], $image)) return null;
        return array(json_decode($image[1], true, 512, JSON_THROW_ON_ERROR), $image[2]);
    }
    return null;
};
$areas = '<area shape="rect" coords="0,0,50,20" href="page-a.html" alt="A"><area shape="rect" coords="50,0,100,20" href="/page-b.html" alt="B" target="_top"><area shape="default" nohref alt="">';
$image = '<div><img src="nav.jpg" width="100" height="20" alt="Menu" usemap="#Menu"></div>';

// The map is often a far sibling of its image, after other content.
$sibling = $plan('<p>Menu</p>' . $image . '<table><tr><td>One</td><td>Two</td></tr></table><p>After</p><map name="Menu">' . $areas . '</map>');
[$attrs, $saved] = $imageMap($sibling) ?? array(array(), '');
$map = $attrs['metadata']['blocksEngineImageMap'] ?? null;
$assert(is_array($map) && 'Menu' === $map['name'] && 3 === count($map['areas']), 'a usemap image keeps its sibling map in metadata: ' . json_encode($attrs));
$assert(array('/page-a', '/page-b') === array_column($map['areas'], 'href'), 'area links are rewritten to WordPress routes like other links: ' . json_encode($map['areas']));
$assert(array('shape' => 'default', 'alt' => '') === $map['areas'][2], 'an area without href stays a dead region: ' . json_encode($map['areas'][2]));
$assert(preg_match('/<img\b[^>]*\bsrc="([^"]*)"/', $saved, $src) && $src[1] === $map['src'], 'the map is keyed to the src the image saves: ' . $saved);
$assert(!str_contains($saved, 'usemap') && !str_contains($saved, '<map'), 'saved core/image markup stays canonical: ' . $saved);

$inside = $imageMap($plan('<p>Menu</p><div><img src="nav.jpg" width="100" height="20" usemap="#Menu"><map name="Menu">' . $areas . '</map></div>'));
$assert(3 === count($inside[0]['metadata']['blocksEngineImageMap']['areas'] ?? array()), 'a map beside its image is kept too');
// A hash-name reference matches case-sensitively, as browsers resolve it.
$mismatch = $imageMap($plan('<p>Menu</p><div><img src="nav.jpg" usemap="#menu"></div><map name="Menu">' . $areas . '</map>'));
$assert(!isset($mismatch[0]['metadata']['blocksEngineImageMap']), 'a map whose name differs in case is not the one the browser uses');
// An image kept in raw markup keeps its usemap, so its map follows it into the
// same core/html block, after the element, with area links rewritten.
$rawPage = static function (array $plan, string $path = 'index.html'): string {
    foreach ($plan['pages'] as $page) if ($path === $page['source_path']) return $page['canonical_block_markup'];
    return '';
};
$table = '<table><tr><th>Menu</th><th>More</th></tr><tr><td><img src="nav.jpg" width="100" height="20" usemap="#Menu"></td><td><table><tr><td>a</td><td>b</td></tr></table></td></tr></table>';
$raw = $rawPage($plan($table . '<p>After</p><map name="Menu">' . $areas . '</map>'));
$assert(1 === preg_match('/<!-- wp:html -->(.*?)<!-- \/wp:html -->/s', $raw, $html) && str_contains($html[1], 'usemap="#Menu"'), 'the table stays raw markup with its usemap image: ' . $raw);
$assert(str_ends_with($html[1], '</table><map name="Menu"><area shape="rect" coords="0,0,50,20" href="/page-a" alt="A"><area shape="rect" coords="50,0,100,20" href="/page-b" alt="B" target="_top"><area shape="default" nohref alt=""></map>'), 'the map follows the raw table, with route links: ' . $html[1]);
$assert(1 === substr_count($raw, '<map'), 'the map is emitted once: ' . $raw);
$held = $rawPage($plan(str_replace('usemap="#Menu">', 'usemap="#Menu"><map name="Menu">' . $areas . '</map>', $table)));
$assert(1 === substr_count($held, '<map'), 'a map the raw markup already holds is not repeated: ' . $held);
// A raw header shared by every page becomes a template part; its map goes with it.
$header = '<header>' . $table . '<map name="Menu">' . $areas . '</map></header>';
$shared = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><title>Home</title></head><body>' . $header . '<main><h1>Home</h1><p>Welcome</p></main></body></html>',
    'page-a.html' => '<!doctype html><html><head><title>A</title></head><body>' . $header . '<main><h1>A</h1><p>Alpha</p></main></body></html>',
    'page-b.html' => '<!doctype html><html><head><title>B</title></head><body>' . $header . '<main><h1>B</h1><p>Beta</p></main></body></html>',
    'nav.jpg' => 'jpeg',
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$headerPart = '';
foreach ($shared['writes'] as $write) if ('parts/header.html' === ($write['target_path'] ?? '')) $headerPart = (string) ($write['payload']['data'] ?? '');
$assert(str_contains($headerPart, 'usemap="#Menu"') && str_contains($headerPart, '</table><map name="Menu"><area shape="rect" coords="0,0,50,20" href="/page-a"'), 'the header part carries the map its image uses: ' . $headerPart);

// A map the image carries is not reported as an unsupported element; one no image uses still is.
$fallbackTags = static fn (string $usemap): array => array_column((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><p>Menu</p><div><img src="nav.jpg" usemap="' . $usemap . '"></div><map name="Menu">' . $areas . '</map></body></html>')))->toArray()['fallbacks'], 'tag');
$assert(!in_array('map', $fallbackTags('#Menu'), true), 'a carried map is not reported as unsupported');
$assert(in_array('map', $fallbackTags('#menu'), true), 'an unused map keeps its unsupported-element report');

$bootstrap = '';
foreach ($sibling['writes'] as $write) if ('functions.php' === ($write['target_path'] ?? '')) $bootstrap = (string) ($write['payload']['data'] ?? '');
$assert(str_contains($bootstrap, ImageMapRuntime::source()), 'a plan whose markup carries an image map installs its renderer');

// Minimal HTML API stand-in: execute the shipped render filter.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $tag = null;
    public function __construct(string $html) {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
    }
    public function next_tag(string $name): bool {
        $this->tag = $this->dom->getElementsByTagName(strtolower($name))->item(0);
        return null !== $this->tag;
    }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->tag->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html(): string {
        $html = '';
        foreach ($this->dom->getElementsByTagName('body')->item(0)->childNodes as $node) $html .= $this->dom->saveHTML($node);
        return $html;
    }
}
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
function esc_url(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['imageMapFilter'] = $callback; }
eval(ImageMapRuntime::source());

$rendered = $GLOBALS['imageMapFilter']($saved, array('blockName' => 'core/image', 'attrs' => $attrs));
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $rendered . '</body></html>');
$img = $dom->getElementsByTagName('img')->item(0);
$renderedMap = $dom->getElementsByTagName('map')->item(0);
$assert($img instanceof DOMElement && '#Menu' === $img->getAttribute('usemap'), 'the rendered image names its map: ' . $rendered);
$assert($renderedMap instanceof DOMElement && 'Menu' === $renderedMap->getAttribute('name') && $renderedMap->previousSibling === $img, 'the map renders right after its image: ' . $rendered);
$assert(array('/page-a', '/page-b', '') === array_map(static fn (DOMElement $area): string => $area->getAttribute('href'), iterator_to_array($renderedMap->getElementsByTagName('area'))), 'each area renders with its route link: ' . $rendered);
$assert('_top' === $renderedMap->getElementsByTagName('area')->item(1)->getAttribute('target'), 'area attributes render: ' . $rendered);
$replaced = str_replace('src="' . $map['src'] . '"', 'src="other.jpg"', $saved);
$assert($replaced === $GLOBALS['imageMapFilter']($replaced, array('blockName' => 'core/image', 'attrs' => $attrs)), 'a replaced image no longer draws the source map');

echo "image-map-links: ok\n";
