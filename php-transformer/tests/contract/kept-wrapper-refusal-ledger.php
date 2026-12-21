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

// Every refusing guard (#8254): the first wrapper is refused by its id and
// its role, the second by its id alone. Both guards are listed for the
// first, and neither counts it as held alone; the id alone holds the second.
$html = '<!doctype html><html><head><style>.card{padding:12px;border:1px solid #ccc}</style></head><body>'
    . '<div id="both" role="region"><div class="card"><p>A</p><p>B</p></div></div>'
    . '<div id="one"><div class="card"><p>C</p><p>D</p></div></div>'
    . '</body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'schema' => ArtifactCompiler::INPUT_SCHEMA,
    'entrypoint' => 'website/index.html',
    'files' => array(array('path' => 'website/index.html', 'content' => $html)),
))->toArray();
$report = $result['source_reports']['editability_report'] ?? array();
$kept = $report['documents'][0]['kept_wrappers'] ?? array();
$ledger = array_column($kept['ledger'] ?? array(), null, 'source_selector');
$both = array_column($ledger['div:nth-of-type(1)']['refusals'] ?? array(), null, 'path')['single_child_coalescing'] ?? array();
$one = array_column($ledger['div:nth-of-type(2)']['refusals'] ?? array(), null, 'path')['single_child_coalescing'] ?? array();
kwrl_assert('has_id_attribute' === ($both['reason'] ?? null) && array('has_id_attribute', 'has_role_attribute') === ($both['refusing'] ?? null), 'a wrapper refused by two guards lists both, and the first still decides');
kwrl_assert(array('has_id_attribute') === ($one['refusing'] ?? null), 'a wrapper refused by one guard lists it alone');
$sole = $kept['sole_blockers']['single_child_coalescing'] ?? array();
kwrl_assert(array('wrappers' => 1, 'deepest_chain' => 0) === ($sole['has_id_attribute'] ?? null) && ! isset($sole['has_role_attribute']), 'only the wrapper the id alone refuses is in its sole-blocker count');
$route = $report['kept_wrappers']['routes']['website/index.html']['sole_blockers']['single_child_coalescing'] ?? array();
kwrl_assert(1 === ($route['has_id_attribute']['wrappers'] ?? null), 'the site report carries the sole-blocker tally per route');

fwrite(STDOUT, "Kept wrapper refusal ledger tests passed.\n");
