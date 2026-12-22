<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$result = (new HtmlTransformer())->transform(
    '<style>p.item-label{font-family:Inter;font-size:16px;line-height:19.2px}</style>'
    . '<header><nav><a href="/home"><p class="item-label">Home</p></a><a href="/about"><p class="item-label">About</p></a><a href="/services"><p class="item-label">Services</p></a></nav></header>', array()
)->toArray();
$markup = $result['serialized_blocks'];
$css = implode("\n", array_column($result['assets'], 'content'));
if (1 !== preg_match('/blocks-engine-source-p-[a-z0-9-]+/', $markup, $marker)
    || !str_contains($css, $marker[0])
    || !str_contains($markup, 'blocks-engine-label-typography')
    || !str_contains($markup, 'wp:navigation-link')) {
    fwrite(STDERR, "Native navigation labels must carry their projected source type identity and typography box\n");
    exit(1);
}
$fixture = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/parity/html-nav-toggle-desktop-visible-placement.json'), true, 512, JSON_THROW_ON_ERROR);
$composite = (new HtmlTransformer())->transform($fixture['input']['content'], $fixture['input']['options'] ?? array())->toArray();
if (str_contains($composite['serialized_blocks'], 'blocks-engine-label-typography')) {
    fwrite(STDERR, "Composite navigation surfaces must not duplicate their projected box inside the text label\n");
    exit(1);
}

// Core's label is inline RichText, so a block element becomes a span. It keeps
// the block box its margins and line height need, below any author display.
$card = '<a href="/%1$s"><div><div class="thumb" role="img"></div></div><p class="title">Title %1$s</p><p class="meta">9 Feb 2025</p></a>';
$cards = '<nav aria-label="Recent posts"><h4>Recent posts</h4><li>' . sprintf($card, 'one') . '</li><li>' . sprintf($card, 'two') . '</li></nav>';
$cardCss = '.thumb{float:left;width:110px;height:110px;margin:0 16px 8px 0}.title{margin:0;font-size:16px;line-height:24px}.meta{margin:16px 0 0;font-size:14px;line-height:21px}';
$menu = static fn (string $label): string => '<nav><ul><li><a href="/one">' . $label . '</a></li><li><a href="/two">' . $label . '</a></li></ul></nav>';
$svg = '<svg width="16" height="16" viewBox="0 0 16 16"><path d="M0 0h16v16z"/></svg>';
$displays = array(
    'a card title is a block box'         => array($cardCss, $cards, 'title', 'block'),
    'a card meta line is a block box'          => array($cardCss, $cards, 'meta', 'block'),
    'an author display wins'              => array('.meta{color:red;display:inline}', $menu('<p class="meta">One</p> <p class="meta">Two</p>'), 'meta', 'inline'),
    'a source span stays inline'          => array('.title{color:red}.meta{color:red}', $menu('<p class="title">One</p><span class="meta">Two</span>'), 'meta', ''),
    'text beside a projected icon stays on its line' => array('.row{display:flex}.meta{color:red}', $menu('<div class="row">' . $svg . '<div class="meta">One</div></div>'), 'meta', ''),
    'a flex link lays out icon and text'  => array('a{display:flex}.meta{color:red}', $menu($svg . '<div class="meta">One</div>'), 'meta', 'block'),
);
foreach ($displays as $case => [$style, $html, $class, $expected]) {
    $result = (new HtmlTransformer())->transform('<style>' . $style . '</style>' . $html, array())->toArray();
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($result['serialized_blocks']));
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $cascade = new StaticCssCascade($dom, implode("\n", array_column($result['assets'], 'content')));
    $found = 0;
    foreach ((new DOMXPath($dom))->query('//a//span[contains(concat(" ", @class, " "), " ' . $class . ' ")]') as $span) {
        ++$found;
        $display = (string) ($cascade->resolve($span, array('display'), array())['display'] ?? '');
        if ($expected !== $display) {
            fwrite(STDERR, "Navigation label display: {$case}: expected '{$expected}', got '{$display}'\n");
            exit(1);
        }
    }
    if (0 === $found) {
        fwrite(STDERR, "Navigation label display: {$case}: no .{$class} span in the label\n");
        exit(1);
    }
}
echo "Navigation label tag identity, composite surface boundary and block display passed\n";
