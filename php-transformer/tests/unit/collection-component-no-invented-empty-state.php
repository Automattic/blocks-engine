<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Membership probes record which members each filter choice shows, never what
// the source shows when nothing matches. The projected filter must not make up
// a message for that case: the visitor never saw it, it is in the wrong language
// on most sites, and the editor shows it while the front end hides it.
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedCollectionProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

$member = static fn (string $key): array => array('key' => $key, 'html' => '<article><h3>Eintrag ' . $key . '</h3></article>');
$click = static fn (string $id, array $members): array => array('id' => 'control-' . $id, 'members' => $members, 'trigger' => array('action' => 'click', 'selector' => '#' . $id));
$words = static function (string $html): array {
    $texts = array();
    foreach ((new DOMXPath(HtmlSerialization::parseDocument($html)))->query('//body//text()[normalize-space(.)!=""]') as $text) $texts[] = trim($text->textContent);
    return $texts;
};

$rows = array(
    'buttons' => array('', array()),
    'buttons and a search field' => array('<input id="q" type="search" placeholder="Suche">', array(array('id' => 'control-q', 'members' => array('a'), 'trigger' => array('action' => 'fill', 'selector' => '#q', 'value' => 'a')))),
);
$failures = array();
foreach ($rows as $name => [$field, $searchStates]) {
    $source = '<html><body><main><section><div>' . $field . '<button type="button" id="all">Alle</button><button type="button" id="first">Erste</button></div><div id="items">' . $member('a')['html'] . $member('b')['html'] . '</div></section></main></body></html>';
    $component = array('selector' => '#items', 'kind' => 'collection', 'status' => 'captured', 'initial' => 'initial', 'states' => array(), 'transitions' => array(), 'collection' => array(
        'coverage' => 'complete',
        'controls' => '' === $field ? array('#all', '#first') : array('#q', '#all', '#first'),
        'members' => array($member('a'), $member('b')),
        'states' => array_merge(array(array('id' => 'initial', 'members' => array('a', 'b')), $click('all', array('a', 'b')), $click('first', array('a'))), $searchStates),
    ));
    $files = (static fn (): array => require __DIR__ . '/../fixtures/collection-component.php')();
    foreach ($files as &$file) {
        if (str_ends_with($file['path'], '.html')) {
            $file['content'] = $source;
        } elseif (str_ends_with($file['path'], '.json')) {
            $report = json_decode($file['content'], true);
            if (!isset($report['pages'][0]['components'])) continue;
            $report['pages'][0]['components'] = array($component);
            $file['content'] = json_encode($report);
        }
    }
    unset($file);
    $result = (new CapturedCollectionProjector())->project($files);
    if (1 !== $result['projected_count']) throw new RuntimeException($name . ': the collection materializes');
    $html = '';
    foreach ($result['files'] as $file) if (str_ends_with($file['path'], '.html')) $html = $file['content'];
    $markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    if (!str_contains($markup, 'collection-filter-choice')) $failures[] = $name . ': the choices must still filter the collection';
    if ($words($source) !== $words($markup)) $failures[] = $name . ': page text must be the source text, got ' . json_encode($words($markup), JSON_UNESCAPED_UNICODE);
}
if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Collection component without an invented empty state passed\n";
