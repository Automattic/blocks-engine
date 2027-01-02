<?php
declare(strict_types=1);

// Compiles a page with native buttons disabled at rest beside enabled ones,
// and prints the source, the plan's stylesheets, the saved markup and the
// markup the theme's render filter publishes, for the contract test and its
// browser counterpart.

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;

// The parts of the WordPress HTML API the render filter uses.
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
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['blocksEngineRenderFilter'] = $callback; }

return (static function (?string $sourceCss, ?string $sourceBody): array {
    $css = $sourceCss ?? <<<'CSS'
.step-row{display:flex;gap:12px}
.pill{cursor:pointer;border:1px solid transparent;border-radius:99px;min-height:48px;padding:0 18px;font-weight:700;display:inline-flex;align-items:center}
.pill:hover{transform:translateY(-1px)}
.pill-line{background:#fff;color:#123456;border-color:#8899aa}
.pill-solid{background:#123456;color:#fff}
.pill-solid:hover:not(:disabled){background:#345678}
.pill:disabled{opacity:.45;cursor:not-allowed;transform:none}
.tab{background:#eeeeee;color:#111111;border:0;padding:8px 14px;cursor:default}
.tab:not(:disabled){letter-spacing:2px}
.tab:disabled{background:#dddddd;color:#777777}
@media(max-width:600px){.pill:disabled{opacity:.3}}
CSS;
    $body = $sourceBody ?? '<main><h1>Seed planner</h1><p>Pick a bed to begin.</p><div class="step-row">'
        . '<button class="pill pill-line" type="button" disabled>Previous</button>'
        . '<button class="pill pill-solid" type="button" disabled>Next step</button>'
        . '<button class="pill pill-solid" type="button">Start over</button></div><div class="step-row">'
        . '<button class="tab" type="button" disabled>Archive</button>'
        . '<button class="tab" type="button">Browse</button></div></main>';
    $html = '<!doctype html><html><head><title>Seeds</title><link rel="stylesheet" href="site.css"></head><body>' . $body . '</body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css)))->toArray()['source_reports']['wordpress_site_plan'];
    $styles = '';
    foreach ($plan['assets'] as $asset) {
        if ('css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)) $styles .= $asset['content'] . "\n";
    }

    eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());
    $markup = $plan['pages'][0]['canonical_block_markup'];
    $publish = static fn(string $markup): string => (string) preg_replace_callback('/<!-- wp:button (\{.*?\}) -->(.*?)<!-- \/wp:button -->/s', static fn(array $block): string => $GLOBALS['blocksEngineRenderFilter']($block[2], array('blockName' => 'core/button', 'attrs' => json_decode($block[1], true))), $markup);
    $bootstrap = (string) (array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '');
    $editorScript = '';
    preg_match_all("/add_action\\( 'enqueue_block_editor_assets', static function \\(\\): void \\{ wp_add_inline_script\\( 'wp-block-editor', ('(?:[^'\\\\]++|\\\\.)*+'), 'after' \\); \\} \\);/s", $bootstrap, $scripts);
    foreach ($scripts[1] as $literal) if (str_contains($literal, 'editor.BlockListBlock')) $editorScript = (string) eval('return ' . $literal . ';');
    preg_match_all('/<!-- wp:button (\{.*?\}) -->/', $markup, $buttons);

    return array('css' => $css, 'body' => $body, 'styles' => $styles, 'markup' => $markup, 'published' => $publish($markup), 'publish' => $publish, 'editorScript' => $editorScript, 'buttons' => array_map(static fn(string $json): array => json_decode($json, true), $buttons[1]));
})($sourceCss ?? null, $sourceBody ?? null);
