<?php
declare(strict_types=1);

/**
 * A captured choice group whose only evidence is inline in the imported HTML
 * (Automattic/blocks-engine#2826): the producer marks the group and its
 * choices and ships one choice runtime holding each choice's transition.
 * A scrolled row is also covered as importers send it: with the capture's
 * interaction report, and with scripts dropped by their script policy.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ($condition) { ++$passes; return; }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
};

$labels = array('Small', 'Medium', 'Large', 'Extra large');
$group = static function (?int $selected) use ($labels): string {
    $buttons = '';
    foreach ($labels as $index => $label) {
        $pressed = $index === $selected ? 'true' : 'false';
        $buttons .= '<button type="button" class="size" aria-pressed="' . $pressed . '" data-blocks-engine-capture-choice-index="' . $index . '">' . $label . '</button>';
    }
    return '<div role="group" aria-label="Size" class="sizes">' . $buttons . '</div>';
};
$page = static function (array $configs) use ($group): string {
    $runtime = str_replace('var configs=[];', 'var configs=' . str_replace('<', '\u003c', (string) json_encode($configs, JSON_UNESCAPED_SLASHES)) . ';', trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-choice-runtime.js')));
    $source = str_replace('<div role="group"', '<div data-blocks-engine-capture-choice-group="0" role="group"', $group(null));
    return '<html><head><script data-blocks-engine-capture-choice-runtime="true">' . $runtime . '</script></head><body><main><h1>Order</h1>' . $source . '</main></body></html>';
};
$compile = static fn(string $html): array => (new ArtifactCompiler())->compile(array(
    'site' => array('name' => 'Inline Choice Site', 'slug' => 'inline-choice-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(array('path' => 'website/index.html', 'content' => $html)),
))->toArray();
$transitions = array();
foreach (array_keys($labels) as $index) {
    $transitions[(string) $index] = $group($index);
}

$result = $compile($page(array(array('transitions' => $transitions))));
$markup = (string) ($result['serialized_blocks'] ?? '');
$companion = array_values(array_filter($result['source_reports']['companion_plugin_payload']['blocks'] ?? array(), static fn(array $block): bool => 'captured-choice-group' === ($block['name'] ?? null)));
$writes = array_column($result['source_reports']['wordpress_site_plan']['writes'] ?? array(), null, 'target_path');
$viewJs = (string) ($writes['functions.php']['payload']['data'] ?? '');
$config = array();
$shell = null;
preg_match_all('/<!-- wp:group (.*?) -->/', $markup, $groups);
foreach ($groups[1] as $json) {
    $attrs = json_decode($json, true);
    if (isset($attrs['metadata']['blocksEngineChoiceGroup'])) {
        $shell = $attrs['metadata']['blocksEngineChoiceGroup'];
        $config = json_decode($shell['attributes']['data-blocks-engine-choice-config'], true);
    }
}
$diagnostics = (string) json_encode($result['source_reports'] ?? array());
$assert(1 === ($result['source_reports']['captured_interactions']['projected_choice_group_count'] ?? null), 'the inline choice group is projected');
$assert(! str_contains($markup, 'inline-choice-site/captured-choice-group') && null !== $shell && array() === $companion, 'the inline choice group is a core Group with captured behavior, not a companion block');
$assert(str_contains($markup, 'class="wp-block-group sizes"'), 'the saved container uses canonical core Group markup');
$assert('Size' === ($shell['attributes']['aria-label'] ?? null), 'the core Group retains the authored accessible label in its runtime shell');
$assert(1 === substr_count($viewJs, "add_filter( 'render_block_core/group'"), 'the public site plan installs one shared choice shell renderer');
$assert(! str_contains($markup, 'wp:html') && ! str_contains($markup, 'core/html'), 'the inline choice group is not frozen as raw HTML');
$assert(4 === substr_count($markup, '<!-- wp:button ') && str_contains($markup, '>Extra large</button>'), 'the four choices stay editable button blocks');
$assert(! str_contains($markup, 'data-blocks-engine-capture-choice') && ! str_contains($markup, 'configFor'), 'capture markers and the producer runtime do not ship');
$assert(! str_contains($diagnostics, 'runtime_dom_contract_fallback'), 'the consumed producer runtime is not a runtime-island fallback');
$assert(str_contains($viewJs, 'blocks-engine-choice-groups') && str_contains($viewJs, 'click') && str_contains($viewJs, 'keydown') && str_contains($viewJs, 'bindings'), 'the public site plan enqueues click and keyboard selection with bounded state bindings');
$assert(array(0, 1, 2, 3) === array_column($config['states'] ?? array(), 'selectedIndex'), 'every observed selection is carried to the companion behavior');
$pressed = array_map(static fn(array $state): array => array_map(static fn(array $binding): ?string => $binding['nodes'][0]['attributes']['aria-pressed'] ?? null, $state['bindings'] ?? array()), $config['states'] ?? array());
$assert(array(array('true', 'false', 'false', 'false'), array('false', 'true', 'false', 'false'), array('false', 'false', 'true', 'false'), array('false', 'false', 'false', 'true')) === $pressed, 'selecting a choice presses only that choice');

$truncated = $transitions;
unset($truncated['3']);
$invalid = $compile($page(array(array('transitions' => $truncated))));
$invalidMarkup = (string) ($invalid['serialized_blocks'] ?? '');
$assert(0 === ($invalid['source_reports']['captured_interactions']['projected_choice_group_count'] ?? 0), 'incomplete inline evidence is not projected');
$assert(! str_contains($invalidMarkup, 'inline-choice-site/captured-choice-group'), 'incomplete inline evidence keeps the current output');
$assert(str_contains((string) json_encode($invalid['source_reports'] ?? array()), 'captured_choice_group_incomplete'), 'incomplete inline evidence emits the projector diagnostic');

// Choices that scroll a row to one of its children move the native row; the
// companion browser check is captured-choice-group-scroller-browser.mjs.
$gallery = static function (?int $selected, string $device, string $children = '<figure class="slide"><img src="a.png" alt="First"></figure><figure class="slide"><img src="b.png" alt="Second"></figure>'): string {
    $dots = '';
    foreach (array(0, 1) as $index) $dots .= '<button type="button" aria-label="Photo ' . ($index + 1) . '" aria-current="' . ($index === ($selected ?? 0) ? 'true' : 'false') . '" data-blocks-engine-capture-choice-index="' . $index . '"></button>';
    $dots = '<div class="dots"' . (null === $selected ? ' data-blocks-engine-capture-choice-group="0"' : '') . '>' . $dots . '</div>';
    return null === $selected ? '<div class="photo ' . $device . '"><div class="row" tabindex="0" data-blocks-engine-capture-choice-scroller="0">' . $children . '</div>' . $dots . '</div>' : $dots;
};
$scrollPage = static fn (array $scrollChildren, string $copies): string => str_replace($group(null), '', preg_replace('#<main>.*</main>#s', '<main>' . $copies . '</main>', $page(array(array('transitions' => array('0' => $gallery(0, ''), '1' => $gallery(1, '')), 'scrollChildren' => $scrollChildren)))));
$bothCopies = $gallery(null, 'data-blocks-engine-capture-desktop-only') . $gallery(null, 'data-blocks-engine-capture-mobile-only');
// The report describes the same group. The page keeps only its markers when an
// importer's script policy removes the runtime before compilation.
require_once __DIR__ . '/../fixtures/captured-components.php';
$reported = static function (string $html, array $scrollChildren) use ($gallery): array {
    $address = 'body > main > div > div:nth-of-type(2)';
    $states = array_map(static fn (int $selected): array => array('status' => 'captured', 'kind' => 'choice-group', 'choiceGroup' => array(
        'group' => array('selector' => $address, 'tag' => 'div'),
        'choices' => array_map(static fn (int $index): array => array('index' => $index, 'selector' => $address . ' > button:nth-of-type(' . ($index + 1) . ')', 'tag' => 'button', 'value' => null), array(0, 1)),
        'transition' => array('selectedIndex' => $selected, 'selected' => array(null, null), 'html' => $gallery($selected, ''), 'htmlBytes' => strlen($gallery($selected, ''))),
        'replay' => 'activation-determined', 'restoration' => 'verified', 'coverage' => 'complete',
        'scroller' => array('selector' => 'body > main > div > div:nth-of-type(1)', 'tag' => 'div', 'children' => $scrollChildren),
    )), array(0, 1));
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components($states)))))),
    )))->toArray();
};
foreach (array(
    'runtime' => static fn (string $html, array $children): array => $compile($html),
    'runtime and report' => $reported,
    'report, scripts dropped' => static fn (string $html, array $children): array => $reported((string) preg_replace('#<script\b.*?</script>#s', '', $html), $children),
) as $evidence => $compileScrolled) foreach (array(
    'one gallery' => array(array(0, 1), $gallery(null, ''), 1),
    'one copy per viewport' => array(array(0, 1), $bothCopies, 2),
    'a child the row does not have' => array(array(0, 2), $bothCopies, 0),
) as $name => [$scrollChildren, $copies, $expected]) {
    $name .= " ({$evidence})";
    $scrolled = $compileScrolled($scrollPage($scrollChildren, $copies), $scrollChildren);
    $scrolledMarkup = (string) ($scrolled['serialized_blocks'] ?? '');
    preg_match_all('/<!-- wp:[a-z]+ (\{.*?\}) -->/', $scrolledMarkup, $matches);
    $metadata = array_column(array_map(static fn (string $json): array => json_decode($json, true), $matches[1]), 'metadata');
    $rows = array_column(array_column($metadata, 'blocksEngineRuntimeAttributes'), 'data-blocks-engine-choice-scroller');
    $scrollers = array_column(array_map(static fn (array $shell): array => json_decode($shell['attributes']['data-blocks-engine-choice-config'], true), array_column($metadata, 'blocksEngineChoiceGroup')), 'scroller');
    $assert(array_fill(0, $expected, '0') === $rows, "{$name}: each native row carries the key of the group that scrolls it");
    $focus = array_column(array_filter(array_column($metadata, 'blocksEngineRuntimeAttributes'), static fn (array $attributes): bool => isset($attributes['data-blocks-engine-choice-scroller'])), 'tabindex');
    $assert(array_fill(0, $expected, '0') === $focus, "{$name}: each scrolled row keeps its authored tabindex");
    $assert(array_fill(0, $expected, array('key' => '0', 'children' => array(0, 1))) === $scrollers, "{$name}: each group names the child every choice scrolls to");
    $assert(substr_count($copies, '<img') === substr_count($scrolledMarkup, '<!-- wp:image') && ! str_contains($scrolledMarkup, 'wp:html') && ! str_contains($scrolledMarkup, 'data-blocks-engine-capture-choice'), "{$name}: the photos stay core images and no capture marker ships");
}

// Elements outside the group that its choices change; the rendered behavior is
// checked in captured-choice-group-effects-browser.mjs.
$noted = static fn (string $device, array $texts): string => str_replace('<div class="row" tabindex="0" data-blocks-engine-capture-choice-scroller="0">', '<div class="row">', $gallery(null, $device)) . "<p class=\"note\" data-blocks-engine-capture-choice-effect='" . json_encode(array('group' => 0, 'text' => $texts)) . "'>Front</p>";
$front = array(array('class' => 'captured-choice-effect-0-0', 'text' => array('Front', 'Back'), 'rest' => 'Front'));
foreach (array(
    'one copy' => array($noted('', array('Front', 'Back')), array($front)),
    'one copy per viewport' => array($noted('data-blocks-engine-capture-desktop-only', array('Front', 'Back')) . $noted('data-blocks-engine-capture-mobile-only', array('Front', 'Back')), array($front, $front)),
    'a text for only one of two choices' => array($noted('', array('Front')), array()),
) as $name => [$copies, $expected]) {
    $markup = (string) ($compile($scrollPage(array(), $copies))['serialized_blocks'] ?? '');
    preg_match_all('/<!-- wp:[a-z]+ (\{.*?\}) -->/', $markup, $matches);
    $shells = array_column(array_column(array_map(static fn (string $json): array => json_decode($json, true), $matches[1]), 'metadata'), 'blocksEngineChoiceGroup');
    $assert($expected === array_column(array_map(static fn (array $shell): array => json_decode($shell['attributes']['data-blocks-engine-choice-config'], true), $shells), 'effects'), "{$name}: each group lists the elements its choices change");
    $assert(count($expected) === substr_count($markup, 'class="note captured-choice-effect-0-0"') && ! str_contains($markup, 'data-blocks-engine-capture-choice'), "{$name}: each changed element is named, and no capture marker ships");
}

// A valid producer runtime can still describe a group the engine cannot replay.
$ineligibleState = array(
    'status' => 'captured',
    'kind' => 'choice-group',
    'trigger' => array('selector' => '.sizes button', 'tag' => 'button'),
    'choiceGroup' => array(
        'group' => array('selector' => '.sizes', 'tag' => 'div'),
        'choices' => array(),
        'transition' => array('selectedIndex' => 0, 'selected' => array(), 'html' => $group(0), 'htmlBytes' => strlen($group(0))),
        'replay' => 'unsupported',
        'restoration' => 'verified',
        'coverage' => 'complete',
    ),
);
$declined = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => $page(array(array('transitions' => $transitions)))) ,
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/order/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/order/', 'components' => captured_components(array($ineligibleState))))))),
    ),
))->toArray();
$declinedMarkup = (string) ($declined['serialized_blocks'] ?? '');
$declinedPlan = $declined['source_reports']['wordpress_site_plan'] ?? array();
$assert(str_contains((string) json_encode($declined['source_reports'] ?? array()), 'captured_choice_group_ineligible'), 'declined inline group retains its diagnostic through public compilation');
$assert(! str_contains($declinedMarkup, 'configFor') && ! str_contains($declinedMarkup, 'data-blocks-engine-capture-choice'), 'declined group output contains neither capture runtime nor choice markers');
$assert(array() !== $declinedPlan && array() === array_values(array_filter($declinedPlan['assets'] ?? array(), static fn(array $asset): bool => 'inline-script' === ($asset['source'] ?? null))), 'declined capture runtime is not an inline-script asset in the site plan');

if (0 !== $failures) {
    fwrite(STDERR, "captured-choice-group-inline-runtime failed: {$failures} failure(s), {$passes} pass(es)\n");
    exit(1);
}
echo "OK: captured-choice-group-inline-runtime passed ({$passes} assertions)\n";
