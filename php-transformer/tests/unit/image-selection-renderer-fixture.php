<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// Minimal DOM-backed WordPress HTML API stand-in: execute the shipped image
// render filter so srcset assertions inspect actual rendered <img> markup.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $image = null;
    public function __construct(string $html) {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML($html);
    }
    public function next_tag(string $tag): bool {
        $this->image = $this->dom->getElementsByTagName(strtolower($tag))->item(0);
        return null !== $this->image;
    }
    public function get_attribute(string $name): ?string { return $this->image->hasAttribute($name) ? $this->image->getAttribute($name) : null; }
    public function set_attribute(string $name, string $value): void { $this->image->setAttribute($name, $value); }
    public function remove_attribute(string $name): void { $this->image->removeAttribute($name); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->dom->getElementsByTagName('body')->item(0)); }
}
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
function add_filter(string $name, callable $callback, int $priority, int $arguments): void { $GLOBALS['imageSelectionRenderer'] = $callback; }
eval(Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::IMAGE_SELECTION_RENDERER);
