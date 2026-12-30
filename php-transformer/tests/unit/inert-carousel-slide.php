<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// A captured carousel track (#8512): the carousel script marked every slide
// but the current one `inert` and `aria-hidden`, including the clones it
// added for looping. Core carries that resting state in runtime metadata, as
// it carries `hidden`, so each slide stays a Group, not a generated layout
// shell, and still renders inert.
$html = '<main><section><div class="track">'
    . '<div class="slide slide-clone" data-index="-1" id="" aria-hidden="true" inert="" style="width: 300px;"><h3>Third</h3><p>Gamma</p></div>'
    . '<div class="slide slide-current" data-index="0" aria-hidden="false" role="group" aria-roledescription="slide" aria-label="1/3"><h3>First</h3><p>Alpha</p></div>'
    . '<div class="slide" data-index="1" aria-hidden="true" inert="" data-blocks-engine-capture-fluid-segment="desktop-2" role="group" aria-roledescription="slide" aria-label="2/3"><h3>Second</h3><p>Beta</p></div>'
    . '<div class="slide" data-index="2" aria-hidden="true" inert="" role="group" aria-roledescription="slide" aria-label="3/3"><h3>Third</h3><p>Gamma</p></div>'
    . '</div></section></main>';
$saved = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
$assert(! str_contains($saved, 'layout-shell'), 'An inert slide is not a generated layout shell');
$runtime = new Runtime();
$parsed = $runtime->parseBlocks($saved);
$assert('pass' === (new BlockValidityValidator())->validateBlocks($parsed)['status'], 'Valid blocks');

$slides = array();
$walk = static function (array $blocks) use (&$walk, &$slides): void {
    foreach ($blocks as $block) {
        if ('core/group' === ($block['blockName'] ?? null) && preg_match('/\bslide\b/', (string) ($block['attrs']['className'] ?? ''))) $slides[] = $block;
        $walk($block['innerBlocks'] ?? array());
    }
};
$walk($parsed);
$assert(4 === count($slides), 'Every slide is a Group');
foreach (array(0, 2, 3) as $index) {
    $state = $slides[$index]['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array();
    $assert('' === ($state['inert'] ?? null) && 'true' === ($state['aria-hidden'] ?? null), 'Inert slide ' . $index . ' keeps inert and aria-hidden in runtime metadata');
}
$assert(! isset($slides[1]['attrs']['metadata']['blocksEngineRuntimeAttributes']['inert']), 'The current slide gains no inert state');
$assert('slide' === ($slides[2]['attrs']['metadata']['blocksEngineRuntimeAttributes']['aria-roledescription'] ?? null), 'An inert slide keeps its slide role description');
$assert(! str_contains($saved, ' inert='), 'Saved block elements stay interactive in the editor');

$runtimeTarget = (new HtmlTransformer())->transform(
    '<div class="script-slide" inert><p>Still owned by the script.</p></div>',
    array('runtime_dom_selectors' => array('.script-slide'))
)->toArray()['serialized_blocks'];
$assert(str_contains($runtimeTarget, 'wp:custom/layout-shell'), 'A script-targeted inert slide retains its layout shell');

// Execute the shipped render filter with a minimal WordPress HTML API stand-in.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $root = null;
    public function __construct(string $html) {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
    }
    public function next_tag(): bool {
        $this->root = $this->dom->getElementsByTagName('body')->item(0)->firstElementChild;
        return null !== $this->root;
    }
    public function get_attribute(string $name): ?string { return $this->root->hasAttribute($name) ? $this->root->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->root->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->root); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['inertSlideRenderFilter'] = $callback; }
function safecss_filter_attr(string $value): string { return $value; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . $GLOBALS['inertSlideRenderFilter']($slides[2]['innerHTML'], $slides[2]));
$slide = $dom->getElementsByTagName('div')->item(0);
$assert($slide instanceof DOMElement && $slide->hasAttribute('inert') && 'true' === $slide->getAttribute('aria-hidden') && 'group' === $slide->getAttribute('role'), 'The rendered slide starts inert, hidden from assistive technology, with its role');
$assert('2/3' === $slide->getAttribute('aria-label') && 'slide' === $slide->getAttribute('aria-roledescription'), 'The rendered slide keeps its label and role description');

// A closed filter dialog rests inert too. Its script opens it and moves the
// focus to it by its tabindex, so the rendered Group carries both.
$saved = (new HtmlTransformer())->transform(
    '<main><h1>Shop</h1><div class="filters" data-hook="filters" inert role="dialog" tabindex="-1" aria-modal="false" aria-labelledby="filters-title"><h2 id="filters-title">Filters</h2><p>Size</p></div></main>'
)->toArray()['serialized_blocks'];
$assert(! str_contains($saved, 'layout-shell'), 'A closed inert dialog is not a generated layout shell');
$find = static function (array $blocks) use (&$find): ?array {
    foreach ($blocks as $block) {
        if ('core/group' === ($block['blockName'] ?? null) && str_contains((string) ($block['attrs']['className'] ?? ''), 'filters')) return $block;
        if (null !== ($found = $find($block['innerBlocks'] ?? array()))) return $found;
    }
    return null;
};
$dialog = $find($runtime->parseBlocks($saved));
$assert(null !== $dialog, 'The closed dialog is a Group');
@$dom->loadHTML('<?xml encoding="utf-8"?>' . $GLOBALS['inertSlideRenderFilter'](($dialog['innerContent'][0] ?? '') . '</div>', $dialog));
$rendered = $dom->getElementsByTagName('div')->item(0);
$state = array();
foreach (array('role', 'tabindex', 'aria-modal', 'aria-labelledby') as $name) $state[$name] = $rendered?->hasAttribute($name) ? $rendered->getAttribute($name) : null;
$assert($rendered->hasAttribute('inert') && array('role' => 'dialog', 'tabindex' => '-1', 'aria-modal' => 'false', 'aria-labelledby' => 'filters-title') === $state, 'The rendered dialog rests closed and stays focusable by script: ' . json_encode($state));
echo "Inert carousel slides and closed dialogs stay Groups with their resting state.\n";
