<?php
declare(strict_types=1);

/**
 * One route can load a stylesheet the others do not (a lazily linked form
 * sheet, say) whose attribute selectors also match the shared footer's form.
 * That route's form entity then carries those selectors' attribute markers on
 * top of the markers every route shares. A selector-named marker is the same
 * class on every document and does nothing unless a rule names it, so the
 * richer copy covers the others and the footer's form still hoists into the
 * shared part. Any other difference, or a marker the kept copy lacks, does not.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EntityEquivalence;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$shared = 'blocks-engine-attribute-67f02807d419-0';
$routeOnly = array('blocks-engine-attribute-2db1bb43f217-0', 'blocks-engine-attribute-d352e2551c54-0');
$entity = static fn (string $labelClass, array $nodeClasses, string $sourcePath = 'about/index.html'): array => array(
    'bindings' => array(array('role' => 'form', 'source_path' => $sourcePath)),
    'source_path' => $sourcePath,
    'controls' => array(array('name' => 'consent', 'type' => 'checkbox', 'label' => 'Keep me posted', 'label_class' => $labelClass)),
    'layout_graph' => array('nodes' => array(array('id' => 'field-0', 'source' => array('classes' => $nodeClasses)))),
);

$route = $entity('check ' . $shared, array('check', $shared));
$kept = $entity('check ' . $shared . ' ' . implode(' ', $routeOnly), array_merge(array('check', $shared), $routeOnly), 'index.html');

$assert(EntityEquivalence::key($route, 'forms') !== EntityEquivalence::key($kept, 'forms'), 'Fixture: the copies differ by marker count.');
$assert(EntityEquivalence::coveredBy($route, $kept, 'forms'), 'The copy with the extra selector markers covers the other route.');
$assert(EntityEquivalence::coveredBy($route, $route, 'forms'), 'An equivalent copy covers itself.');
$assert(!EntityEquivalence::coveredBy($kept, $route, 'forms'), 'A copy lacking markers the route carries does not cover it.');

$authored = $entity('check other ' . $shared . ' ' . implode(' ', $routeOnly), array_merge(array('check', $shared), $routeOnly), 'index.html');
$assert(!EntityEquivalence::coveredBy($route, $authored, 'forms'), 'An extra authored class is a real difference.');

$relabelled = $kept;
$relabelled['controls'][0]['label'] = 'Email me';
$assert(!EntityEquivalence::coveredBy($route, $relabelled, 'forms'), 'A different control is a real difference.');

// A type selector such as `:not(input)` in one route's CSS gives that route's
// controls a source tag marker, both as a class and as the control's
// `source_tag_marker` field. The other routes' copies carry neither.
$tagMarker = 'blocks-engine-source-input-75257d678a67-0';
$tagged = $entity('check ' . $shared . ' ' . $tagMarker, array('check', $shared, $tagMarker), 'index.html');
$tagged['controls'][0]['source_tag_marker'] = $tagMarker;
$assert(EntityEquivalence::coveredBy($route, $tagged, 'forms'), 'The copy with an extra source tag marker covers the other route.');
$assert(!EntityEquivalence::coveredBy($tagged, $route, 'forms'), 'A copy lacking the source tag marker the route carries does not cover it.');
$retagged = $tagged;
$retagged['controls'][0]['type'] = 'radio';
$assert(!EntityEquivalence::coveredBy($route, $retagged, 'forms'), 'A source tag marker does not hide a different control.');

$seeded = $entity('check blocks-engine-control-aaaaaaaaaaaa-0', array('check'), 'index.html');
$assert(!EntityEquivalence::coveredBy($entity('check', array('check')), $seeded, 'forms'), 'Only selector-named attribute and source tag markers can be dropped from the kept copy.');

echo "Shared shell entity marker coverage: passed\n";
