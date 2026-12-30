<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

function add_filter(string $hook, callable|string $callback, int $priority = 10, int $args = 1): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(string $hook, callable $callback): void {}
function wp_enqueue_script(string $handle): void {}
function remove_action(string $hook, string $callback, int $priority = 10): void {}
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function safecss_filter_attr(string $value): string { return 'unsafe' === $value ? '' : $value; }
function is_front_page(): bool { return true; }
function get_queried_object_id(): int { return 0; }

// A minimal tag processor surface for these generated callbacks.
class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private int $position = -1;
    private DOMElement $node;
    private bool $changed = false;
    public function __construct(private string $html) { $this->document = HtmlSerialization::parseFragment($html); }
    public function next_tag(?string $tag = null): bool
    {
        $nodes = $this->document->getElementsByTagName('*');
        while (($node = $nodes->item(++$this->position)) instanceof DOMElement) {
            if (null !== $tag && strtoupper($node->tagName) !== $tag) continue;
            $this->node = $node;
            return true;
        }
        return false;
    }
    public function get_tag(): string { return strtoupper($this->node->tagName); }
    public function get_attribute(string $name): ?string { return $this->node->hasAttribute($name) ? $this->node->getAttribute($name) : null; }
    public function set_attribute(string $name, string|bool $value): void { $this->changed = true; $this->node->setAttribute($name, true === $value ? '' : $value); }
    public function remove_attribute(string $name): void { $this->changed = true; $this->node->removeAttribute($name); }
    public function get_updated_html(): string { return $this->changed ? $this->document->saveHTML($this->document->documentElement) : $this->html; }
}

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$keys = array('blocksEngineChoiceGroup', 'blocksEngineScrollState', 'blocksEngineSocialAnchor', 'blocksEngineRuntimeAttributes');
$markup = '<!-- wp:group {"metadata":' . json_encode(array_fill_keys($keys, array())) . '} --><div data-blocks-engine-route-state="{}"></div><!-- /wp:group -->';
$php = ThemeBootstrap::functionsPhp(array(), array(), array(), array(), array(), array(array('canonical_block_markup' => $markup, 'source_path' => 'index.html', 'reconciliation_identity' => 'home', 'route' => array('path' => '/'), 'metadata' => array())));
eval(substr($php, strlen("<?php\n")));
$core = '<div class="wp-block-group">Copy</div>';
foreach (array_reverse(array_slice($keys, 0, 2)) as $index => $key) {
    $filter = $GLOBALS['filters']['render_block_core/group'][$index];
    foreach (array('script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'textarea', 'title', 'base', 'link', 'meta', 'site-widget', array()) as $tag) {
        $block = array('attrs' => array('metadata' => array($key => array('tagName' => $tag, 'attributes' => array()))));
        $assert($core === $filter($core, $block), $key . ' must leave unsupported shells unchanged');
    }
    $block['attrs']['metadata'][$key]['tagName'] = 'section';
    $assert(str_starts_with($filter($core, $block), '<section'), $key . ' keeps inert section shells');
}
$directives = array_fill_keys(array('data-wp-interactive', 'DATA-WP-CONTEXT', 'data-wp-bind--title', 'data-wp-on--click', 'data-wp-init', 'data-wp-watch'), 'sample');
$anchor = '<a href="/" class="base">Home</a>';
foreach (array('render_block_core/social-link' => 'blocksEngineSocialAnchor', 'render_block' => 'blocksEngineRuntimeAttributes') as $hook => $key) {
    $filter = $GLOBALS['filters'][$hook]['render_block' === $hook ? 1 : 0];
    $attrs = $directives + array('data-hook' => 'kept', CaptureEvidence::DEVICE_CLASS => 'mobile', 'data-blocks-engine-social-source-class' => 'source');
    $rendered = $filter($anchor, array('attrs' => array('metadata' => array($key => $attrs))));
    $assert(false === stripos($rendered, 'data-wp-') && str_contains($rendered, 'data-hook="kept"'), $key . ' restores passive hooks only');
    $evidence = 'render_block' === $hook ? CaptureEvidence::DEVICE_CLASS : 'data-blocks-engine-social-source-class';
    $assert(str_contains($rendered, $evidence . '='), $key . ' retains its evidence attribute');
}
$route = $GLOBALS['filters']['render_block'][0];
foreach (array(
    array('current' => 'malformed'),
    array('current' => array(), 'routes' => array('/' => false)),
    array('current' => $directives + array('data-blocks-engine-test' => 'excluded', 'style' => 'unsafe', 'data-hook' => 'current', 'data-invalid' => array(), 'class' => null)),
) as $index => $binding) {
    $html = str_replace('<a ', '<a data-blocks-engine-route-state="' . esc_attr(json_encode($binding)) . '" ', $anchor);
    $rendered = $route($html, array('blockName' => 'core/paragraph'));
    $assert(!str_contains($rendered, 'unsafe') && false === stripos($rendered, 'data-wp-') && !str_contains($rendered, 'data-blocks-engine-') && !str_contains($rendered, 'data-invalid'), 'route state accepts only safe attributes and values');
    $assert($index < 2 ? $anchor === $rendered : str_contains($rendered, 'data-hook="current"') && !str_contains($rendered, 'class='), 'route state preserves Core for malformed maps and replays valid state');
}
$state = array('rest' => $directives + array('data-blocks-engine-test' => 'excluded', 'data-hook' => 'rest'), 'current' => array('data-hook' => 'current'));
$document = HtmlSerialization::parseFragment('<a href="/" ' . RouteStateProjector::RESTING_STATE_ATTRIBUTE . '="' . esc_attr(json_encode($state)) . '">Home</a>');
$node = $document->documentElement;
RouteStateProjector::withRestingNavigation($node);
$binding = json_decode($node->getAttribute('data-blocks-engine-route-state'), true);
$assert(array('data-hook' => 'rest') === $binding['rest'] && array('data-hook' => 'current') === $binding['current'], 'The route projector records only permitted attributes');
echo "Generated render metadata policies passed\n";
