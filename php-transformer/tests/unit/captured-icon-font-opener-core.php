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
    private ?DOMElement $tag = null;
    public function __construct(string $html)
    {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
    }
    public function next_tag(): bool
    {
        $this->tag = $this->dom->getElementsByTagName('body')->item(0)?->firstElementChild;
        return null !== $this->tag;
    }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->tag->setAttribute($name, true === $value ? '' : $value); }
    public function remove_attribute(string $name): void { $this->tag->removeAttribute($name); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->tag); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['runtimeAttributesFilter'] = $callback; }
function safecss_filter_attr(string $css): string { return $css; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());

// A captured dialog's opener drawn by icon-font elements, on an element that
// is a button only by its role. The open and closed icons are swapped by an
// ancestor's state class, so each must stay an element of its own.
$checks = 0;
$assert = static function (bool $ok, string $message, string $markup = '') use (&$checks): void {
    ++$checks;
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n" . $markup . "\n");
        exit(1);
    }
};
$compile = static function (string $contents, string $extra = 'data-blocks-engine-capture-dialog-trigger="panel"', string $host = 'div'): array {
    return (new HtmlTransformer())->transform(
        '<style>.bar .toggle{display:flex;width:48px;height:48px}.bar .toggle i{position:absolute;font-size:24px}'
        . '.bar i.glyph-close{opacity:0}.bar.is-open i.glyph-close{opacity:1}.bar.is-open i.glyph-bars{opacity:0}'
        . '.glyph-bars::before{content:"="}.glyph-close::before{content:"x"}</style>'
        . '<div class="bar"><' . $host . ' id="opener" class="toggle" role="button" tabindex="0" aria-label="Menu" aria-haspopup="menu" '
        . 'aria-expanded="false" aria-controls="panel" ' . $extra . '>' . $contents . '</' . $host . '></div>'
        . '<div id="panel" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener" hidden>Menu contents</div>',
        array('runtime_dom_selectors' => array('[data-blocks-engine-capture-dialog-trigger]'))
    )->toArray();
};
$icons = '<i class="glyph glyph-bars"></i><i class="glyph glyph-close"></i>';
/** The control box blocks of a tree, by their source class. */
$boxes = static function (array $blocks) use (&$boxes): array {
    $found = array();
    foreach ($blocks as $block) {
        $box = $block['attrs']['metadata']['blocksEngineControlBox'] ?? null;
        if (is_array($box)) $found[$box['class'] ?? ''] = $block;
        $found += $boxes($block['innerBlocks'] ?? array());
    }
    return $found;
};
/** The markup WordPress publishes for a control box block. */
$publish = static function (array $block) use (&$publish): string {
    $inner = '';
    $children = $block['innerBlocks'] ?? array();
    foreach ($block['innerContent'] ?? array() as $part) {
        $inner .= is_string($part) ? $part : $publish(array_shift($children));
    }
    return $GLOBALS['runtimeAttributesFilter']($inner, $block);
};

foreach (array('div', 'span') as $host) {
    $result = $compile($icons, 'data-blocks-engine-capture-dialog-trigger="panel"', $host);
    $markup = (string) $result['serialized_blocks'];
    $assert(!str_contains($markup, '/authored-button') && !str_contains($markup, 'contentParts'), "A $host opener is no generated block.", $markup);
    $assert(!str_contains($markup, '<!-- wp:html'), "A $host opener is no raw HTML.", $markup);
    $assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), "A $host opener saves as valid blocks.", $markup);
    $found = $boxes($result['blocks']);
    $assert(array('toggle', 'glyph glyph-bars', 'glyph glyph-close') === array_keys($found), 'The opener and both icons are blocks.', $markup);
    foreach ($found as $class => $block) {
        $assert('core/group' === $block['blockName'], "\"$class\" is a core group.", $markup);
    }
    $control = $found['toggle']['attrs']['metadata']['blocksEngineControlBox'];
    foreach (array('id' => 'opener', 'role' => 'button', 'tabindex' => '0', 'aria-label' => 'Menu', 'aria-haspopup' => 'menu', 'aria-expanded' => 'false', 'aria-controls' => 'panel') as $name => $value) {
        $assert($value === ($control[$name] ?? null), "The opener keeps $name.", $markup);
    }
    $assert('i' === ($found['glyph glyph-bars']['attrs']['metadata']['blocksEngineControlTagName'] ?? null), 'An icon publishes as its source element.', $markup);

    // What a visitor gets is the source control, icons included.
    $published = new DOMDocument();
    $html = $publish($found['toggle']);
    @$published->loadHTML('<body>' . $html . '</body>');
    $xpath = new DOMXPath($published);
    $assert(1 === $xpath->query('//body/' . $host . '[@id="opener"][@role="button"][@tabindex="0"][@aria-label="Menu"][@aria-expanded="false"][@aria-controls="panel"]')->length, "The $host opener publishes as its source control.", $html);
    $assert(2 === $xpath->query('//*[@id="opener"]/i')->length && 2 === $xpath->query('//*[@id="opener"]/*')->length, 'Both icons publish as direct <i> children.', $html);
    $assert(!str_contains($html, 'wp-block-group'), 'The published control has no group layout chrome.', $html);

    // The editor draws the boxes as divs: a rule for the source tag must
    // still address them there.
    $css = implode("\n", array_filter(array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets'] ?? array())));
    preg_match('/blocks-engine-semantic-[a-f0-9]+-\d+/', (string) $found['glyph glyph-bars']['attrs']['className'], $marker);
    $assert(isset($marker[0]) && 1 === preg_match('/' . $marker[0] . '[^{}]*\{[^}]*position:absolute;font-size:24px/', $css), 'The icon rule addresses the icon block.', $css);
}

// A text label beside the icon stays editable text and publishes bare.
$labelled = $compile('<i class="glyph glyph-bars"></i><span class="caption">Browse &amp; more</span>');
$markup = (string) $labelled['serialized_blocks'];
$found = $boxes($labelled['blocks']);
$assert(!str_contains($markup, '/authored-button') && isset($found['caption']), 'A labelled opener is core blocks.', $markup);
$assert('core/paragraph' === ($found['caption']['innerBlocks'][0]['blockName'] ?? null), 'The label is a core paragraph.', $markup);
$html = $publish($found['toggle']);
$assert(1 === preg_match('~<span class="caption[^"]*">Browse &amp; more</span>~', $html), 'The label publishes as its source text.', $html);

// Controls this path must leave alone.
foreach (array(
    'a source <button> keeps its native saved button' => $compile($icons, 'data-blocks-engine-capture-dialog-trigger="panel" type="button"', 'button'),
    'an icon with its own handler stays with its script' => $compile('<i class="glyph glyph-bars" onclick="open()"></i>'),
    'text alone is no icon control' => $compile('Menu'),
    'an unbound control is no dialog opener' => (new HtmlTransformer())->transform(
        '<div id="opener" class="toggle" role="button" tabindex="0" aria-label="Menu">' . $icons . '</div>',
        array('runtime_dom_selectors' => array('#opener'))
    )->toArray(),
) as $case => $result) {
    $assert(array() === $boxes($result['blocks']), ucfirst($case) . '.', (string) $result['serialized_blocks']);
}
echo "Captured icon-font opener: $checks assertions passed\n";
