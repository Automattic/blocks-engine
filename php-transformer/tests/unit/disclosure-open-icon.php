<?php
declare(strict_types=1);

// A collapsible section whose title icon the source replaces when it opens:
// the capture records both icons, the page holds one. The core/details keeps
// the page's icon in its summary, as an image the editor keeps when the title is
// edited, and CSS paints each state's artwork in its box.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail) use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$detail}\n");
};

$svg = static fn (string $path, string $attributes = ' fill="currentColor"'): string => '<svg viewBox="0 0 15 15" width="15" height="15"' . $attributes . '><g id="shape"><path d="' . $path . '"/></g></svg>';
$plus = 'M7 2h1v5h5v1H8v5H7V8H2V7h5z';
$minus = 'M2 7h11v1H2z';
$section = static fn (string $icon, bool $open = false, string $title = 'Delivery', string $id = 'panel-a', string $before = ''): string => '<button type="button" class="toggle" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . $id . '" ' . CaptureEvidence::COMPONENT_DISCLOSURE . '="0">' . $before . '<h2 class="title">' . $title . '</h2><div class="icon">' . $icon . '</div></button>'
    . '<div id="' . $id . '" style="' . ($open ? 'height:auto' : 'height:0;overflow:hidden') . '" aria-hidden="' . ($open ? 'false' : 'true') . '"><div style="' . ($open ? '' : 'display:none') . '"><p>Text of ' . $title . '</p></div></div>';
$list = static fn (string ...$sections): string => '<ul class="sections"><li class="section">' . implode('</li><li class="section">', $sections) . '</li></ul>';
$box = static fn (string $section): string => '<div class="section">' . $section . '</div>';
/** @param list<array{string, string}> $observed The closed and the open HTML of each captured section. */
$compile = static function (string $content, array $observed, string $initial = 'closed'): array {
    $url = 'https://example.test/product/';
    $components = array_map(static fn (array $states): array => array(
        'kind' => 'disclosure', 'status' => 'captured', 'initial' => $initial, 'selector' => 'body > button', 'panel' => 'body > div',
        'states' => array(array('id' => 'closed', 'html' => $states[0]), array('id' => 'open', 'html' => $states[1])),
    ), $observed);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        'website/index.html' => '<!doctype html><html><head><style>.sections{padding:0}.section{list-style:none;color:#333}.toggle{display:flex;width:100%;padding:0;border:0;background:transparent;color:#333}.title{flex:1}</style></head><body><main><h1>Product</h1>' . $content . '</main></body></html>',
        'capture-receipt.json' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => $url, 'path' => 'website/index.html')))),
        'interaction-states.json' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, 'pages' => array(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, 'sourceUrl' => $url, 'components' => $components)))),
    )))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'];
    $css = '';
    foreach ($plan['writes'] as $write) {
        if (str_ends_with((string) ($write['path'] ?? $write['target'] ?? ''), '.css') || str_contains((string) json_encode($write), 'wp-block-')) $css .= $write['canonical_payload'] ?? $write['payload']['data'] ?? '';
    }

    return array(
        implode('', array_map(static fn (array $page): string => (string) ($page['canonical_block_markup'] ?? $page['block_markup'] ?? ''), $plan['pages'])),
        $css,
        (string) (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'],
    );
};
/** The declarations of the first rule whose selector ends as given. */
$rule = static fn (string $css, string $selector): string => 1 === preg_match('/\.wp-block-details\.blocks-engine-disclosure-summary-[a-f0-9]+' . preg_quote($selector, '/') . '\{([^}]*)\}/', $css, $match) ? rawurldecode($match[1]) : '';

