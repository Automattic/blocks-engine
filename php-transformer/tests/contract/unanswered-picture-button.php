<?php
declare(strict_types=1);

// A button around a picture with no name and no tab stop, that nothing says
// how to answer, did its work through a script the import does not keep. The
// picture stays as it was drawn, but it no longer offers itself for a press.
// A button with a name, a tab stop or a known effect stays a control.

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
    public function next_tag(): bool { $this->tag = $this->dom->getElementsByTagName('body')->item(0)->firstElementChild; return null !== $this->tag; }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->tag->setAttribute($name, true === $value ? '' : $value); }
    public function remove_attribute(string $name): void { $this->tag->removeAttribute($name); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->dom->getElementsByTagName('body')->item(0)->firstElementChild); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['renderBlock'] = $callback; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());

$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$picture = '<div class="media"><div class="tile"><svg viewBox="0 0 100 100" width="100" height="100" fill="currentColor"><path d="M0 0h100v100H0z"/></svg></div></div>';
$find = static function (array $blocks) use (&$find): ?array {
    foreach ($blocks as $block) {
        $found = isset($block['attrs']['metadata']['blocksEngineControlBox']) ? $block : $find($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};
$publish = static function (string $button) use ($find): string {
    $html = '<style>.photo{display:block;width:100%;height:240px;padding:0;border:0;background:none}.tile{display:flex;align-items:center;justify-content:center;height:240px;background:#eee}</style><main><h1>Clay mug</h1><section>' . $button . '</section></main>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $block = $find($result['blocks']);
    if (null === $block) return $result['serialized_blocks'];
    return ($GLOBALS['renderBlock'])('<div class="wp-block-group photo"><img alt=""></div>', $block);
};

$dead = $publish('<button type="button" tabindex="-1" class="photo">' . $picture . '</button>');
$assert(1 === preg_match('/^<button\b[^>]*\binert\b/', $dead) && str_contains($dead, 'class="photo'), 'The picture keeps its box and takes no press: ' . $dead);

foreach (array(
    'a tab stop' => '<button type="button" class="photo">' . $picture . '</button>',
    'a name' => '<button type="button" tabindex="-1" class="photo" aria-label="Enlarge the photo">' . $picture . '</button>',
    'a named picture' => '<button type="button" tabindex="-1" class="photo">' . str_replace('<svg ', '<svg role="img" aria-label="Clay mug" ', $picture) . '</button>',
    'a panel it controls' => '<button type="button" tabindex="-1" class="photo" aria-controls="viewer">' . $picture . '</button><div id="viewer">Viewer</div>',
    'a handler' => '<button type="button" tabindex="-1" class="photo" onclick="enlarge()">' . $picture . '</button>',
    'a popover' => '<button type="button" tabindex="-1" class="photo" popovertarget="viewer">' . $picture . '</button><div id="viewer" popover>Viewer</div>',
    'a captured gallery' => '<div data-blocks-engine-capture-gallery="photos"><button type="button" tabindex="-1" class="photo">' . $picture . '</button></div>',
    'a form to send' => '<form action="/buy"><button tabindex="-1" class="photo">' . $picture . '</button></form>',
) as $case => $button) {
    $live = $publish($button);
    $assert(!preg_match('/\sinert\b/', $live), 'A button with ' . $case . ' stays a control: ' . $live);
}

echo "unanswered-picture-button: ok\n";
