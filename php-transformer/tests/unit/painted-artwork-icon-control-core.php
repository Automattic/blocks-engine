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

// An icon-only control whose artwork is composed inside a painted box -- a
// switch track with a sliding knob, sun and moon icons -- has no RichText
// label for core/button. It is a tree of selectable core boxes and core
// images inside the native control, not an opaque authored-button
// contentParts companion. Its role, state and accessible name ride the
// control box, and each SVG keeps its inline source.
$assert = static function (bool $condition, string $message, string $markup): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n" . $markup . "\n");
        exit(1);
    }
};
$sun = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="icon sun" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2"></path></svg>';
$moon = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="icon moon" aria-hidden="true"><path d="M20.985 12.486a9 9 0 1 1-9.473-9.472"></path></svg>';
$css = '<style>.switch{display:flex;width:48px;height:44px}.track{position:relative;display:flex;width:48px;height:26px;border:1px solid #ccc;border-radius:999px;background:#eee}.knob{display:grid;width:20px;height:20px;border-radius:999px;background:#333;color:#fff}.icon{width:12px;height:12px}</style>';
$html = $css . '<main><button type="button" role="switch" aria-checked="false" aria-label="Night mode" class="switch">'
    . '<span class="track">' . $sun . $moon . '<span class="knob" aria-hidden="true">' . $moon . '</span></span></button></main>';

$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) $result['serialized_blocks'];
$assert(!str_contains($markup, '/authored-button'), 'painted artwork control is not an authored-button companion', $markup);
$assert(!str_contains($markup, '<!-- wp:custom/') && !str_contains($markup, '<!-- wp:html'), 'painted artwork control uses only core blocks', $markup);
$assert(1 === substr_count($markup, '"blocksEngineControlTagName":"button"'), 'the published control stays one native button', $markup);
$assert(str_contains($markup, '"role":"switch"') && str_contains($markup, '"aria-checked":"false"') && str_contains($markup, '"aria-label":"Night mode"'), 'role, state and accessible name ride the control box', $markup);
$assert(3 === substr_count($markup, '<!-- wp:image '), 'each SVG is an editable core image', $markup);
$assert(3 === substr_count($markup, 'blocksEngineInlineSvg'), 'each SVG keeps its inline source for currentColor', $markup);
$assert(str_contains($markup, '"blocksEngineControlBox":{"class":"track"}') && str_contains($markup, '"blocksEngineControlBox":{"class":"knob","aria-hidden":"true"}'), 'the painted track and knob are selectable core boxes', $markup);
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'blocks are valid', $markup);

// The editor shows each image's own file, so the figure keeps the SVG's
// classes (its size and position) and the file scales by its viewBox (#9187).
$images = array();
$collect = static function (array $blocks) use (&$collect, &$images): void {
    foreach ($blocks as $block) {
        if ('core/image' === $block['blockName']) $images[] = $block;
        $collect($block['innerBlocks'] ?? array());
    }
};
$collect($result['blocks'] ?? array());
$files = array_column($result['assets'] ?? array(), 'content', 'path');
foreach (array('icon sun', 'icon moon', 'icon moon') as $index => $classes) {
    $image = $images[$index] ?? array();
    $source = $image['attrs']['metadata']['blocksEngineInlineSvg'] ?? array();
    $file = (string) ($files[$source['src'] ?? ''] ?? '');
    $assert(str_starts_with((string) ($image['attrs']['className'] ?? ''), $classes . ' '), 'image ' . $index . ' keeps the SVG classes', $markup);
    $assert(str_contains($file, 'viewBox="0 0 24 24"') && str_contains($file, 'width:12px;height:12px'), 'image ' . $index . ' is a scalable file at the authored size', $file);
    $assert(str_contains((string) ($source['svg'] ?? ''), 'stroke="currentColor"'), 'image ' . $index . ' still publishes the source SVG', $markup);
}

// Published, the editor's root group is the native switch button itself.
$root = null;
$find = static function (array $blocks) use (&$find, &$root): void {
    foreach ($blocks as $block) {
        if ('button' === ($block['attrs']['metadata']['blocksEngineControlTagName'] ?? null)) { $root = $block; return; }
        $find($block['innerBlocks'] ?? array());
    }
};
$find($result['blocks'] ?? array());
$published = is_array($root) ? (string) $GLOBALS['controlBoxRenderFilter']('<div class="wp-block-group switch"><div class="wp-block-group track"></div></div>', $root) : '';
$dom = new DOMDocument();
@$dom->loadHTML('<html><body>' . $published . '</body></html>');
$button = $dom->getElementsByTagName('body')->item(0)?->firstElementChild;
$assert($button instanceof DOMElement && 'button' === $button->tagName && 'button' === $button->getAttribute('type')
    && 'switch' === $button->getAttribute('role') && 'false' === $button->getAttribute('aria-checked')
    && 'Night mode' === $button->getAttribute('aria-label') && str_contains($button->getAttribute('class'), 'switch'), 'publishes as the native switch button', $published);

// A merely wrapped icon has no painted composition: it keeps its existing
// native authored path. A bare SVG icon is a core control box (see
// bare-icon-only-button-core-control.php).
$wrapped = (new HtmlTransformer())->transform('<main><button type="button" aria-label="Search" class="switch"><span>' . $sun . '</span></button></main>')->toArray();
$assert(str_contains((string) $wrapped['serialized_blocks'], '/authored-button'), 'a merely wrapped icon button is unchanged', (string) $wrapped['serialized_blocks']);

echo "Painted artwork icon control core: 19 assertions passed\n";
