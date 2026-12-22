<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/../fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactReports;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedInteractionReport;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CaptureProjection;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$failures = array();
$same = static function (mixed $expected, mixed $actual, string $message) use (&$failures): void {
    if ($expected !== $actual) $failures[] = $message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
};
$url = static fn(int $page): string => 'https://example.test/' . $page . '/';
$panel = '<div><p>Captured content</p></div>';
$dialog = static fn(string $id): array => captured_components(array(array('status' => 'captured', 'trigger' => array('selector' => '#' . $id, 'tag' => 'button', 'label' => 'Open', 'ariaHaspopup' => 'dialog'), 'dialog' => array('html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false))))[0];
$disclosure = static fn(int $index): array => array('kind' => 'disclosure', 'status' => 'captured', 'selector' => 'main > details:nth-of-type(' . $index . ')', 'initial' => 'closed', 'states' => array(array('id' => 'closed', 'html' => ''), array('id' => 'open', 'html' => '')), 'transitions' => array());
// One button per page, unless the case supplies shared markup.
$artifact = static function (array $components, ?string $body = null) use ($url): array {
    $files = $routes = $pages = array();
    foreach ($components as $page => $entries) {
        $path = 'website/' . $page . '.html';
        $files[] = array('path' => $path, 'content' => '<html><body>' . ($body ?? '<div><button id="open" aria-haspopup="dialog">Open</button><p>' . $page . '</p></div>') . '</body></html>');
        $routes[] = array('url' => $url($page), 'path' => $path);
        $pages[] = array('sourceUrl' => $url($page), 'components' => $entries);
    }
    $files[] = array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => $routes)));
    $files[] = array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => $pages)));
    return $files;
};
$losses = static fn(array $projection): array => array_column(array_filter($projection['captured_dialogs']['diagnostics'], static fn(array $row): bool => str_contains($row['code'], 'limit_exceeded')), 'context', 'code');
$counts = static fn(array $files): array => array_map(static fn(array $page): int => count($page['components']), CapturedInteractionReport::read($files)['pages'] ?? array());

// Entries no projector reads must not cost a later page its captured dialog.
$plain = array_merge(array_map($disclosure, range(1, 11)), array_fill(0, 11, array('kind' => 'unsupported', 'status' => 'unsupported', 'selector' => '#other')));
$projection = (new CaptureProjection())->project($artifact(array_merge(array_fill(0, 100, $plain), array(array($dialog('open'))))));
$same(1, $projection['captured_dialogs']['projected_count'], 'the dialog after 1,100 plain disclosures and 1,100 unsupported entries is projected');
$same(array(), $losses($projection), 'dropping unread entries is not a loss');

// A plain disclosure explains a collection behind the same control, even one captured on another page.
$toggle = array_merge($disclosure(1), array('transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '#toggle', 'action' => 'click')))));
$collection = array('kind' => 'collection', 'status' => 'captured', 'selector' => '#list', 'collection' => array('controls' => array('#toggle')));
$same(array(0, 1, 1), $counts($artifact(array(array_fill(0, 1100, $disclosure(1)), array($toggle), array($collection)), '<main></main>')), 'only the disclosure behind a collection control is kept');

// Whole pages are omitted, later pages still fit, and the omission is a counted loss.
$over = array_merge(array(array_fill(0, 65, $dialog('open'))), array_fill(0, 16, array_fill(0, 63, $dialog('open'))), array(array_fill(0, 17, $dialog('open')), array_fill(0, 16, $dialog('open'))));
$files = $artifact($over);
$projection = (new CaptureProjection())->project($files);
$expected = array('retained_components' => 1024, 'omitted_components' => 82, 'affected_page_count' => 2, 'affected_pages' => array($url(0), $url(17)));
$same(array('captured_interaction_report_limit_exceeded' => $expected), $losses($projection), 'usable entries past the limits are reported by page');
$same(17, $projection['captured_dialogs']['projected_count'], 'every admitted page is projected');
$same(array('captured_interaction_report_limit_exceeded'), array_column(ArtifactReports::capturedDialogLossFallbacks($projection['captured_dialogs']['diagnostics']), 'diagnostic_code'), 'an omission still fails quality once');

// Shared controls are inherited by all matching pages or none, so a header cannot split.
$header = implode('', array_map(static fn(string $id): string => '<div><button id="' . $id . '" aria-haspopup="dialog">Open</button></div>', array('one', 'two', 'three')));
$files = $artifact(array_merge(array(array_map($dialog, array('one', 'two', 'three'))), array_fill(0, 341, array())), '<header>' . $header . '</header>');
$same(array(3 => 1, 2 => 341), array_count_values($counts($files)), 'two controls reach every page and the third reaches none');
$same(array('captured_interaction_shared_limit_exceeded' => array('retained_components' => 685, 'omitted_components' => 341, 'affected_page_count' => 341, 'affected_pages' => array_map($url, range(1, 20)))), $losses((new CaptureProjection())->project($files)), 'omitted sharing is reported');

// Expanded pages replace the shared dictionary, so the kept report stays within the size limit.
$large = array_merge($dialog('open'), array('label' => str_repeat('x', 9 * 1024 * 1024)));
$report = array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'sharedComponents' => array('large' => $large), 'pages' => array(array('sourceUrl' => $url(0), 'components' => array(array('ref' => 'large')))));
$read = CapturedInteractionReport::read(array(array('path' => 'interaction-states.json', 'content' => json_encode($report))));
$same(array(1, true), array(count($read['pages'][0]['components']), strlen(serialize($read)) <= CapturedInteractionReport::MAX_EXPANDED_BYTES), 'a kept report holds each component once');

// Page data is kept whatever is admitted, so a later page's data counts before an earlier page's components.
$shared = array_merge($dialog('open'), array('label' => str_repeat('x', 6 * 1024 * 1024)));
$report = array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'sharedComponents' => array('shared' => $shared), 'pages' => array(array('sourceUrl' => $url(0), 'components' => array(array('ref' => 'shared'))), array('sourceUrl' => $url(1), 'components' => array(array('ref' => 'shared'))), array('sourceUrl' => $url(2), 'note' => str_repeat('x', 5 * 1024 * 1024))));
$read = CapturedInteractionReport::read(array(array('path' => 'interaction-states.json', 'content' => json_encode($report))));
$same(array(array(1, 0), array('captured_interaction_report_limit_exceeded')), array(array_map('count', array_column($read['pages'], 'components')), array_column($read['_reader_diagnostics'], 'code')), 'later page data leaves less room for components');

// A shared collection no page uses gives its disclosures nothing to explain.
$report = array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'sharedComponents' => array('unused' => $collection), 'pages' => array(array('sourceUrl' => $url(0), 'components' => array_merge(array_fill(0, 64, $toggle), array($dialog('open'))))));
$read = CapturedInteractionReport::read(array(array('path' => 'interaction-states.json', 'content' => json_encode($report))));
$same(array(1, array()), array(count($read['pages'][0]['components']), $read['_reader_diagnostics']), 'an unused shared collection costs no dialog');

// A malformed reference names nothing, even when shared ids look like it.
$report = array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'sharedComponents' => array('' => $dialog('open'), '0' => $dialog('open')), 'pages' => array(array('sourceUrl' => $url(0), 'components' => array(array('ref' => null)))));
$read = CapturedInteractionReport::read(array(array('path' => 'interaction-states.json', 'content' => json_encode($report))));
$same(array(0, array('captured_interaction_ref_unresolved')), array(count($read['pages'][0]['components']), array_column($read['_reader_diagnostics'], 'code')), 'a malformed reference stays unresolved');

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "Partial captured interaction report passed\n";
