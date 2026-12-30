<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A press that shows and focuses a field already in the page: the button and
// the field stay native blocks, and the theme replays the observed classes.
$fixture = require dirname(__DIR__) . '/fixtures/field-reveal.php';
$check = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$read = static function (array $result): array {
    $found = array('carried' => array(), 'names' => array(), 'bootstrap' => '');
    $visit = static function (array $blocks) use (&$visit, &$found): void {
        foreach ($blocks as $block) {
            $found['names'][$block['blockName']] = true;
            foreach ($block['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array() as $name => $value) $found['carried'][] = array($block['blockName'], $name, $value);
            $visit($block['innerBlocks'] ?? array());
        }
    };
    $visit($result['blocks']);
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $operation) {
        if ('theme_bootstrap' === ($operation['kind'] ?? '')) $found['bootstrap'] = $operation['canonical_payload'] ?? $operation['payload']['data'] ?? '';
    }
    return $found;
};

$result = $fixture['compile']($fixture['html']);
WordPressSitePlan::assertValid($result['source_reports']['wordpress_site_plan']);
$found = $read($result);
$attribute = 'data-blocks-engine-capture-field-reveal';
$expected = array(array('core/group', $attribute, '{"add":["busy"],"remove":[]}'), array('core/group', $attribute, '{"add":["wide"],"remove":[]}'), array('core/button', $attribute . '-trigger', ''));
$check($expected === $found['carried'], 'The button and the elements around it keep the observed change: ' . json_encode($found['carried']));
$check(isset($found['names']['core/search'], $found['names']['core/button']) && ! isset($found['names']['core/html']), 'Button and field stay native blocks: ' . json_encode(array_keys($found['names'])));
$check(1 === substr_count($found['bootstrap'], 'function replayFieldReveals()'), 'The theme ships one field runtime.');
$check(! str_contains(json_encode(array($result['source_reports']['wordpress_site_plan'], $result['assets'])), 'capture plumbing must not ship'), 'The capture script must not ship as a theme script.');
$check('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], 'Field evidence must not invalidate editor blocks.');

// A page without the evidence ships nothing for it.
$plain = $read($fixture['compile'](preg_replace('/ data-blocks-engine-capture-field-reveal(?:-trigger)?="[^"]*"/', '', $fixture['html'])));
$check(array() === $plain['carried'] && ! str_contains($plain['bootstrap'], 'replayFieldReveals'), 'Without evidence nothing is replayed.');
echo "Field reveal runtime contract passed.\n";
