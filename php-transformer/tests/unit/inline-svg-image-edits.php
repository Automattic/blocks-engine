<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\InlineSvgImageRuntime;

/**
 * The front end draws an imported SVG inline in place of its core/image. The
 * image's link stays around the drawing, and an owner's edits show.
 */

// Minimal stand-ins for the WordPress functions the shipped filter calls.
class WP_HTML_Tag_Processor
{
    private DOMDocument $dom;
    private ?DOMElement $tag = null;
    public function __construct(string $html) {
        $this->dom = new DOMDocument();
        @$this->dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
    }
    private function body(): DOMElement { return $this->dom->getElementsByTagName('body')->item(0); }
    public function next_tag(string $name = '*'): bool {
        $this->tag = $this->body()->getElementsByTagName(strtolower($name))->item(0);
        return null !== $this->tag;
    }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string $value): void { $this->tag->setAttribute($name, $value); }
    public function remove_attribute(string $name): void { $this->tag->removeAttribute($name); }
    public function add_class(string $class): void { $this->tag->setAttribute('class', trim($this->tag->getAttribute('class') . ' ' . $class)); }
    public function get_updated_html(): string { return $this->dom->saveHTML($this->body()->firstElementChild); }
}
function wp_kses(string $html, array $allowed): string { return $html; }
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['inlineSvgFilter'] = $callback; }
eval(InlineSvgImageRuntime::source());

$svg = '<svg viewBox="0 0 20 20" aria-label="Star"><path d="M0 0h20v20H0z"/></svg>';
$blocks = (new HtmlTransformer())->transform('<style>@keyframes spin{to{transform:rotate(360deg)}}.logo svg{width:40px;height:40px}.logo path{animation:spin 3s infinite}</style>'
    . '<main><p>Hello</p><a class="logo" href="https://example.com/x">' . $svg . '</a><div class="logo">' . $svg . '</div></main>')->toArray()['blocks'];
$images = array();
$walk = static function (array $blocks) use (&$walk, &$images): void {
    foreach ($blocks as $block) {
        if (isset($block['attrs']['metadata']['blocksEngineInlineSvg'])) $images[] = $block;
        $walk($block['innerBlocks'] ?? array());
    }
};
$walk($blocks);
[$linked, $plain] = $images;

$render = static fn (array $block, array $attrs = array(), array $replace = array()): string => $GLOBALS['inlineSvgFilter'](
    strtr($block['innerHTML'], $replace),
    array_replace_recursive($block, array('attrs' => $attrs))
);
$link = '<a href="https://example.com/x">';
$cases = array(
    'a linked drawing keeps its link' => array($render($linked), array($link . '<svg', 'aria-label="Star"'), array('<img')),
    'an unedited drawing renders alone' => array($render($plain), array('<svg', 'aria-label="Star"'), array('<img', '<a ', 'role=')),
    'a link added by the owner wraps the drawing' => array($render($plain, array(), array('<img' => $link . '<img', '</figure>' => '</a></figure>')), array($link . '<svg'), array('<img')),
    'edited alternative text names the drawing' => array($render($plain, array(), array('alt="Star"' => 'alt="Our logo"')), array('<svg', 'aria-label="Our logo"', 'role="img"'), array('Star')),
    'cleared alternative text hides the drawing' => array($render($plain, array(), array('alt="Star"' => 'alt=""')), array('<svg', 'aria-hidden="true"'), array('Star')),
    'a caption renders the Core image' => array($render($plain, array(), array('</figure>' => '<figcaption>Since 1990</figcaption></figure>')), array('<img', 'Since 1990'), array('<svg')),
    'a new size renders the Core image' => array($render($plain, array('width' => '80px')), array('<img'), array('<svg')),
    'an alignment renders the Core image' => array($render($plain, array('align' => 'right')), array('<img'), array('<svg')),
);
$failed = 0;
foreach ($cases as $message => [$html, $has, $lacks]) {
    $ok = array() === array_filter($has, static fn (string $part): bool => !str_contains($html, $part))
        && array() === array_filter($lacks, static fn (string $part): bool => str_contains($html, $part));
    if (!$ok) { ++$failed; fwrite(STDERR, "FAIL: $message\n$html\n"); }
}
if (0 !== $failed) exit(1);
echo 'Inline SVG image edits passed (' . count($cases) . " cases)\n";
