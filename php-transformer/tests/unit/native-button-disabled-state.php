<?php
declare(strict_types=1);

/**
 * A source button disabled at rest, outside any form, stays an editable
 * core/button whose control publishes `disabled`, so the author's `:disabled`
 * rules paint it (Automattic/blocks-engine#10031). A control the engine
 * operates itself never ships disabled: nothing would enable it again.
 */

$fixture = require __DIR__ . '/native-button-disabled-state-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

if (in_array('--json', $argv, true)) {
    unset($fixture['publish']);
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
    exit(0);
}

$failures = 0;
$assertions = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures, &$assertions): void {
    ++$assertions;
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$context}\n");
};

$markup = $fixture['markup'];
$assert(5 === substr_count($markup, '<!-- wp:button ') && !str_contains($markup, 'wp:html'), 'every button stays a native core/button', $markup);
$assert(1 !== preg_match('/<button\b[^>]*\sdisabled/', $markup), 'the saved markup stays what core/button saves', $markup);
foreach (array('Previous' => true, 'Next step' => true, 'Start over' => false, 'Archive' => true, 'Browse' => false) as $label => $disabled) {
    $found = preg_match('/<div class="wp-block-button\b([^>]*)><button\b([^>]*)>' . $label . '<\/button>/', $fixture['published'], $button);
    $assert(1 === $found && $disabled === str_contains($button[2], ' disabled'), $label . ($disabled ? ' publishes' : ' does not publish') . ' disabled on its control', $fixture['published']);
    $assert(1 === $found && !str_contains($button[1], ' disabled'), $label . ' leaves the wrapper alone', $fixture['published']);
}
$linked = str_replace('<button type="button"', '<a href="/next"', $markup);
$assert($linked !== $markup && 1 !== preg_match('/<a\b[^>]*\sdisabled/', $fixture['publish']($linked)), 'a link an author gives the button makes it usable');

preg_match_all('/([^{}]*)\{opacity:\.(?:45|3)\b/', $fixture['styles'], $dimmed);
$assert(2 === count($dimmed[1]) && array() === preg_grep('/wp-block-button__link\):is\(:disabled,/', $dimmed[1], PREG_GREP_INVERT), 'the disabled look lands on the control only, so opacity applies once', implode("\n", $dimmed[1]));

// Controls something enables or operates keep rendering enabled.
$transform = static fn(string $body): string => (string) ((new HtmlTransformer())->transform('<!doctype html><html><head><style>.go{background:#123456;color:#fff;padding:8px}</style></head><body><main>' . $body . '</main></body></html>')->toArray()['serialized_blocks'] ?? '');
$recorded = '"disabled":""';
$plain = '<button class="go" type="button" disabled>Go</button>';
$assert(str_contains($transform($plain), $recorded), 'control: a plain disabled button records its state', $transform($plain));
$choices = htmlspecialchars((string) json_encode(array('states' => array(array('selectedIndex' => 0, 'bindings' => array())))), ENT_QUOTES);
$operated = array(
    'a form submit' => '<form action="/go"><button class="go" type="submit" disabled>Go</button></form>',
    'a control of a form elsewhere' => '<button class="go" type="submit" form="f" disabled>Go</button>',
    'a dialog trigger' => '<button class="go" type="button" id="opener" disabled>Go</button><dialog data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener"><p>Open</p></dialog>',
    'a dialog close control' => '<button id="opener" type="button">Write</button><dialog id="panel" data-blocks-engine-capture-dialog-panel="panel"><button class="go" type="button" disabled>Close</button><h3>Write</h3><p>We reply.</p></dialog>',
    'a tab trigger' => '<button class="go" type="button" data-blocks-engine-tab-trigger="t" disabled>Go</button>',
    'a collection filter' => '<button class="go" type="button" data-blocks-engine-collection-choice="0" disabled>Go</button>',
    'a disclosure control' => '<button class="go" type="button" aria-expanded="false" disabled>Go</button>',
    'a captured choice' => '<div data-blocks-engine-choice-group="true" data-blocks-engine-choice-config="' . $choices . '"><button class="go" type="button" disabled>Go</button></div>',
    'a copy control' => '<pre id="snippet"><code>npm install seeds</code></pre><button class="go copy-button" type="button" data-clipboard-text="npm install seeds" disabled>Copy</button>',
);
foreach ($operated as $name => $body) {
    $result = $transform($body);
    $assert(1 === preg_match('/>(?:Go|Close|Copy)</', $result), $name . ' is converted', $result);
    $assert(!str_contains($result, $recorded), $name . ' does not ship disabled', $result);
}
$assert(str_contains($transform($operated['a copy control']), 'blocksEngineCopy'), 'the copy control is the reproduced one', $transform($operated['a copy control']));

if (0 < $failures) exit(1);
echo "Native button disabled state: {$assertions} assertions passed\n";
