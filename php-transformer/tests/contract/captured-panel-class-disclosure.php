<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuntimeWrittenTokens;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A press that only changes the class of a panel both states show: the button
// stays core/button, the items stay native, and the theme replays the change.
$fixture = require dirname(__DIR__) . '/fixtures/captured-panel-class-disclosure.php';
$attribute = 'data-blocks-engine-panel-class-toggle';
$check = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$read = static function (array $result) use ($attribute): array {
    $found = array('toggles' => array(), 'counts' => array(), 'bootstrap' => '');
    $visit = static function (array $blocks) use (&$visit, &$found, $attribute): void {
        foreach ($blocks as $block) {
            $name = (string) $block['blockName'];
            $found['counts'][$name] = ($found['counts'][$name] ?? 0) + 1;
            $toggle = $block['attrs']['metadata']['blocksEngineRuntimeAttributes'][$attribute] ?? null;
            if (null !== $toggle) $found['toggles'][] = array($name, json_decode($toggle, true));
            $visit($block['innerBlocks'] ?? array());
        }
    };
    $visit($result['blocks']);
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $operation) {
        if ('theme_bootstrap' === ($operation['kind'] ?? '')) $found['bootstrap'] = $operation['canonical_payload'] ?? $operation['payload']['data'] ?? '';
    }
    return $found;
};

$result = $fixture['compile']($fixture['html'], $fixture['component']);
WordPressSitePlan::assertValid($result['source_reports']['wordpress_site_plan']);
$found = $read($result);
$expected = array(array('core/button', array('panel' => 'topics', 'closed' => array(), 'open' => array('expanded'), 'labels' => array('Show every topic', 'Show fewer topics'))));
$check($expected === $found['toggles'], 'The native button records the observed panel class and label change: ' . json_encode($found['toggles']));
$check(6 === ($found['counts']['core/details'] ?? 0) && ! isset($found['counts']['core/html']), 'Every item stays a native block: ' . json_encode($found['counts']));
$check(1 === substr_count($found['bootstrap'], 'function replayPanelClassToggles()'), 'The theme ships one panel class runtime.');
$check('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], 'Toggle evidence must not invalidate editor blocks.');

// Evidence without a changed label binds the class alone.
$component = $fixture['component'];
$component['states'][1]['html'] = str_replace('Show fewer topics', 'Show every topic', $component['states'][1]['html']);
$toggle = $read($fixture['compile']($fixture['html'], $component))['toggles'][0][1] ?? array();
$check(array('expanded') === ($toggle['open'] ?? null) && ! isset($toggle['labels']), 'An unchanged label is not replayed.');

// A panel whose content changes, or whose class does not, is not a class toggle.
foreach (array('content' => array('About Foxtrot.', 'More about Foxtrot.'), 'class' => array(' class="expanded"', '')) as $case => $change) {
    $component = $fixture['component'];
    $component['states'][1]['html'] = str_replace($change[0], $change[1], $component['states'][1]['html']);
    $other = $read($fixture['compile']($fixture['html'], $component));
    $check(array() === $other['toggles'] && ! str_contains($other['bootstrap'], 'replayPanelClassToggles'), "A different {$case} change stays unbound.");
}

// A listing repeats one id, and the page holds a copy per device. Each button
// is bound by its own panel's text; a panel the capture never opened is not.
$texts = array('First' => 'The first note is long.', 'Second' => 'The second note is long.', 'Third' => 'Never opened.');
$note = static fn (string $text, string $class, string $expanded, string $label, string $id = 'note', string $key = ''): string => '<div id="' . $id . '" class="note' . $class . '"><p>' . $text . '</p></div><button type="button"' . $key . ' aria-expanded="' . $expanded . '" aria-controls="' . $id . '">' . $label . '</button>';
$copies = '';
foreach (array('note', 'note--data-blocks-engine-capture-mobile') as $id) {
    $copies .= '<section>';
    foreach ($texts as $name => $text) $copies .= '<article><h2>' . $name . '</h2>' . $note($text, '', 'false', 'Show more', $id, ' data-blocks-engine-capture-component-disclosure="clipped-0"') . '</article>';
    $copies .= '</section>';
}
$listing = array_map(static fn (string $text): array => array(
    // The captured position names nothing in the page that shipped.
    'selector' => 'body > div:nth-of-type(9) > button:nth-of-type(1)', 'kind' => 'disclosure', 'clipped' => true, 'initial' => 'closed', 'status' => 'captured', 'transitions' => array(),
    'states' => array(array('id' => 'closed', 'html' => $note($text, '', 'false', 'Show more')), array('id' => 'open', 'html' => $note($text, ' note--open', 'true', 'Show less'))),
), array_values(array_slice($texts, 0, 2)));
$found = $read($fixture['compile']('<!doctype html><html><head><title>Notes</title><style>.note{max-height:20px;overflow:hidden}.note.note--open{max-height:none}</style></head><body><main>' . $copies . '</main></body></html>', ...$listing));
$bound = static fn (string $id): array => array('core/button', array('panel' => $id, 'closed' => array(), 'open' => array('note--open'), 'labels' => array('Show more', 'Show less')));
$check(array($bound('note'), $bound('note'), $bound('note--data-blocks-engine-capture-mobile'), $bound('note--data-blocks-engine-capture-mobile')) === $found['toggles'], 'Every copy of an opened note is bound to its own panel: ' . json_encode($found['toggles']));
$check(str_contains($found['bootstrap'], 'function toggledPanel('), 'The theme finds the panel nearest to the button.');

// A selector testing the toggled class depends on state, so it is never
// compiled to a static class that would keep the items hidden.
$button = HtmlSerialization::parseFragment('<button ' . $attribute . '="' . htmlspecialchars((string) json_encode($expected[0][1]), ENT_QUOTES) . '">Show</button>')->getElementsByTagName('button')->item(0);
$written = RuntimeWrittenTokens::fromScripts(array(), array($button));
$check($written->writesAnyOf(array('classes' => array('expanded'), 'attributes' => array())) && ! $written->writesAnyOf(array('classes' => array('other'), 'attributes' => array())), 'The toggled class counts as runtime-written.');
echo "Captured panel class disclosure contract passed.\n";
