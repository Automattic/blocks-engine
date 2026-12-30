<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\BoxTreeIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Page reports repeat the same strings for every element of every page. Their
// distinct values answer every question the pruner asks of the whole reports.
$report = static fn (int $page): string => (string) json_encode(array(
    'page' => 'page-' . $page . '.html',
    'nodes' => array_fill(0, 200, array(
        'class' => 'card card--active md:grid top-1.5 [&>svg]:size-4',
        'markup' => '<section class="quoted"><pre>a "b" c</pre></section>',
        'note' => 'half split',
        'path' => 'a/b\\c',
        'prefix' => 'built-',
        'open' => true,
        'width' => 12.5,
    )),
));
$document = '<!doctype html><html><body><main class="page"><h2 data-kind="x">T</h2></main></body></html>';
$script = '{ not: "json", el.classList.add("scripted") }';
$texts = array($document, $script, (string) json_encode(array('html' => $document)));
for ($page = 0; $page < 20; ++$page) $texts[] = $report($page);
$condensed = UnreachableSelectorPruner::condensedEvidence($texts);

$assert(array_slice($texts, 0, 3) === array_slice($condensed, 0, 3), 'Documents, scripts and JSON holding a document stay whole.');
$assert(4 === count($condensed), 'All other JSON shares one text.');
$assert(strlen($condensed[3]) * 100 < strlen(implode('', $texts)), 'Repeated values collapse into one copy.');
$assert(array() === UnreachableSelectorPruner::condensedEvidence(array()), 'No evidence stays no evidence.');
$assert(array('{"open": ') === UnreachableSelectorPruner::condensedEvidence(array('{"open": ')), 'Malformed JSON stays whole.');

$css = '';
foreach (array(
    '.card', '.card--active', '.card--absent', '.quoted', '.page', '.scripted', '.gone', '.built-later', '.unbuilt-later',
    '.md\:grid', '.lg\:grid', '.top-1\.5', '.top-2\.5', '.\[\&\>svg\]\:size-4', '.\[\&\>svg\]\:size-5', '.half\20 split', '.half\20 splat',
    'pre', 'table', 'section', 'h2', '.h2', '[data-kind]', '[data-other]', '#page-3', '.is-open', ':is(.gone,.card)', ':where(.gone)',
) as $selector) $css .= $selector . '{color:red}';
$css .= ':root{--read:1;--unread:2}.card{width:var(--read)}.gone{width:var(--unread)}';
foreach (array(false, true) as $types) {
    foreach (array(null, array($css)) as $sheets) {
        $whole = (new UnreachableSelectorPruner($texts, $types, $sheets))->prune($css);
        $assert($whole === (new UnreachableSelectorPruner($condensed, $types, $sheets))->prune($css), 'Condensed evidence prunes exactly like the whole evidence.');
        $assert($whole !== $css && !str_contains($whole, '.gone{'), 'The comparison covers selectors that are pruned.');
    }
}

// A sidecar binds by the top-level source path it declares.
$tree = static fn (array $extra): string => (string) json_encode(array('schema' => 'blocks-engine/box-tree/v2') + $extra);
$index = static fn (string $content): BoxTreeIndex => new BoxTreeIndex(array(array('path' => 'box-tree/a.json', 'content' => $content)));
$assert($index($tree(array('source_path' => 'page.html')))->hasSource('page.html'), 'A plain source path is indexed.');
$assert($index($tree(array('source_path' => 'a/é.html')))->hasSource('a/é.html'), 'An escaped source path is decoded.');
$assert($index($tree(array('nodes' => array(array('source_path' => 'other.html')), 'source_path' => 'page.html')))->hasSource('page.html'), 'A nested key does not hide the declared path.');
$assert($index($tree(array('nodes' => array(array('text' => '"source_path":"other.html"')), 'source_path' => 'page.html')))->hasSource('page.html'), 'Text that spells the key does not hide the declared path.');
$assert(!$index($tree(array('source_path' => null)))->hasSource(''), 'A sidecar without a source path is not indexed.');

echo "Condensed selector evidence passed\n";
