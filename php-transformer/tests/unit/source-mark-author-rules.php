<?php
declare(strict_types=1);

/**
 * A `<mark>` in the source keeps every rule its author wrote for `mark`,
 * generated lines included, and keeps its highlight where they wrote none
 * (#10496). Marks the conversion adds stay out of those rules.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$page = '<main>%s</main>';
$lined = 'mark{color:inherit;background:none;position:relative}mark::after{content:"";position:absolute;border-top:6px solid red}';
// Each case: author CSS, content, a declaration, and the marked texts whose rule must hold it.
$cases = array(
    'a rule for the tag' => array( $lined, '<h1>Hello <mark>word</mark></h1>', 'position:relative', array( 'word' ) ),
    'a line drawn after it' => array( $lined, '<h1>Hello <mark>word</mark></h1>', 'border-top:6px', array( 'word' ) ),
    'in a list and a quote' => array( $lined, '<ul><li>A <mark>one</mark></li></ul><blockquote><p>B <mark>two</mark></p></blockquote>', 'border-top:6px', array( 'one', 'two' ) ),
    'beside a coloured span' => array( $lined . 'h1 span{color:#00f}', '<h1><span>blue</span> <mark>word</mark></h1>', 'border-top:6px', array( 'word' ) ),
    'beside a coloured list item' => array( $lined . 'strong{color:#036}', '<ul><li><strong>blue</strong></li><li>A <mark>word</mark></li></ul>', 'border-top:6px', array( 'word' ) ),
    'in a state' => array( 'mark:hover{opacity:.5}', '<p>Say <mark>word</mark></p>', 'opacity:.5', array( 'word' ) ),
);
$failures = array();
foreach ( $cases as $case => list( $css, $content, $declaration, $expected ) ) {
    $result = ( new HtmlTransformer() )->transform('<style>' . $css . '</style>' . sprintf($page, $content))->toArray();
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $reached = array();
    ( new CssStylesheetTransformer() )->transformStyleRules(implode("\n", array_column($result['assets'], 'content')), static function (string $selector, string $body) use ($dom, $declaration, &$reached): string {
        foreach ( str_contains($body, $declaration) ? CssStylesheetTransformer::splitSelectorList($selector) ?? array() : array() as $target ) {
            $host = preg_replace('/:hover/', '', CssSelectorMatcher::pseudoElementHost($target)['selector'] ?? $target);
            foreach ( $dom->getElementsByTagName('mark') as $mark ) {
                if ( CssSelectorMatcher::matches($mark, CssSelectorMatcher::parse($host))['matches'] ) {
                    $reached[$mark->textContent] = true;
                }
            }
        }
        return $selector . '{' . $body . '}';
    });
    if ( $expected !== array_keys($reached) ) {
        $failures[] = $case . ': ' . $declaration . ' reaches ' . json_encode(array_keys($reached)) . ' in ' . $result['serialized_blocks'];
    }
}

// A highlight its author left alone keeps the browser's own paint, and one with
// a rule per width or colour scheme has no inline paint that would outrank it.
$themed = 'mark{background:#ff0;color:#000}@media (prefers-color-scheme:dark){mark{background:#333;color:#fff}}';
foreach ( array( 'mark{position:relative}' => '<mark>', '.x{font-weight:700}' => '<mark class="x">', $themed => '<mark>' ) as $css => $mark ) {
    $markup = ( new HtmlTransformer() )->transform('<style>' . $css . '</style>' . sprintf($page, '<h1>Hello ' . $mark . 'word</mark></h1>'))->toArray()['serialized_blocks'];
    if ( ! str_contains($markup, 'word</mark>') || 1 === preg_match('/background|color:/', $markup) ) {
        $failures[] = $css . ' leaves the paint alone: ' . $markup;
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "Source mark author rules passed\n";
