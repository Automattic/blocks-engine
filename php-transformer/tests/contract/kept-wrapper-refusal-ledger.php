<?php
declare(strict_types=1);

/**
 * The import report says why each kept wrapper was kept (#8239): the
 * document's `kept_wrappers` ledger names, for a single-child wrapper that
 * stays a block, the check that refused it on each decision path, with the
 * route and the wrapper's source selector, and the report tallies those
 * refusals per route. A wrapper that folded is not in the ledger.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function kwrl_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "kept-wrapper-refusal-ledger: {$message}\n");
        exit(1);
    }
}

// Both outer wrappers hold one styled card; the first has an id, the second
// has nothing of its own and folds into its card.
$html = '<!doctype html><html><head><style>.card{padding:12px;border:1px solid #ccc}</style></head><body>'
    . '<div id="kept"><div class="card"><p>A</p><p>B</p></div></div>'
    . '<div><div class="card"><p>C</p><p>D</p></div></div>'
    . '</body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'schema' => ArtifactCompiler::INPUT_SCHEMA,
    'entrypoint' => 'website/index.html',
    'files' => array(array('path' => 'website/index.html', 'content' => $html)),
))->toArray();

$serialized = (string) ($result['serialized_blocks'] ?? '');
kwrl_assert(str_contains($serialized, 'id="kept"') && 3 === substr_count($serialized, '<!-- wp:group'), 'the id wrapper stays a group and the bare wrapper folds into its card');

$report = $result['source_reports']['editability_report'] ?? array();
$document = $report['documents'][0] ?? array();
$kept = $document['kept_wrappers'] ?? array();
$ledger = $kept['ledger'] ?? array();
kwrl_assert(1 === ($kept['count'] ?? null) && 1 === count($ledger), 'exactly the kept wrapper is in the ledger; the folded one is not');

$entry = $ledger[0];
kwrl_assert('website/index.html' === ($entry['route'] ?? null) && 'div:nth-of-type(1)' === ($entry['source_selector'] ?? null) && '0' === ($entry['block_path'] ?? null), 'the entry names its route, source selector and block path');
$refusals = array_column($entry['refusals'] ?? array(), null, 'path');
kwrl_assert('has_id_attribute' === ($refusals['single_child_coalescing']['reason'] ?? null) && 'identity' === ($refusals['single_child_coalescing']['stage'] ?? null), 'the single-child coalescing refusal names its check and stage');
kwrl_assert(1 === ($kept['by_reason']['single_child_coalescing']['has_id_attribute'] ?? null), 'the document tallies refusals by path and reason');
kwrl_assert(1 === ($kept['deepest_chain']['by_reason']['single_child_coalescing']['has_id_attribute'] ?? null), 'the kept wrapper holds the deepest chain');
kwrl_assert(1 === ($report['kept_wrappers']['routes']['website/index.html']['by_reason']['single_child_coalescing']['has_id_attribute'] ?? null), 'the site report tallies refusals per route');

fwrite(STDOUT, "Kept wrapper refusal ledger tests passed.\n");
