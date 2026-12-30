<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$source = '<main><h2>Menu</h2><div data-subfilters hidden><div class="chips"><button>All</button><button>Pots</button></div></div><p>After</p></main>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = $result['serialized_blocks'];
$marker = SourceBlockAttributeProjector::HIDDEN_RICH_TEXT_MARKER_CLASS;
$runtime = new Runtime();
$hidden = array();
$walk = static function (array $blocks) use (&$walk, &$hidden, $marker, $assert): void {
    foreach ($blocks as $block) {
        $assert('core/html' !== ($block['blockName'] ?? null), 'No HTML fallback');
        $assert(null !== ($block['blockName'] ?? null) || '' === trim($block['innerHTML'] ?? ''), 'No freeform residue');
        if (str_contains($block['attrs']['className'] ?? '', $marker)) $hidden[] = $block;
        $walk($block['innerBlocks'] ?? array());
    }
};
$parsed = $runtime->parseBlocks($markup);
$walk($parsed);
$assert('pass' === (new BlockValidityValidator())->validateBlocks($parsed)['status'], 'Serialized blocks remain Gutenberg-valid');
$assert(1 === count($hidden), 'The uncontrolled hidden wrapper survives as one hidden block');
$assert('core/group' === $hidden[0]['blockName'], 'Hidden state belongs to an editable Group');
$encoded = json_encode($hidden[0]);
$assert(str_contains($encoded, 'All') && str_contains($encoded, 'Pots'), 'Both chips stay inside the hidden wrapper');
$assert(!str_contains($encoded, 'Menu') && !str_contains($encoded, 'After'), 'Visible siblings remain outside the hidden wrapper');
$assert(str_contains($markup, '>Menu</h2>') && str_contains($markup, '>After</p>'), 'Visible heading and paragraph survive');
$assert(str_contains($hidden[0]['innerHTML'], $marker), 'Saved Group markup carries the class as well as its block attributes');
$assets = json_encode($result, JSON_UNESCAPED_SLASHES);
$assert(str_contains($assets, ':root :where(.' . $marker . '){display:none!important}'), 'Theme-owned support CSS hides the saved wrapper');
foreach (array(
    'label' => array('<label class="tz-food-search" hidden><span>Search</span><input type="search"></label>', '<label class="tz-food-search" hidden="">', false),
    // An author layout wrapper is a Group carrying `hidden` in runtime metadata.
    'display override' => array('<style>.shown{display:flex}</style><div class="shown" hidden><p>Visible</p></div>', '"blocksEngineRuntimeAttributes":{"hidden":""}}} --><div class="wp-block-group shown', false),
    'semantic group' => array('<section hidden><div class="chips"><button>All</button><button>Pots</button></div></section>', '<section', true),
) as $name => [$html, $tag, $projected]) {
    $variation = (new HtmlTransformer())->transform($html)->toArray();
    $saved = $variation['serialized_blocks'];
    $assert(str_contains($saved, $tag), $name . ': source tag survives');
    $assert($projected === str_contains($saved, $marker), $name . ': only lost hidden state needs the marker');
    $assert('pass' === (new BlockValidityValidator())->validateBlocks($runtime->parseBlocks($saved))['status'], $name . ': valid blocks');
    $assert(!str_contains($saved, 'wp:html'), $name . ': no fallback');
    if ('display override' === $name) {
        $assert(str_contains(json_encode($variation), 'display:flex'), 'Author display override remains visible');
    }
}
// A script-toggled wrapper (#7884): an id and several children keep the
// wrapper, and Core carries its hidden state in runtime metadata, so it
// stays a Group rather than a generated layout shell.
foreach (array(
    'id' => '<!doctype html><html><head></head><body><main><section><p>Share</p><div hidden id="manual"><p>Copy the address below.</p></div></section></main></body></html>',
    'several children' => '<main><section><p>Share</p><div hidden id="manual"><p>Copy the address</p><p>below.</p></div></section></main>',
) as $name => $html) {
    $saved = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    $assert(!str_contains($saved, 'layout-shell'), $name . ': a hidden wrapper is not a generated layout shell');
    $group = $runtime->parseBlocks($saved)[0]['innerBlocks'][1] ?? array();
    $assert('core/group' === ($group['blockName'] ?? null) && 'manual' === ($group['attrs']['anchor'] ?? null) && array('hidden' => '') === ($group['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null), $name . ': the hidden wrapper is a Group keeping its id and hidden runtime attribute');
    $assert('pass' === (new BlockValidityValidator())->validateBlocks($runtime->parseBlocks($saved))['status'], $name . ': valid blocks');
}
// A widget host a third-party script reveals (#8317): its configuration
// data attribute is not state any captured script reads, so the hidden host
// stays a Group, as it would without `hidden`, rather than a layout shell
// kept to restate `data-settings`.
$widget = '<main><p>Body</p></main><div class="chat" data-settings="{&quot;delay&quot;:3}" hidden><div class="chat__button" role="button" tabindex="0" aria-label="Open chat"></div><div class="chat__badge">1</div></div>';
$saved = (new HtmlTransformer())->transform($widget)->toArray()['serialized_blocks'];
$assert(!str_contains($saved, 'layout-shell'), 'widget host: a hidden host with a data attribute is not a generated layout shell');
$host = $runtime->parseBlocks($saved)[1] ?? array();
$assert('core/group' === ($host['blockName'] ?? null) && str_contains((string) ($host['attrs']['className'] ?? ''), 'chat') && array('hidden' => '') === ($host['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null), 'widget host: a Group keeping its class and hidden runtime attribute');
$assert(str_contains(json_encode($host['innerBlocks'] ?? array()), '>1<'), 'widget host: its children stay inside the hidden Group');
$assert('pass' === (new BlockValidityValidator())->validateBlocks($runtime->parseBlocks($saved))['status'], 'widget host: valid blocks');
// A hidden status bar or control pad a script reveals, in flow or as a flex
// item: its live region or accessible name is no script state, so it stays a
// Group whose runtime metadata carries `aria-*` beside `hidden`, rather than
// a layout shell.
foreach (array(
    'live region' => array('<main><p>Body</p><div class="hud" aria-live="polite" hidden><span>Score</span><button type="button">Exit</button></div></main>', array('hidden' => '', 'aria-live' => 'polite')),
    'labelled pad' => array('<main><p>Body</p><div class="pad" aria-label="Controls" hidden><button type="button">L</button><button type="button">R</button></div></main>', array('hidden' => '', 'aria-label' => 'Controls')),
    'flex item' => array('<style>.stage{display:flex;flex-direction:column}</style><main class="stage"><p>Body</p><div class="pad" hidden><button type="button">L</button><button type="button">R</button></div></main>', array('hidden' => '')),
    'flex item live region' => array('<style>.stage{display:flex;flex-direction:column}</style><main class="stage"><p>Body</p><div class="hud" aria-live="polite" hidden><span>Score</span><button type="button">Exit</button></div></main>', array('hidden' => '', 'aria-live' => 'polite')),
) as $name => [$html, $state]) {
    $saved = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    $assert(!str_contains($saved, 'layout-shell'), $name . ': a hidden wrapper is not a generated layout shell');
    $group = $runtime->parseBlocks($saved)[0]['innerBlocks'][1] ?? array();
    $assert('core/group' === ($group['blockName'] ?? null) && $state === ($group['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null), $name . ': a Group carrying hidden and its ARIA attributes in runtime metadata');
    $assert(2 === count($group['innerBlocks'] ?? array()), $name . ': its children stay inside the hidden Group');
    $assert('pass' === (new BlockValidityValidator())->validateBlocks($runtime->parseBlocks($saved))['status'], $name . ': valid blocks');
}
echo "Uncontrolled hidden wrapper passed.\n";
