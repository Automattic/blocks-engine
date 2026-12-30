<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

// A filter button the source marks chosen on load is the filter's initial
// choice, so it is painted chosen before the first click.
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedCollectionProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

/**
 * @param array<string,string> $attributes Each button's captured state attribute, by id.
 * @param array<int,string>    $visible    The members shown on load.
 */
$project = static function (array $attributes, array $visible = array('a', 'b')): array {
    $sets = array('all' => array('a', 'b'), 'first' => array('a'), 'second' => array('b'));
    $buttons = '';
    $states = array(array('id' => 'initial', 'members' => $visible));
    foreach ($sets as $id => $members) {
        $buttons .= '<button type="button" id="' . $id . '" ' . ($attributes[$id] ?? '') . '>' . ucfirst($id) . '</button>';
        $states[] = array('id' => 'collection-' . $id, 'members' => $members, 'trigger' => array('action' => 'click', 'selector' => '#' . $id));
    }
    $member = static fn (string $key): array => array('key' => $key, 'html' => '<article><h3>Item ' . $key . '</h3></article>');
    $component = array('selector' => '#items', 'kind' => 'collection', 'status' => 'captured', 'initial' => 'initial', 'states' => array(), 'transitions' => array(), 'collection' => array('coverage' => 'complete', 'controls' => array('#all', '#first', '#second'), 'members' => array($member('a'), $member('b')), 'states' => $states));
    $files = (static fn (): array => require __DIR__ . '/../fixtures/collection-component.php')();
    foreach ($files as &$file) {
        if (str_ends_with($file['path'], '.html')) {
            $file['content'] = '<html><body><main><section><div role="group">' . $buttons . '</div><div id="items"><article><h3>Item a</h3></article><article><h3>Item b</h3></article></div></section></main></body></html>';
        } elseif (str_ends_with($file['path'], '.json')) {
            $report = json_decode($file['content'], true);
            if (!isset($report['pages'][0]['components'])) continue;
            $report['pages'][0]['components'] = array($component);
            $file['content'] = json_encode($report);
        }
    }
    unset($file);
    $result = (new CapturedCollectionProjector())->project($files);
    if (1 !== $result['projected_count']) throw new RuntimeException('the collection materializes');
    $html = '';
    foreach ($result['files'] as $file) if (str_ends_with($file['path'], '.html')) $html = $file['content'];
    $markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    preg_match('/"initialCategory":(\d+)/', $markup, $initial);
    preg_match_all('/<button[^>]*aria-pressed="(true|false)"/', $markup, $pressed);
    return array((int) ($initial[1] ?? -1), $pressed[1]);
};

$none = array(0, array('false', 'false', 'false'));
$rows = array(
    'pressed button' => array($project(array('all' => 'aria-pressed="true"', 'first' => 'aria-pressed="false"')), array(1, array('true', 'false', 'false'))),
    'selected button' => array($project(array('second' => 'aria-selected="true"'), array('b')), array(3, array('false', 'false', 'true'))),
    'no pressed button' => array($project(array('all' => 'aria-pressed="false"')), $none),
    'two pressed buttons name no single choice' => array($project(array('all' => 'aria-pressed="true"', 'first' => 'aria-pressed="true"')), $none),
    'a pressed button whose click shows other members than on load' => array($project(array('first' => 'aria-pressed="true"')), $none),
);
$failed = 0;
foreach ($rows as $name => [$actual, $expected]) {
    if ($actual === $expected) continue;
    $failed++;
    fwrite(STDERR, $name . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
}
$assert(0 === $failed, $failed . ' rows failed');
echo "Collection component pressed choice passed\n";
