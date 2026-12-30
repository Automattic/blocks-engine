<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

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
    public function remove_attribute(string $name): void { $this->root->removeAttribute($name); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->root); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['controlBoxRenderFilter'] = $callback; }
function safecss_filter_attr(string $value): string { return $value; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());

// An accessible icon-only button whose only content is one aria-hidden SVG
// (a photo "enlarge" control over a product image, a quantity stepper) has
// no RichText label for core/button. Like the composed-artwork controls of
// #8885, it is a core control box around an editable core image that keeps
// the inline SVG, and publishes as the same native button. It must not
// lower to the generated authored-button contentParts companion.
// Reduced from wildemberhatco.com /shop/western-serpents-garden-variation/.
$assert = static function (bool $condition, string $message, string $markup): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n" . $markup . "\n");
        exit(1);
    }
};
$expand = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="lucide lucide-expand" aria-hidden="true"><path d="m15 15 6 6"></path><path d="M21 16v5h-5"></path><path d="M3 8V3h5"></path><path d="M9 9 3 3"></path></svg>';
$minus = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="lucide lucide-minus" aria-hidden="true"><path d="M5 12h14"></path></svg>';
$plus = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="lucide lucide-plus" aria-hidden="true"><path d="M5 12h14"></path><path d="M12 5v14"></path></svg>';
$css = '<style>.photo{position:relative}.frame{overflow:hidden;border-radius:8px}.frame img{width:100%}'
    . '.icon-btn{display:inline-flex;align-items:center;justify-content:center;cursor:pointer}.icon-btn svg{width:16px;height:16px;pointer-events:none}'
    . '.enlarge{position:absolute;right:8px;top:8px;z-index:10;width:44px;height:44px;border-radius:9999px;background:transparent}'
    . '.step{width:36px;height:36px;border-radius:6px}.step:disabled{opacity:.5}.qty{display:flex;align-items:center}</style>';
$html = $css . '<main><div class="photo"><div class="frame"><img src="/media/hat.jpg" alt="Western Serpents Garden hat" width="896" height="1024"></div>'
    . '<button class="icon-btn enlarge" type="button" aria-label="Enlarge Western Serpents Garden photo" title="Enlarge photo">' . $expand . '</button></div>'
    . '<div class="qty"><button type="button" class="icon-btn step" aria-label="Decrease quantity" disabled>' . $minus . '</button>'
    . '<span aria-label="Quantity to add">1</span>'
    . '<button type="button" class="icon-btn step" aria-label="Increase quantity">' . $plus . '</button></div></main>';

$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) $result['serialized_blocks'];
$assert(!str_contains($markup, '/authored-button'), 'bare icon-only buttons are not authored-button companions', $markup);
$assert(!str_contains($markup, '<!-- wp:custom/') && !str_contains($markup, '<!-- wp:html'), 'bare icon-only buttons use only core blocks', $markup);
$assert(3 === substr_count($markup, '"blocksEngineControlTagName":"button"'), 'each control publishes as one native button', $markup);
$assert(str_contains($markup, '"aria-label":"Enlarge Western Serpents Garden photo"') && str_contains($markup, '"title":"Enlarge photo"'), 'the accessible name and title ride the control box', $markup);
$assert(1 === preg_match('/"aria-label":"Decrease quantity"[^}]*"disabled":"disabled"|"disabled":"disabled"[^}]*"aria-label":"Decrease quantity"/', $markup), 'the disabled state rides the control box', $markup);
$assert(3 === substr_count($markup, 'blocksEngineInlineSvg'), 'each SVG is a core image that keeps its inline source for currentColor', $markup);
$assert(1 === substr_count($markup, 'alt="Western Serpents Garden hat"'), 'the product photo stays its own core image', $markup);
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'blocks are valid', $markup);

// Published, the editor's root group is the native button itself.
$roots = array();
$find = static function (array $blocks) use (&$find, &$roots): void {
    foreach ($blocks as $block) {
        if ('button' === ($block['attrs']['metadata']['blocksEngineControlTagName'] ?? null)) $roots[] = $block;
        $find($block['innerBlocks'] ?? array());
    }
};
$find($result['blocks'] ?? array());
$published = array();
foreach ($roots as $root) {
    $html = (string) $GLOBALS['controlBoxRenderFilter']('<div class="wp-block-group icon-btn"><figure class="wp-block-image"></figure></div>', $root);
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><body>' . $html . '</body></html>');
    $button = $dom->getElementsByTagName('body')->item(0)?->firstElementChild;
    if ($button instanceof DOMElement && 'button' === $button->tagName) $published[$button->getAttribute('aria-label')] = $button;
}
$enlarge = $published['Enlarge Western Serpents Garden photo'] ?? null;
$assert($enlarge instanceof DOMElement && 'button' === $enlarge->getAttribute('type') && str_contains($enlarge->getAttribute('class'), 'enlarge') && 'Enlarge photo' === $enlarge->getAttribute('title'), 'publishes the enlarge control as the native button', json_encode(array_keys($published)));
$decrease = $published['Decrease quantity'] ?? null;
$assert($decrease instanceof DOMElement && $decrease->hasAttribute('disabled') && 'button' === $decrease->getAttribute('type'), 'publishes the disabled stepper as a disabled native button', json_encode(array_keys($published)));
$assert(isset($published['Increase quantity']), 'publishes the increase stepper as a native button', json_encode(array_keys($published)));

// A card link around the control is restated on the card's own content, never
// on the control's icon: that would publish a link nested inside the button.
$play = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 5v14l12-7z"/></svg>';
$linked = (new HtmlTransformer())->transform('<style>.card{display:block;position:relative;padding:10px}.play{display:flex;width:40px;height:40px;border-radius:50%;background:red}</style>'
    . '<main><a class="card" href="/episode" aria-label="Listen"><div><span>Episode 14</span><span>72:14</span></div>'
    . '<button class="play" type="button" aria-label="Play latest episode">' . $play . '</button></a></main>')->toArray();
$markup = (string) $linked['serialized_blocks'];
$control = strstr($markup, '"aria-label":"Play latest episode"');
$assert(false !== $control && str_contains($control, 'blocksEngineInlineSvg'), 'the control inside a card link stays a core control box with its icon', $markup);
$assert(!str_contains((string) $control, '<a ') && !str_contains((string) $control, 'blocks-engine-propagated-link'), 'the card link is not nested inside the control', $markup);
$assert(1 === substr_count($markup, '<a href="/episode"'), 'the card content keeps the link', $markup);

echo "Bare icon-only button core control: 14 assertions passed\n";
