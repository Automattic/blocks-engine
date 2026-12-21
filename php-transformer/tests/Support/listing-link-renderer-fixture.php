<?php
declare(strict_types=1);

// Model the WordPress tag operations used by the emitted listing render hooks.
class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private ?DOMElement $tag = null;

    public function __construct(string $html)
    {
        $this->document = new DOMDocument();
        @$this->document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
    }

    public function next_tag(string $tag): bool
    {
        $this->tag = ($this->tag ?? $this->document)->getElementsByTagName(strtolower($tag))->item(0);
        return null !== $this->tag;
    }

    public function get_attribute(string $attribute): ?string
    {
        return $this->tag?->hasAttribute($attribute) ? $this->tag->getAttribute($attribute) : null;
    }

    public function set_attribute(string $attribute, string $value): void
    {
        $this->tag?->setAttribute($attribute, $value);
    }

    public function add_class(string $class): void
    {
        $this->set_attribute('class', trim($this->get_attribute('class') . ' ' . $class));
    }

    public function get_updated_html(): string
    {
        $root = $this->document->getElementsByTagName('body')->item(0)?->firstChild;
        return null === $root ? '' : (string) $this->document->saveHTML($root);
    }
}

function add_filter(string $name, Closure $callback): void
{
    $GLOBALS['listingLinkFilters'][$name] = $callback;
}

function esc_attr(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function safecss_filter_attr(string $value): string
{
    return $value;
}

function wp_unique_prefixed_id(string $prefix): string
{
    static $id = 0;
    return $prefix . ++$id;
}

function wp_style_engine_get_styles(array $style, array $options): void
{
    if ('block-supports' !== ($options['context'] ?? null)) return;
    $color = $style['color']['text'];
    $prefix = 'var:preset|color|';
    if (str_starts_with($color, $prefix)) $color = 'var(--wp--preset--color--' . substr($color, strlen($prefix)) . ')';
    $GLOBALS['listingLinkSupportCss'] .= $options['selector'] . '{color:' . $color . '}';
}

function listingLinkRenderer(string $bootstrap, string $block): Closure
{
    if (preg_match_all('~\$blocks_engine_listing_(?:link_paint|carrier_open) = .*?\n\};~s', $bootstrap, $helpers)) eval(implode("\n", $helpers[0]));
    if (preg_match("~add_filter\( 'render_block_core/" . preg_quote($block, '~') . "', static function .*?\n\}, 10, 2 \);~s", $bootstrap, $filter)) eval($filter[0]);
    return $GLOBALS['listingLinkFilters']['render_block_core/' . $block] ?? static fn(string $html): string => $html;
}
