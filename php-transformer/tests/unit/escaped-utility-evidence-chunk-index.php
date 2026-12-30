<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;

// Escaped utilities (`.top-1\.5`, `.\[\&\>svg\]\:size-4`) are judged by a
// substring search of the evidence. A Tailwind site repeats the same class
// lists in every document and box tree, so each distinct utility must search
// the distinct whitespace- and quote-delimited chunks, not every byte of
// every file once per utility.
$classes = 'flex top-1.5 [&>svg]:size-4 md:grid w-[50%] grid-cols-[1fr,2fr]';
$page = '<!doctype html><html><body><div class="' . $classes . '"><p data-note="half split">a b</p></div></body></html>';
$tree = json_encode(array('nodes' => array_fill(0, 400, array('class' => $classes, 'text' => 'Lorem ipsum dolor sit amet'))));
$evidence = array();
for ($i = 0; $i < 40; ++$i) {
    $evidence[] = $page;
    $evidence[] = (string) $tree;
}
$pruner = new UnreachableSelectorPruner($evidence, true);

$css = $pruner->prune(implode('', array(
    '.top-1\.5{color:teal}',
    '.top-2\.5{color:salmon}',
    '.\[\&\>svg\]\:size-4>svg{color:navy}',
    '.\[\&\>svg\]\:size-5>svg{color:plum}',
    '.md\:grid{color:olive}',
    '.lg\:grid{color:khaki}',
    '.w-\[50\%\]{color:gold}',
    '.grid-cols-\[1fr\,2fr\]{color:coral}',
    // Spans two chunks of the evidence: only a whitespace needle may match it.
    '.half\20 split{color:wheat}',
    '.half\20 splat{color:lime}',
    // A needle spanning the newline that joins chunk lines must not match.
    '.md\:grid\a w-\[50\%\]{color:pink}',
)));
foreach (array('teal' => true, 'salmon' => false, 'navy' => true, 'plum' => false, 'olive' => true, 'khaki' => false, 'gold' => true, 'coral' => true, 'wheat' => true, 'lime' => false, 'pink' => false) as $color => $expected) {
    if (str_contains($css, $color) !== $expected) throw new RuntimeException('Unexpected reachability for ' . $color . ': ' . $css);
}

$evidenceBytes = strlen(implode("\n", $evidence));
$chunks = (new ReflectionProperty(UnreachableSelectorPruner::class, 'evidenceChunks'))->getValue($pruner);
if (!is_string($chunks->text ?? null)) throw new RuntimeException('Escaped utilities must be searched in the distinct evidence chunks.');
// Every repeated document and box tree collapses into one copy of its chunks.
if (strlen($chunks->text) * 50 > $evidenceBytes) {
    throw new RuntimeException(sprintf('Distinct evidence chunks must stay bounded by distinct content: %d of %d bytes.', strlen($chunks->text), $evidenceBytes));
}

// A page clone shares the site's chunk index instead of rebuilding it.
$page = $pruner->forPageStylesheets(array('.top-3\.5{color:teal}'));
if ($chunks !== (new ReflectionProperty(UnreachableSelectorPruner::class, 'evidenceChunks'))->getValue($page)) {
    throw new RuntimeException('Page pruners must share the site evidence chunk index.');
}
if (str_contains($page->prune('.top-3\.5{color:teal}.top-1\.5{color:navy}'), 'teal')) throw new RuntimeException('A page clone kept an absent escaped utility.');

echo "Escaped utility evidence chunk index passed\n";
