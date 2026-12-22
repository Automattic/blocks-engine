<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

// A minimal WordPress HTML API stand-in that can seek an element by class.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $tag = null;
    public function __construct(string $html)
    {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
    }
    /** @param array{class_name?:string} $query */
    public function next_tag(array $query = array()): bool
    {
        $class = $query['class_name'] ?? null;
        foreach ($this->dom->getElementsByTagName('body')->item(0)->getElementsByTagName('*') as $tag) {
            if (null !== $class && !in_array($class, explode(' ', $tag->getAttribute('class')), true)) continue;
            $this->tag = $tag;
            return true;
        }
        return false;
    }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->tag->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->dom->getElementsByTagName('body')->item(0)->firstElementChild); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['runtimeAttributesFilter'] = $callback; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$context}\n");
};
$convert = static function (string $button, string $script = '', string $dialog = 'data-blocks-engine-capture-dialog-panel="panel"'): array {
    $html = '<!doctype html><html><head><style>.close{position:absolute;top:10px;right:10px;border:0;font-size:24px}</style></head><body><main><h2>Contact</h2>'
        . '<button id="opener" type="button">Write to us</button>'
        . '<dialog id="panel" ' . $dialog . '>' . $button . '<h3>Write to us</h3><p>We reply within a day.</p></dialog></main></body></html>';
    return (new HtmlTransformer())->transform($html, '' === $script ? array() : array('runtime_dom_selectors' => array($script)))->toArray();
};
$findClose = static function (array $blocks) use (&$findClose): ?array {
    foreach ($blocks as $block) {
        if ('core/button' === ($block['blockName'] ?? null) && str_contains((string) ($block['attrs']['className'] ?? ''), 'close')) return $block;
        if (null !== ($found = $findClose($block['innerBlocks'] ?? array()))) return $found;
    }
    return null;
};
$binding = ' data-blocks-engine-capture-dialog-close="panel"';

// The dialog's view script finds this control by name, so its capture binding
// adds nothing: with or without it, the control is the same core/button.
$bound = $convert('<button class="close" type="button" aria-label="Close message"' . $binding . '>×</button>');
$plain = $convert('<button class="close" type="button" aria-label="Close message">×</button>');
$markup = (string) $bound['serialized_blocks'];
$assert(!str_contains($markup, '/authored-button'), 'a named close control bound by the capture is no companion block', $markup);
$assert($markup === (string) $plain['serialized_blocks'], 'the capture binding does not change the conversion', $markup);
$assert('pass' === ($bound['source_reports']['wp_block_validity']['status'] ?? ''), 'the blocks are valid', $markup);

// Its glyph must not replace its accessible name on the published control.
$close = $findClose($bound['blocks'] ?? array());
$assert(null !== $close, 'the close control is a core/button', $markup);
if (null !== $close) {
    $published = (string) $GLOBALS['runtimeAttributesFilter']((string) $close['innerHTML'], $close);
    $assert(1 === preg_match('/<button\b[^>]*\saria-label="Close message"/', $published) && 1 === substr_count($published, 'aria-label='), 'the published button keeps its accessible name', $published);
}

// A visible "Close" label is already the name.
$text = $convert('<button class="close" type="button"' . $binding . '>Close</button>');
$markup = (string) $text['serialized_blocks'];
$assert(!str_contains($markup, '/authored-button') && !str_contains($markup, '"aria-label"'), 'a text close control needs no carried name', $markup);

// A control the view script cannot name closes only through its binding, and
// one that page code addresses keeps its source hooks.
$unnamed = (string) $convert('<button class="close" type="button"' . $binding . '>Not now</button>')['serialized_blocks'];
$assert(str_contains($unnamed, '/authored-button') && str_contains($unnamed, 'data-blocks-engine-capture-dialog-close'), 'an unnamed close control keeps its binding', $unnamed);
$scripted = (string) $convert('<button class="close" type="button" aria-label="Close message"' . $binding . '>×</button>', '.close')['serialized_blocks'];
$assert(str_contains($scripted, '/authored-button'), 'a close control that page code addresses keeps its hooks', $scripted);

// The capture's own disclosure script addresses every close control by its
// binding. It owns the control of a dialog it still opens, and not that of a
// dialog the engine projected, whose view script replaced it.
$captureScript = '[data-blocks-engine-capture-dialog-close]';
$named = '<button class="close" type="button" aria-label="Close message"' . $binding . '>×</button>';
$projected = (string) $convert($named, $captureScript, 'data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener"')['serialized_blocks'];
$assert(str_contains($projected, '<!-- wp:button ') && !str_contains($projected, '/authored-button'), 'the spent capture script does not own a projected dialog close control', $projected);
$unprojected = (string) $convert($named, $captureScript)['serialized_blocks'];
$assert(str_contains($unprojected, '/authored-button'), 'a dialog the capture script still opens keeps its close binding', $unprojected);

if (0 !== $failures) exit(1);
echo "captured-dialog-close-core-button: ok\n";
