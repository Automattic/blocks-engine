<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A search form can carry a second submit that only repeats its button for the
// source script: hidden from assistive technology and out of the tab order.
// core/search has one button, so the repeat must not keep the form off it,
// whether or not capture saw the form open (a closed menu renders none of it).
$state = static fn (string $type, string $value): string => ' data-blocks-engine-capture-native-control-state=\'{"version":1,"kind":"input","rendered":false,"type":"' . $type . '","value":"' . $value . '","defaultValue":"' . $value . '","checked":false,"defaultChecked":false,"indeterminate":false}\'';
$button = '<button type="submit" aria-label="Find"><svg class="icon-search" viewBox="0 0 9 9"><path d="M0 0h9v9z"/></svg></button>';
$repeat = '<input type="submit" tabindex="-1" aria-hidden="true" value="Find"%s>';
$blocks = static function (string $controls, string $inputState = ''): string {
    $html = '<header><form role="search" action="/search"><div><input type="search" name="q" placeholder="Find bread"' . $inputState . '></div>' . $controls . '</form></header>';
    return (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
};
$native = static fn (string $markup): bool => 1 === substr_count($markup, '<!-- wp:search ') && ! str_contains($markup, 'wp:custom/');

foreach (array(
    'no capture record' => $blocks($button . sprintf($repeat, '')),
    'closed menu, nothing rendered' => $blocks($button . sprintf($repeat, $state('submit', 'Find')), $state('search', '')),
    'repeat before the button' => $blocks(sprintf($repeat, '') . $button),
) as $case => $markup) {
    if (! $native($markup)) throw new RuntimeException("$case: the form is not one core/search\n$markup");
    if (! str_contains($markup, '"buttonText":"Find"') || ! str_contains($markup, '"buttonUseIcon":true')) throw new RuntimeException("$case: the visible button is not the search button\n$markup");
}

// A submit that visitors can reach, or that sends something of its own, is not a repeat.
foreach (array(
    'reachable second submit' => '<input type="submit" value="Find in shop">',
    'focusable second submit' => '<input type="submit" aria-hidden="true" value="Find">',
    'second submit with a value' => sprintf($repeat, ' name="scope"'),
    'second submit with a target' => sprintf($repeat, ' formaction="/shop"'),
    'second submit with other text' => '<input type="submit" tabindex="-1" aria-hidden="true" value="Reset">',
) as $case => $second) {
    if ($native($blocks($button . $second))) throw new RuntimeException("$case: a distinct submit was dropped");
}
// The only submit stays the button, even when it is hidden.
$only = $blocks(sprintf($repeat, ''));
if (! $native($only) || ! str_contains($only, '"buttonText":"Find"')) throw new RuntimeException("only submit: lost\n$only");

echo "Search duplicate hidden submit passed.\n";
