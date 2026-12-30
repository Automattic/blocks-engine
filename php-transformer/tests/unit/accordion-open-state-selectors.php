<?php
declare(strict_types=1);

/**
 * `details[open]` is the state of a source accordion row. core/accordion saves
 * the row as a `<div>` whose open state is the `is-open` class, so author rules
 * reading `[open]` must follow that class, on load and after each click.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$row = static fn (string $name, string $open = '', string $summary = ''): string =>
    '<details class="item"' . $open . '><summary class="title"><span>' . $name . '?</span>' . $summary . '</summary><div class="con"><p>' . $name . '</p></div></details>';
$group = static fn (string $summary = '', string $open = ' open'): string => '<div class="faq">' . $row('One', $open, $summary) . $row('Two', '', $summary) . '</div>';
$lone = '<p>Intro</p><section>' . $row('Lone') . '</section>';
$icon = '<span class="icon"><i class="plus">+</i><i class="minus">-</i></span>';
$H = ':where(.wp-block-accordion-heading)>:where(.wp-block-accordion-heading__toggle)>:where(.wp-block-accordion-heading__toggle-title)';

// name => [css, html, needles the stylesheet holds, needles it must not hold]
$cases = array(
    'reduced case' => array(
        '.item:not([open]) .con{display:none}.item[open] .con{padding:4px}.con{display:flex}', $group(),
        array('.item:not(.is-open) .con{display:none}', '.item.is-open .con{padding:4px}', '.con{display:flex}'), array('[open]'),
    ),
    'no row open at capture' => array(
        '.item:not([open]) .con{display:none}.item[open] .con{padding:4px}', $group('', ''),
        array('.item:not(.is-open) .con{display:none}', '.item.is-open .con{padding:4px}'), array('[open]'),
    ),
    'summary paint follows the state on every row' => array(
        '.title{color:blue}.item[open]>.title{color:red}', $group(),
        array('__toggle[aria-expanded="true"]{color:red}', '__toggle{padding:0;color:blue;'), array('[open]', '__toggle{padding:0;color:red;'),
    ),
    'summary icon' => array(
        '.item[open]>.title .icon .plus{display:none}', $group($icon),
        array('.item.is-open>' . $H . ':not(.be-c-0) .icon .plus'), array('[open]', ',:where(mark['),
    ),
    'accordion and lone details share the class' => array(
        '.item:not([open]) .con{display:none}.item[open] .con{padding:4px}', $group() . $lone,
        array('.item:not([open],.is-open) .con{display:none}', '.item:is([open],.is-open) .con{padding:4px}'), array(),
    ),
    'lone details alone' => array(
        '.item:not([open]) .con{display:none}.item[open] .con{padding:4px}', $lone,
        array('.item:not([open]) .con{display:none}', '.item[open] .con{padding:4px}'), array('.is-open'),
    ),
    'details type' => array(
        'details[open] .con{padding:4px}details:not([open])>*:not(summary){display:none}', $group(),
        array(':is(details,:where(.wp-block-accordion-item)).is-open .con{padding:4px}', ':not(.is-open)>*:not(summary):not(:where(.wp-block-accordion-heading,.wp-block-accordion-heading *)){display:none}'), array('[open]'),
    ),
    // Rules without a state reach the answer through the row too (#7870).
    'answer reached through the details type' => array(
        '.faq details>p{margin:0 38px 0 50px}details h4{color:green}details span{letter-spacing:1px}',
        '<div class="faq"><details open><summary><span>One</span>?</summary><p>Answer</p><h4>Sub</h4></details><details><summary>Two?</summary><p>Answer</p></details></div>',
        array(',.faq :is(details,:where(.wp-block-accordion-item))>:where(.wp-block-accordion-panel)>:where(.blocks-engine-source-p-', ':is(details,:where(.wp-block-accordion-item)) h4', ':is(details,:where(.wp-block-accordion-item)) span:not(:where(.wp-block-accordion-heading__toggle,'), array(),
    ),
    'answer reached through the row class' => array('.item>.con{padding:4px}', $group(), array('.item>:where(.wp-block-accordion-panel)>.con{padding:4px}'), array()),
    'only a lone details' => array('details>.con{padding:4px}', $lone, array('details>.con{padding:4px}'), array('.wp-block-accordion')),
    'pseudo-element' => array('.item[open] .con:after{content:"x"}', $group(), array('.item.is-open .con:after{content:"x"}'), array('[open]')),
    'child of the row, now in the panel' => array(
        '.item:not([open])>.con{display:none}', $group(), array('.item:not(.is-open)>:where(.wp-block-accordion-panel)>.con{display:none}'), array('[open]'),
    ),
    'state inside another function' => array('.faq:has(.item[open]) .con{padding:4px}.faq:has(dialog[open]){color:green}', $group(), array('.faq:has(.item:is([open],.is-open)) .con{padding:4px}', '.faq:has(dialog[open]){color:green}'), array()),
    'media condition' => array('@media (max-width:600px){.item[open] .con{padding:4px}}', $group(), array('.item.is-open .con{padding:4px}'), array('[open]')),
    'other open attributes' => array(
        'dialog[open]{color:green}.modal[open] p{color:green}.item[open="x"] .con{color:blue}', $group() . '<dialog class="modal" open><p>Hi</p></dialog>',
        array('dialog[open]{color:green}', '.modal[open] ', '.item[open="x"] .con{color:blue}'), array('.is-open'),
    ),
);
foreach ( $cases as $name => [$css, $html, $present, $absent] ) {
    $result = ( new HtmlTransformer() )->transform('<style>' . $css . '</style><main>' . $html . '</main>')->toArray();
    $output = implode("\n", array_map(static fn (array $asset): string => 'css' === ( $asset['kind'] ?? '' ) ? (string) ( $asset['content'] ?? '' ) : '', $result['assets'] ?? array()));
    foreach ( array( array($present, true), array($absent, false) ) as [$needles, $expected] ) {
        foreach ( $needles as $needle ) {
            if ( $expected === str_contains($output, $needle) ) continue;
            ++$failures;
            fwrite(STDERR, 'FAIL: ' . $name . ': the stylesheet ' . ( $expected ? 'holds ' : 'must not hold ' ) . $needle . "\n" . $output . "\n");
        }
    }
}

// A box the open state changes stays in the cascade: an inline value taken
// from the captured state would hold it on that row and off the others.
$result = ( new HtmlTransformer() )->transform('<style>.item{padding:10px;border:1px solid red}.item[open]{padding-bottom:30px}</style><main>' . $group() . '</main>')->toArray();
$blocks = (string) $result['serialized_blocks'];
if ( str_contains($blocks, 'padding') || 2 !== substr_count($blocks, 'style="border') ) {
    ++$failures;
    fwrite(STDERR, 'FAIL: only the box the state leaves alone is stated on the row: ' . $blocks . "\n");
}

// Nor is the captured state frozen into a panel's content or a row's heading.
$note = str_replace('</p></div>', ' <span class="note">n</span></p></div>', $group());
$result = ( new HtmlTransformer() )->transform('<style>.item:not([open]) .note{display:none}.item[open]>.title{font-weight:700}</style><main>' . $note . '</main>')->toArray();
$blocks = (string) $result['serialized_blocks'];
if ( str_contains($blocks, 'display:none') || str_contains($blocks, 'font-weight') ) {
    ++$failures;
    fwrite(STDERR, 'FAIL: the captured state is not frozen inline: ' . $blocks . "\n");
}

if ( 0 < $failures ) exit(1);
echo "accordion open state selectors ok\n";
