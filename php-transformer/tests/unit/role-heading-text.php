<?php
declare(strict_types=1);

/**
 * A text-only element with `role="heading"` is a heading to assistive
 * technology, so it converts to core/heading at its `aria-level`, not to a
 * paragraph. The source element was no `h1`-`h6`: heading defaults and the
 * site's own `h1` rules must not reach the block, while every rule that
 * matched the source element still must.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};
$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html, array())->toArray();
$css = static fn (array $result): string => implode("\n", array_column(
    array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')),
    'content'
));
$page = static fn (string $element, string $style = '.t{font-size:40px}'): string => '<style>' . $style . '</style><main>' . $element . '<p>Body text</p></main>';

foreach ( array(
    'level 1' => array(' aria-level="1"', 1),
    'level 2' => array(' aria-level="2"', 2),
    'missing level' => array('', 2),
    'invalid level' => array(' aria-level="big"', 2),
    'zero level' => array(' aria-level="0"', 2),
    'level above 6' => array(' aria-level="9"', 6),
) as $case => list($attribute, $level) ) {
    foreach ( array( 'div', 'p' ) as $tag ) {
        $markup = $transform($page('<' . $tag . ' class="t" role="heading"' . $attribute . '>Rates</' . $tag . '>'))['serialized_blocks'];
        $assert(
            1 === preg_match('~<!-- wp:heading \{[^}]*"level":' . $level . '\b[^}]*\} --><h' . $level . ' class="wp-block-heading t [^"]*blocks-engine-synthetic-heading[^"]*">Rates</h' . $level . '>~', $markup),
            $case . ' on a ' . $tag . ' gives a core/heading of level ' . $level,
            $markup
        );
    }
}

$markup = $transform($page('<section><span class="t" role="heading" aria-level="3">Rates</span></section>'))['serialized_blocks'];
$assert(1 === preg_match('~<!-- wp:heading [^>]*--><h3 [^>]*>(?:<mark [^>]*>)?Rates(?:</mark>)?</h3>~', $markup), 'a span as a block gives a core/heading', $markup);

$markup = $transform($page('<div class="title" role="heading">Our <em>best</em> <a href="/rates">rates</a></div>'))['serialized_blocks'];
$assert(1 === preg_match('~<h2 class="wp-block-heading title [^"]*">Our <em>best</em> <a href="/rates">rates</a></h2>~', $markup), 'inline children stay in the one heading', $markup);

// The site's h1 rule never matched the div; `div.t` and `.t` did.
$result = $transform($page('<h1>Native</h1><div class="t" role="heading" aria-level="1">Rates</div>', 'h1{color:red;font-size:60px}.t{font-size:40px}div.t{letter-spacing:2px}'));
$styles = $css($result);
$assert(str_contains($styles, 'h1:not(:where(.blocks-engine-synthetic-heading)){color:red;font-size:60px}'), 'the site h1 rule skips the role heading', $styles);
$assert(1 === preg_match('/:where\(\.(blocks-engine-source-div-[a-z0-9-]+)\)[^{,]*\.t\{letter-spacing:2px\}/', $styles, $marker)
    && 1 === preg_match('~<h1 class="wp-block-heading t [^"]*\b' . preg_quote($marker[1] ?? '-', '~') . '\b~', $result['serialized_blocks']), 'div.t still matches the heading', $styles . $result['serialized_blocks']);
$assert(str_contains($result['serialized_blocks'], '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Native</h1>'), 'a native heading is unchanged', $result['serialized_blocks']);

// Heading defaults, the browser's and the theme's, give way to inheritance.
// WordPress prints the global styles' `h1` after this rule, so it needs more than one type's weight.
$reset = 'html :is(h1,h2,h3,h4,h5,h6):where(.wp-block-heading.blocks-engine-synthetic-heading)';
$assert(1 === preg_match('/' . preg_quote($reset, '/') . '\{[^}]*font-size:inherit;[^}]*font-weight:inherit;/', $styles), 'heading typography is neutral', $styles);
$assert(strpos($styles, $reset) < strpos($styles, '.t:not(') || strpos($styles, $reset) < strpos($styles, '.t{'), 'the neutral styles come before the author rules', $styles);
$assert(str_contains($styles, ':root :where(.wp-block-heading.blocks-engine-synthetic-heading:not(.blocks-engine-form-paragraph-frame)){margin-block-start:0;margin-block-end:0}'), 'a source without margins gains none', $styles);
$paragraph = $transform($page('<p class="t" role="heading">Rates</p>'));
$assert(str_contains($paragraph['serialized_blocks'], 'blocks-engine-form-paragraph-frame')
    && str_contains($css($paragraph), ':root :where(.blocks-engine-form-paragraph-frame){margin-block-start:1em;margin-block-end:1em}'), 'a source paragraph keeps its own margins', $css($paragraph));

// Author layers lose to unlayered theme styles without the unlayered bridge.
$layered = $css($transform($page('<div class="t" role="heading">Rates</div>', '@layer base,u;@layer u{.t{font-size:40px}}')));
$assert(1 === preg_match('/\}' . preg_quote($reset, '/') . '\{[^}]*font-size:revert-layer;/', $layered), 'layered author rules win over the theme heading styles', $layered);

// Elements that hold blocks, and native headings, convert as they did.
foreach ( array(
    '<div class="t" role="heading" aria-level="1"><p>Rates</p></div>' => '<!-- wp:group {"className":"t"} --><div class="wp-block-group t"><!-- wp:paragraph --><p>Rates</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
    '<h3 class="t">Rates</h3>' => '<!-- wp:heading {"className":"t","level":3} --><h3 class="wp-block-heading t">Rates</h3><!-- /wp:heading -->',
) as $element => $expected ) {
    $markup = $transform($page($element))['serialized_blocks'];
    $assert(str_contains($markup, $expected), 'unchanged: ' . $element, $markup);
}

$first = $transform($page('<div class="t" role="heading" aria-level="1">Rates</div>'))['serialized_blocks'];
$again = $transform((string) preg_replace('/<!--.*?-->/s', '', $first))['serialized_blocks'];
$assert(1 === preg_match('~<h1 class="wp-block-heading t [^"]*blocks-engine-synthetic-heading~', $again), 'a second import of the saved heading keeps its marker', $again);

if ( $failures > 0 ) {
    fwrite(STDERR, $failures . ' failure(s), ' . $passes . ' passed' . PHP_EOL);
    exit(1);
}
echo 'role-heading-text: ' . $passes . ' assertions passed' . PHP_EOL;
