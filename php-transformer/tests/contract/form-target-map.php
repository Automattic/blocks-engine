<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
};
$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/forms/target-map.html');
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$graph = $result['fallbacks'][0]['presentation_graph'] ?? array();
$map = $graph['target_map'] ?? array();
$assert('generic/form-target-map/v1' === ($map['schema'] ?? null), 'the presentation graph carries the provider-neutral target map');
// Role, field ownership, tag and classes, in builder order.
$shape = array_map(static fn (array $target): array => array($target['role'], $target['fields'] ?? $target['index'], $target['tag'], $target['classes']), $map['targets']);
$assert(array(
    array('container', array(0, 1, 2), 'form', array('contact')),
    array('container', array(0, 1), 'fieldset', array('who')),
    array('row', 0, 'div', array('field')),
    array('control_frame', 0, 'div', array('frame')),
    array('row', 1, 'div', array('field')),
    array('row', 2, 'div', array('actions')),
    array('submit', 2, 'button', array('btn', 'primary')),
) === $shape, 'targets name the form and fieldset containers, a row per field, the framed control and the submit', json_encode($shape));
$byRole = static fn (string $role, int $index): array => array_values(array_filter($map['targets'], static fn (array $target): bool => $role === $target['role'] && $index === ($target['index'] ?? null)))[0];
$frame = $byRole('control_frame', 0);
$assert('1px solid #c4c4c4' === ($frame['styles']['border'] ?? null) && '.frame' === ($frame['provenance'][0]['selector'] ?? null), 'a control frame carries its own source cascade');
$assert('0' === ($frame['variants'][0]['styles']['border_radius'] ?? null) && 'media' === ($frame['variants'][0]['condition']['kind'] ?? null), 'a control frame carries its conditional presentation');
$assert('#0b5' === ($byRole('submit', 2)['styles']['background'] ?? null) && 'right' === ($byRole('row', 2)['styles']['text_align'] ?? null), 'submit and row presentation come from their own elements');
$assert('0' === ($map['targets'][1]['styles']['border'] ?? null) && '24px' === ($map['targets'][0]['styles']['padding'] ?? null), 'containers carry their own presentation');
$declared = array();
foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
    if ('forms' === ($declaration['type'] ?? null)) $declared[] = $declaration['payload']['entities'][0]['presentation_graph']['target_map'] ?? null;
}
// Site plan payloads sort object keys; compare key-sorted copies.
$sorted = static function (mixed $value) use (&$sorted): mixed {
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value);
    return array_map($sorted, $value);
};
$assert(array($sorted($map)) === array_map($sorted, $declared), 'the site plan form declaration carries the same target map');
FormPresentationGraphBuilder::assertValid($graph);
foreach (array('unknown_role', 'duplicate_row', 'container_index', 'unsafe_class') as $mutation) {
    $invalid = $graph;
    if ('unknown_role' === $mutation) $invalid['target_map']['targets'][2]['role'] = 'grunion_field_wrap';
    if ('duplicate_row' === $mutation) $invalid['target_map']['targets'][] = $invalid['target_map']['targets'][2];
    if ('container_index' === $mutation) $invalid['target_map']['targets'][0]['index'] = 0;
    if ('unsafe_class' === $mutation) $invalid['target_map']['targets'][2]['classes'][] = 'a"b';
    try {
        FormPresentationGraphBuilder::assertValid($invalid);
        $assert(false, 'target map validation rejects ' . $mutation);
    } catch (InvalidArgumentException) {
        // Expected.
    }
}
echo "Form target map names rows, containers, control frames and submit.\n";
