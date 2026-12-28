<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

/**
 * A device-selected capture ships one document per device in each page. Each
 * document root, and each device copy of the chrome a shared part repeats,
 * is a core/group, not a generated layout shell: the document gate
 * (`data-be-d`, the device-document key and the document-scope marker) rides
 * in the group's runtime attribute metadata. The theme renders it back on the
 * group, and the editor module restates it on the block element, so the
 * device visibility sheet, the selection script and every rule scoped to one
 * document (`:where([data-be-d="mobile"]) …`) keep matching the same element.
 * The two routes still share one header part holding both device copies.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$visibility = '[data-blocks-engine-capture-device-document]{display:none!important}'
    . 'html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}'
    . 'html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}'
    . 'html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-document="mobile"]{display:contents!important}';
$selector = "(function(){var key=/iPhone|Android.*Mobile/i.test(navigator.userAgent)?'mobile':'desktop';"
    . "document.documentElement.setAttribute('data-blocks-engine-capture-selected-document',key);})();";
$document = static fn (string $device, string $title): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">'
    . '<header class="site-header"><p class="brand">Oak Hills HOA</p></header>'
    . '<main><h1>' . ucfirst($device) . ' ' . $title . '</h1><p class="lede">' . $title . ' copy for ' . $device . '.</p></main></div>';
$page = static fn (string $title): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title>'
    . '<style data-blocks-engine-capture-device-visibility="">' . $visibility . '</style>'
    . '<script data-blocks-engine-capture-device-selection="">' . $selector . '</script>'
    . '<style>[data-blocks-engine-capture-device-document="mobile"] .lede{font-size:14px}[data-blocks-engine-capture-device-document="desktop"] .lede{font-size:18px}.site-header{padding:12px}</style>'
    . '</head><body>' . $document('desktop', $title) . $document('mobile', $title) . '</body></html>';

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

/** @return list<array{name:string,attrs:array<string,mixed>,opening:string}> Every block opening in `$markup`, with the HTML tag that follows it. */
$blocks = static function (string $markup): array {
    preg_match_all('/<!-- wp:(\S+)(?: (\{.*?\}))? (\/?)-->(<[a-z][^>]*>)?/s', $markup, $matches, PREG_SET_ORDER);
    return array_map(static fn (array $match): array => array('name' => $match[1], 'attrs' => json_decode($match[2] ?? '', true) ?: array(), 'opening' => $match[4] ?? ''), $matches);
};
$gated = static fn (array $blocks): array => array_values(array_filter($blocks, static fn (array $block): bool => str_contains(json_encode($block['attrs']), 'data-blocks-engine-capture-device-document')));

$documents = array();
foreach ($plan['pages'] as $routePage) {
    $markup = (string) $routePage['canonical_block_markup'];
    $assert(1 !== preg_match('/<!-- wp:[a-z0-9-]+\/layout-shell /', $markup), $routePage['source_path'] . ' emits no layout shell. Got: ' . substr($markup, 0, 400));
    foreach ($gated($blocks($markup)) as $block) $documents[$routePage['source_path']][] = $block;
}
$assert(array('about/index.html', 'index.html') === array_keys($documents) || array('index.html', 'about/index.html') === array_keys($documents), 'Both routes keep their device documents.');
foreach ($documents as $source => $roots) {
    $assert(2 === count($roots), $source . ' keeps one root per device document.');
    foreach ($roots as $root) {
        $runtime = $root['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array();
        $device = $runtime['data-blocks-engine-capture-device-document'] ?? '';
        $assert('group' === $root['name'], $source . ' ' . $device . ' document is a core/group.');
        $assert(array('data-be-d' => $device, 'data-blocks-engine-capture-device-document' => $device, 'data-blocks-engine-capture-document-scope' => '') === array_intersect_key($runtime, array_flip(array('data-be-d', 'data-blocks-engine-capture-device-document', 'data-blocks-engine-capture-document-scope'))), $source . ' ' . $device . ' document keeps its whole gate as runtime attributes.');
        $assert(str_contains((string) ($root['attrs']['className'] ?? ''), 'data-blocks-engine-capture-' . $device . '-document'), $source . ' ' . $device . ' document keeps its document class.');
    }
}

// Device-bundle shell sharing is unchanged: both routes render one header
// part, which repeats the chrome once per device document.
$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Both routes share one header part. Got: ' . count($headers));
$header = (string) $headers[0]['canonical_block_markup'];
$assert(1 !== preg_match('/<!-- wp:[a-z0-9-]+\/layout-shell /', $header), 'The shared header emits no layout shell. Got: ' . $header);
$copies = $gated($blocks($header));
$assert(array('desktop', 'mobile') === array_map(static fn (array $copy): string => $copy['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-be-d'] ?? '', $copies), 'The shared header keeps one gated group per device copy.');
foreach ($copies as $copy) $assert('group' === $copy['name'], 'Each header copy is a core/group.');
$assert(2 === substr_count($header, 'Oak Hills HOA'), 'Each header copy keeps its own chrome.');

// The theme renders the gate back on each group, so the element the visibility
// sheet and the selection script match is the same as before.
$bootstrap = '';
foreach ($plan['writes'] as $write) if ('functions.php' === $write['target_path']) $bootstrap = (string) $write['payload']['data'];
$assert(str_contains($bootstrap, RuntimeAttributesRuntime::source()), 'The theme ships the runtime attribute render filter.');
$assert(str_contains($bootstrap, 'data-blocks-engine-capture-document-scope') && str_contains($bootstrap, 'blocksEngineRuntimeAttributes;'), 'The editor module restates the document gate on the block element.');
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $root = null;
    public function __construct(string $html)
    {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<html><body>' . $html . '</body></html>');
    }
    public function next_tag(): bool
    {
        $this->root = $this->dom->getElementsByTagName('body')->item(0)->firstElementChild;
        return null !== $this->root;
    }
    public function get_attribute(string $name): ?string { return $this->root->hasAttribute($name) ? $this->root->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->root->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->root); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['deviceDocumentRenderFilter'] = $callback; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());