$closed = $section($svg($plus));
$swap = array(array($closed, $section($svg($minus), true)));
foreach (array('in a list' => $list($closed), 'outside a list' => $box($closed)) as $case => $content) {
    [$markup, $css, $validity] = $compile($content, $swap);
    $open = $rule($css, '[open]>summary :is(svg,img)');
    $assert(str_contains($open, $minus) && ! str_contains($open, $plus), "{$case}: the open section paints the open icon", $css);
    $assert('display:none' === $rule($css, '[open]>summary :is(svg,img)>*'), "{$case}: the open section hides the closed icon", $css);
    $assert(str_contains($rule($css, ':not([open])>summary :is(svg,img)'), $plus), "{$case}: the closed section paints the closed icon", $css);
    // Text colour, so the icon follows it as the source's does.
    $assert(str_starts_with($open, 'background:currentColor;') && str_contains($open, ';mask:url("data:image/svg+xml,'), "{$case}: a currentColor icon stays in the text colour", $open);
    $assert(! preg_match('/(?:^|;)(?:width|height|margin)/', (string) preg_replace('/<svg.*?<\/svg>/', '', $open)), "{$case}: the icon keeps its box", $open);
    $assert(1 === preg_match('/<summary><span [^>]*><h2 class="title">Delivery<\/h2><div class="icon"><img [^>]*alt=""[^>]*><\/div><\/span><\/summary>/', $markup) && ! str_contains($markup, '<svg') && 1 === substr_count($markup, '>Delivery<'), "{$case}: the summary keeps one title and one icon the editor can hold", $markup);
    $assert(! str_contains($markup, $minus) && ! str_contains($markup, 'disclosure-icon-') && ! str_contains($markup, '<!-- wp:html') && 'pass' === $validity, "{$case}: nothing is added to the block", $markup);
}

// An icon in colours of its own is painted in them.
$colored = static fn (string $path): string => $svg($path, ' fill="#c00"');
$compiled = $compile($box($section($colored($plus))), array(array($section($colored($plus)), $section($colored($minus), true))));
$open = $rule($compiled[1], '[open]>summary :is(svg,img)');
$assert(str_starts_with($open, 'background:url("data:image/svg+xml,') && str_contains($open, $minus) && str_contains($open, '#c00') && ! str_contains($open, 'mask') && '' === $rule($compiled[1], ':not([open])>summary :is(svg,img)'), 'a coloured icon keeps its colours', $open);

// Another icon in the title stays as it is.
$star = $svg('M7 1l6 12H1z');
$css = $compile($box($section($svg($plus), false, 'Delivery', 'panel-a', $star)), array(array($section($svg($plus), false, 'Delivery', 'panel-a', $star), $section($svg($minus), true, 'Delivery', 'panel-a', $star))))[1];
$assert(str_contains($rule($css, '[open]>summary>*>:nth-child(3)>:nth-child(1)'), $minus) && '' === $rule($css, '[open]>summary :is(svg,img)'), 'only the icon that changes is replaced', $css);

// A page saved with the section open holds the open icon.
[$markup, $css] = $compile($box($section($svg($minus), true)), $swap, 'open');
$assert(str_contains($rule($css, ':not([open])>summary :is(svg,img)'), $plus) && str_contains($rule($css, '[open]>summary :is(svg,img)'), $minus), 'a section saved open paints the closed icon once closed', $css);

// Nothing changes for a section whose icon stays, or whose open icon is not known for certain.
$unknown = $compile($box($closed), array());
$assert(1 === substr_count($unknown[0], '<!-- wp:details') && str_contains($unknown[0], '<svg') && ! str_contains($unknown[1], '[open]>summary'), 'an unobserved section paints no open icon', $unknown[1]);
$others = array(
    'an icon that stays' => array(array($closed, $section($svg($plus), true))),
    'another section observed' => array(array($section($svg($plus), false, 'Returns'), $section($svg($minus), true, 'Returns'))),
    'an icon that is gone when open' => array(array($closed, $section('', true))),
    'observations that disagree' => array($swap[0], array($closed, $section($svg('M1 1h2v2z'), true))),
);
foreach ($others as $case => $observed) {
    $result = $compile($box($closed), $observed);
    $assert($unknown === $result, "{$case}: the section stays as it was", $result[0] . $result[1]);
}

// Several sections in one list are an accordion, whose own icon slot follows the state.
$returns = $section($svg($plus), false, 'Returns', 'panel-b');
[$markup, $css] = $compile($list($closed, $returns), array(...$swap, array($returns, $section($svg($minus), true, 'Returns', 'panel-b'))));
$slots = preg_match('/\[aria-expanded="true"\]>\.wp-block-accordion-heading__toggle-icon\{([^}]*)\}/', $css, $match) ? rawurldecode($match[1]) : '';
$assert(2 === substr_count($markup, '<!-- wp:accordion-item') && str_contains($slots, $minus) && ! str_contains($slots, $plus), 'an open accordion item shows the open icon', $css);

if (0 < $failures) exit(1);
fwrite(STDOUT, "disclosure open icon tests: passed\n");
