<?php
declare(strict_types=1);

/**
 * Inline styles carried onto rendered navigation links keep their token gaps.
 *
 * The navigation anchor runtime passes carried source styles through
 * WordPress's safecss_filter_attr(), which deletes tabs and line breaks
 * instead of turning them into spaces. A source link whose shorthand value is
 * split only by them (`border:2px<TAB>solid<TAB>#223`) rendered as
 * `border:2pxsolid#223`, which browsers drop. Every multi-token value family
 * must reach the rendered link, its item and its wrapper box with a plain
 * space between tokens.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationAnchorRuntime;

$failures = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
    }
};

// WordPress's own first step: tabs and line breaks are removed, not spaced.
$wpSafeCss = static fn (string $css): string => str_replace(array( "\n", "\r", "\t" ), '', $css);

$families = array(
    'border' => "2px\tsolid\t#223",
    'margin' => "0\n4px",
    'padding' => "6px\r\n12px",
    'box-shadow' => "0\t1px\t2px\t#000",
    'transition' => "color\n0.2s\nease",
    'font' => "italic\t16px/1.4\tserif",
    'grid-template-columns' => "1fr\n\t2fr",
);
$style = implode(';', array_map(static fn (string $name, string $value): string => $name . ':' . $value, array_keys($families), $families));
$expected = array_map(static fn (string $value): string => preg_replace('/\s+/', ' ', $value) ?? $value, $families);

// The helper itself: every family keeps one space; plain spaces stay as authored.
$carried = $wpSafeCss(SourceDeclarations::attributeText($style));
foreach ( $expected as $name => $value ) {
    $assert(str_contains($carried, $name . ':' . $value), "{$name} keeps a space between its tokens", $carried);
}
$assert('font-family:"A  B", serif' === SourceDeclarations::attributeText('font-family:"A  B", serif'), 'runs of plain spaces are left as authored');

$link = static fn (string $href, string $label, string $linkStyle): string => '<div class="track-item" style="padding:2px' . "\n" . '4px"><span class="box" style="border:1px' . "\t" . 'dotted' . "\t" . '#999"><a href="' . $href . '" class="track-link" style="' . $linkStyle . '"><span>' . $label . '</span></a></span></div>';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Home</title><style>.track{display:flex;gap:16px}.track-link{color:#fff}</style></head><body>'
    . '<header><nav><div class="track">'
    . $link('/', 'Home', "color:#223;border:2px\nsolid\n#fff")
    . $link('/about/', 'About', $style)
    . $link('/contact/', 'Contact', "color:#fff;border:2px\tsolid\t#223")
    . '</div></nav></header><main><h1>Home</h1><p>Text.</p></main></body></html>';

$markup = (string) ( ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['serialized_blocks'] ?? '' );
preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $markup, $links);
$assert(3 === count($links[1]), 'the three links stay native core/navigation-link blocks', $markup);

$blocks = array();
foreach ( $links[1] as $json ) {
    $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $blocks[ $attrs['url'] ] = $attrs;
    $anchor = $attrs['metadata']['blocksEngineNavigationAnchor'] ?? array();
    $assert(isset($anchor['style'], $anchor['itemStyle'], $anchor['boxes'][0]['style']), "{$attrs['url']} carries its link, item and box styles", $json);
    $texts = array_merge(array( (string) ($anchor['style'] ?? ''), (string) ($anchor['itemStyle'] ?? '') ), array_map(static fn (array $box): string => (string) ($box['style'] ?? ''), $anchor['boxes'] ?? array()));
    foreach ( $texts as $text ) {
        $assert(1 !== preg_match('/[\t\n\r]/', $text), "{$attrs['url']} carries no tab or line break for WordPress to delete", json_encode($text) ?: '');
    }
    $assert(str_contains((string) ($anchor['itemStyle'] ?? ''), 'padding:2px 4px'), "{$attrs['url']} item padding keeps its gap", (string) ($anchor['itemStyle'] ?? ''));
    $assert(str_contains((string) ($anchor['boxes'][0]['style'] ?? ''), 'border:1px dotted #999'), "{$attrs['url']} box border keeps its gaps");
}
$assert(str_contains((string) ($blocks['/contact/']['metadata']['blocksEngineNavigationAnchor']['style'] ?? ''), 'border:2px solid #223'), 'the link border keeps its gaps in metadata');

// Minimal stand-ins for the WordPress APIs the emitted runtime calls.
class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private array $nodes;
    private int $position = -1;
    public function __construct(string $html)
    {
        $this->document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $this->document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->nodes = iterator_to_array(( new DOMXPath($this->document) )->query('//body//*'));
    }
    public function next_tag(array $query = array()): bool
    {
        while ( isset($this->nodes[ ++$this->position ]) ) {
            $node = $this->nodes[ $this->position ];
            if ( isset($query['tag_name']) && strtolower($query['tag_name']) !== strtolower($node->tagName) ) continue;
            if ( isset($query['class_name']) && ! in_array($query['class_name'], preg_split('/\s+/', $node->getAttribute('class')) ?: array(), true) ) continue;
            return true;
        }
        return false;
    }
    public function get_attribute(string $name): ?string { $node = $this->nodes[ $this->position ]; return $node->hasAttribute($name) ? $node->getAttribute($name) : null; }
    public function set_attribute(string $name, string $value): void { $this->nodes[ $this->position ]->setAttribute($name, $value); }
    public function add_class(string $class): void { $node = $this->nodes[ $this->position ]; $node->setAttribute('class', trim($node->getAttribute('class') . ' ' . $class)); }
    public function get_updated_html(): string
    {
        $html = '';
        foreach ( $this->document->getElementsByTagName('body')->item(0)->childNodes as $node ) $html .= $this->document->saveHTML($node);
        return $html;
    }
}
function add_filter(string $name, callable $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['filters'][ $name ][] = $callback; }
function wp_kses(string $html, array $allowed): string { return $html; }
function safecss_filter_attr(string $css): string { return str_replace(array( "\n", "\r", "\t" ), '', $css); }
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }

eval(NavigationAnchorRuntime::source());
$attrs = $blocks['/contact/'] ?? array( 'className' => '', 'url' => '/contact/', 'label' => 'Contact' );
$content = '<li class="wp-block-navigation-item ' . ($attrs['className'] ?? '') . '"><a class="wp-block-navigation-item__content" href="/contact/"><span class="wp-block-navigation-item__label">Contact</span></a></li>';
foreach ( $GLOBALS['filters']['render_block_core/navigation-link'] ?? array() as $filter ) $content = $filter($content, array( 'blockName' => 'core/navigation-link', 'attrs' => $attrs ));
$assert(str_contains($content, 'border:2px solid #223'), 'the rendered link keeps a valid border shorthand', $content);
$assert(! str_contains($content, '2pxsolid'), 'the rendered link has no collapsed border tokens', $content);
$assert(str_contains($content, 'padding:2px 4px'), 'the rendered item keeps a valid padding shorthand', $content);
$assert(str_contains($content, 'border:1px dotted #999'), 'the rendered wrapper box keeps a valid border shorthand', $content);

foreach (array('navigation-link' => 'a', 'navigation-submenu' => 'button') as $name => $tag) {
    $filter = $GLOBALS['filters']['render_block_core/' . $name][0];
    $content = '<' . $tag . ' class="wp-block-navigation-item__content">Contact</' . $tag . '>';
    $base = array(
        'boxes' => array(array('tag' => 'span', 'marker' => 'blocks-engine-navigation-box-0123456789ab-1')),
        'siblings' => array(array('tag' => 'span')),
    );
    $render = static fn ($presentation): string => $filter($content, array('attrs' => array('metadata' => array('blocksEngineNavigationAnchor' => $presentation))));
    $assert($content !== $render($base), 'Valid anchor wrappers still render');
    foreach (array(array('entry'), array('field' => 'value'), 1, true, null) as $value) {
        $assert($content === $render($value), 'Malformed anchor metadata leaves Core content alone');
        foreach (array('boxes' => array('marker', 'className', 'style'), 'siblings' => array('className', 'style', 'after')) as $group => $fields) {
            foreach ($fields as $field) {
                if ('after' === $field && true === $value) continue;
                $changed = $base;
                $changed[$group][0][$field] = $value;
                $assert(('marker' === $field ? $content : $render($base)) === $render($changed), $name . ' ignores malformed ' . $field);
            }
        }
    }
}

if ( $failures > 0 ) {
    exit(1);
}
echo "Navigation anchor carried styles keep their token gaps through safecss_filter_attr\n";
