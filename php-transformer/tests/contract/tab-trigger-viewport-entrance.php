<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

// Execute the shipped render filter with a minimal WordPress HTML API stand-in.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    /** @var list<DOMElement> */
    private array $rest;
    private ?DOMElement $tag = null;
    public function __construct(string $html)
    {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
        $this->rest = iterator_to_array((new DOMXPath($this->dom))->query('//body//*'), false);
    }
    public function next_tag(?string $name = null): bool
    {
        do $this->tag = array_shift($this->rest); while (null !== $this->tag && null !== $name && $name !== $this->tag->tagName);
        return null !== $this->tag;
    }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->tag->setAttribute($name, true === $value ? '' : $value); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->dom->getElementsByTagName('body')->item(0)->firstElementChild); }
}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['renderBlock'] = $callback; }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());

// Source tabs that rise into view one by one. Core saves the tab buttons bare,
// so neither the class poses nor the evidence naming them survives on its own.
$assert = static function (bool $ok, string $message, mixed $actual = null): void {
    if (!$ok) throw new RuntimeException($message . ' ' . json_encode($actual, JSON_UNESCAPED_SLASHES));
};
$evidence = 'data-blocks-engine-capture-viewport-entrance';
$tabs = $panels = '';
foreach (array('one' => true, 'two' => true, 'three' => false) as $name => $enters) {
    $class = 'pill' . ('one' === $name ? ' on' : '') . ($enters ? ' rise' : '');
    $state = json_encode(array('attributes' => array('class' => array('before' => $class, 'after' => $class . ' shown')), 'rootMargin' => '0px', 'threshold' => array(0.08), 'repeat' => false));
    $tabs .= '<a class="' . $class . ($enters ? ' shown" ' . $evidence . '="' . htmlspecialchars($state) : '') . '" role="tab" href="#' . $name . '" aria-controls="' . $name . '" aria-selected="' . ('one' === $name ? 'true' : 'false') . '">' . $name . '</a>';
    $panels .= '<div role="tabpanel" id="' . $name . '"' . ('one' === $name ? '' : ' hidden') . '><p>Panel ' . $name . '</p></div>';
}
$html = '<!doctype html><html><head><title>Tabs</title><style>.row{display:flex}.pill{padding:10px;color:#222;transition:background .2s}.pill.on{background:#222;color:#fff}'
    . '.rise{opacity:0;transform:translateY(32px)}.rise.shown{opacity:1;transform:none;transition:opacity .7s ease,transform .7s ease}</style></head><body><main><h1>Top</h1><div><div class="row" role="tablist" aria-label="Plans">'
    . $tabs . '</div>' . $panels . '</div></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();

$find = static function (array $blocks) use (&$find): ?array {
    foreach ($blocks as $block) {
        $found = 'core/tab-list' === ($block['blockName'] ?? '') ? $block : $find($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};
$list = $find($result['blocks']);
$assert(null !== $list, 'The source tabs convert to a core tab list.', $result['serialized_blocks']);
$assert('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], 'Tab entrances keep the blocks valid.');

$published = new WP_HTML_Tag_Processor($GLOBALS['renderBlock']($list['innerHTML'], $list));
$poses = array();
while ($published->next_tag('button')) $poses[] = json_decode($published->get_attribute($evidence) ?? 'null', true)['attributes']['style'] ?? null;
$rise = array('before' => 'transition:background .2s;opacity:0;transform:translateY(32px)', 'after' => 'transition:opacity .7s ease,transform .7s ease');
$assert(array($rise, $rise, null) === $poses, 'Each entering tab replays its entrance on its own button; the others stay at rest.', $poses);

$bootstrap = '';
foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $operation) if ('theme_bootstrap' === ($operation['kind'] ?? '')) $bootstrap .= json_encode($operation);
$assert(str_contains($bootstrap, 'function replayViewportEntrances') && str_contains($bootstrap, 'blocksEngineTabAttributes'), 'The theme ships the replay runtime and the filter that publishes the evidence.');

echo "Tab trigger viewport entrance contract passed.\n";