foreach (array_merge($documents['index.html'], $copies) as $root) {
    $device = $root['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-be-d'];
    $rendered = $GLOBALS['deviceDocumentRenderFilter']($root['opening'] . '</div>', array('blockName' => 'core/group', 'attrs' => $root['attrs']));
    $assert(str_contains($rendered, 'data-be-d="' . $device . '"') && str_contains($rendered, 'data-blocks-engine-capture-device-document="' . $device . '"'), 'The rendered ' . $device . ' group carries its device gate. Got: ' . $rendered);
}
$assert(str_contains($GLOBALS['deviceDocumentRenderFilter']($documents['index.html'][0]['opening'] . '</div>', array('blockName' => 'core/group', 'attrs' => $documents['index.html'][0]['attrs'])), 'data-blocks-engine-capture-document-scope'), 'A page document keeps its document-scope marker.');

// Rules scoped to one document still name the gate the groups render.
$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
$assert(str_contains($css, '[data-blocks-engine-capture-device-document="mobile"]'), 'The device visibility sheet still gates the documents.');
foreach ($plan['pages'] as $routePage) {
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><body>' . DeviceGateRender::markup((string) $routePage['canonical_block_markup']) . '</body></html>');
    $cascade = new StaticCssCascade($dom, $css);
    $sizes = array();
    foreach ((new DOMXPath($dom))->query('//p[contains(concat(" ", @class, " "), " lede ")]') as $lede) {
        $sizes[] = $cascade->resolve($lede, array('font-size'), array())['font-size'] ?? '';
    }
    $assert(array('18px', '14px') === $sizes, $routePage['source_path'] . ' rules scoped to one device document reach that document only: the groups carry the gate. Got: ' . json_encode($sizes));
}

// Some captures mark a whole document only by its scope and class. The phone
// document can carry icon references as custom properties; one that a rule
// reads needs its element, so that document stays a shell.
$scoped = static fn (string $rule): string => (string) (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
    '<html><head><style>.data-blocks-engine-capture-mobile-document{display:none}' . $rule . '</style></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope=""><h1>Contact</h1><p>Desktop</p></div>'
    . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="" style="--icon:url(&quot;#mail&quot;)"><h1>Contact</h1><p>Phone</p></div></body></html>',
)))->toWordPressSitePlanView()['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
$unread = $blocks($scoped(''));
$assert(2 === count(array_filter($unread, static fn (array $block): bool => 'group' === $block['name'] && array('data-blocks-engine-capture-document-scope' => '') === ($block['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null))), 'Documents marked only by their scope are core/groups.');
$assert(str_contains($scoped('h1{mask:var(--icon)}'), 'layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"data-blocks-engine-capture-mobile-document'), 'A document whose custom property a rule reads keeps it.');

echo "device-document-core-groups: ok\n";
