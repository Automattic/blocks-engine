<?php
declare(strict_types=1);

/**
 * #8427: two wrappers that add a block level and nothing a neighbour cannot
 * hold.
 *
 * - A `div` that only caps and centres its section's content folds into the
 *   section, whose inline padding leaves the same content box at each width.
 * - It stays when it paints, is named, is a grid, contains margins, caps
 *   without centring, sits in an inset section, or when a rule reads its level.
 * - A flex row of one SVG icon and one plain label is one paragraph with an
 *   inline image, as the same `<p>` row is. Any other row stays a group.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

function rcl_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "redundant-content-levels: {$message}\n");
        exit(1);
    }
}

/** @return array{markup: string, css: string, depth: int} */
function rcl_compile(string $css, string $section): array
{
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body><main><h1>Title</h1>' . $section . '</main></body></html>')->toArray();
    $depth = static function (array $blocks) use (&$depth): int {
        $deepest = 0;
        foreach ($blocks as $block) $deepest = max($deepest, 1 + $depth($block['innerBlocks'] ?? array()));
        return $deepest;
    };

    return array('markup' => $result['serialized_blocks'], 'css' => (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'depth' => $depth($result['blocks']));
}

$reset = '*,:after,:before{box-sizing:border-box;margin:0;padding:0;border:0 solid}';
$band = '.band{padding:112px 0;border-top:1px solid #ccc;background:#fffdf8}';
$wrap = '.wrap{width:min(1180px,100% - 64px);margin:0 auto}';
$phone = '@media (width<=560px){.wrap{width:calc(100% - 36px)}}';
$html = '<section class="band" id="shop"><div class="wrap"><h2>Pieces</h2><p>First line.</p><p>Second line.</p></div></section>';

$folded = rcl_compile($reset . $band . $wrap . $phone, $html);
rcl_assert(! preg_match('/class="[^"]*\bwrap\b/', $folded['markup']), 'the centred measure is no block of its own');
rcl_assert(1 === preg_match('/<section[^>]*\bid="shop"[^>]*class="[^"]*\bband\b|<section[^>]*class="[^"]*\bband\b[^>]*/', $folded['markup']), 'the section keeps its element and class');
rcl_assert(str_contains($folded['css'], 'padding-right:max(50% - 590px,32px);padding-left:max(50% - 590px,32px)'), 'the cap and its gutter are the section\'s inline padding');
rcl_assert(str_contains($folded['css'], '{padding-right:18px;padding-left:18px}'), 'a breakpoint restates its own gutter');

$gutter = rcl_compile('.band{padding:80px 0;background:#e8f3ee}.wrap{max-width:72rem;margin:0 auto;padding:0 32px}', $html);
rcl_assert(! preg_match('/class="[^"]*\bwrap\b/', $gutter['markup']) && str_contains($gutter['css'], 'padding-right:max(32px,50% - 36rem)'), 'a maximum width with its own gutter folds too');

// A section without a background keeps its padding as native block attributes,
// saved inline: its zero sides must not win over the measure's inset.
foreach ( array( '.band{padding:80px 0}', 'section{padding:clamp(3rem,6vw,5rem) 0}' ) as $padding ) {
    $native = rcl_compile($padding . '.wrap{max-width:72rem;margin:0 auto;padding:0 32px}', $html);
    rcl_assert(! preg_match('/class="[^"]*\bwrap\b/', $native['markup']), 'the measure folds into a section with native padding: ' . $padding);
    rcl_assert(! preg_match('/<section[^>]*style="[^"]*padding(?:-left|-right)?:/', $native['markup']), 'no inline side padding overrides the inset: ' . $padding);
}

$cases = array(
    'a painted wrap' => array($reset . $band . $wrap . '.wrap{background:#eee}', $html),
    'a wrap that is a grid' => array($reset . $band . $wrap . '.wrap{display:grid;gap:20px}', $html),
    'a wrap that contains its margins' => array($reset . $band . $wrap . '.wrap{display:flow-root}', $html),
    'a positioned wrap' => array($reset . $band . $wrap . '.wrap{position:relative}', $html),
    'a wrap that is not centred' => array($reset . $band . '.wrap{max-width:1180px}', $html),
    'a wrap with a fixed width' => array($reset . $band . '.wrap{width:1180px;margin:0 auto}', $html),
    'a named wrap' => array($reset . $band . $wrap, str_replace('class="wrap"', 'class="wrap" id="pieces"', $html)),
    'an inset section' => array($reset . '.band{padding:112px 24px}' . $wrap, $html),
    'a measure in a non-width condition' => array($reset . $band . $wrap . '@media (orientation:landscape){.wrap{width:80%}}', $html),
    'a wrap whose level a rule reads' => array($reset . $band . $wrap . '.wrap>p{color:#345}', $html),
);
foreach ($cases as $case => [$css, $section]) {
    rcl_assert(1 === preg_match('/class="[^"]*\bwrap\b/', rcl_compile($css, $section)['markup']), $case . ' stays');
}

$tag = '.tag{display:inline-flex;align-items:center;gap:8px;font-size:10px}';
$icon = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#234"><path d="M3 12h18"/></svg>';
$row = static fn (string $inner, string $attrs = ''): string => '<section><h2>Row</h2><div class="tag"' . $attrs . '>' . $inner . '</div></section>';

$label = rcl_compile($tag, $row($icon . '<span>New in</span>'));
rcl_assert(1 === preg_match('/<p class="[^"]*\btag\b[^"]*"><img\b[^>]*><span>New in<\/span><\/p>/', $label['markup']), 'an icon and its label are one paragraph');
rcl_assert(! str_contains($label['markup'], 'wp:image'), 'the icon is no block of its own');

foreach (array(
    'two labels' => $row($icon . '<span>New in</span><span>Today</span>'),
    'a photo' => $row('<img src="https://example.com/a.jpg" alt="Person" width="40" height="40"><span>Name</span>'),
    'a linked label' => $row($icon . '<span><a href="/a">New in</a></span>'),
    'a named row' => $row($icon . '<span>New in</span>', ' id="tag"'),
) as $case => $section) {
    rcl_assert(! preg_match('/<p class="[^"]*\btag\b[^"]*blocks-engine-source-box-paragraph[^"]*"><img/', rcl_compile($tag, $section)['markup']), $case . ' does not become an icon paragraph');
}

foreach (array('div', 'p') as $element) {
    $fixed = rcl_compile($tag . 'svg{flex-shrink:0}', '<' . $element . ' class="tag">' . $icon . '<span>New in</span></' . $element . '>');
    rcl_assert(1 === preg_match('/:where\(\.be-inline-geometry-\w+\)\{flex-shrink:0;?\}/', $fixed['css']), "an icon in a $element row keeps the flex item its tag states");
}
$tagRule = rcl_compile($tag . '.tag svg{opacity:.5}', $row($icon . '<span>New in</span>'));
rcl_assert(str_contains($tagRule['markup'], 'wp:image'), 'an icon styled through its tag beyond its size stays a block that takes the style');

$chain = '<section class="band"><div class="wrap"><article class="card"><h3>Item</h3><div class="shot"><div class="tag">' . $icon . '<span>New in</span></div><em>Note</em></div></article><article class="card"><h3>Other</h3><p>Text</p></article></div></section>';
rcl_assert(rcl_compile($reset . $band . $wrap . $tag . '.card{border:1px solid #ccc}.shot{display:flex;background:#eee}', $chain)['depth'] <= 5, 'the card chain is main, section, card, frame and label');

echo "redundant-content-levels: ok\n";
