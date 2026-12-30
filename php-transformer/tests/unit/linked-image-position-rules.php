<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$assertions = 0;

// core/image puts each photo's link in a figure of its own, where it is the
// only child. The rule must still reach the photos the source position names.
foreach (array(
    '.photos a:first-child' => array( 0 ),
    '.photos > :first-child' => array( 0 ),
    '.photos a:nth-child(2)' => array( 1 ),
    '.photos a:last-child' => array( 2 ),
    '.photos a:nth-child(5)' => array(),
) as $selector => $expected) {
    $photos = '';
    foreach (array( 'red', 'green', 'blue' ) as $name) {
        $photos .= '<a href="/' . $name . '"><img src="' . $name . '.jpg" alt="' . $name . '" width="800" height="600"></a>';
    }
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<!doctype html><html><head><title>T</title><style>.photos{display:grid}' . $selector . '{grid-row:1 / 4}</style></head><body><main><h1>Photos</h1><div class="photos">' . $photos . '</div></main></body></html>' ),
    ))->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => str_ends_with((string) ($asset['path'] ?? ''), '.css') ? (string) ($asset['content'] ?? '') : '', $result['assets']));
    preg_match_all('/([^{}]*)\{grid-row:1 \/ 4\}/', $css, $rules);
    $rule = implode(',', $rules[1]);
    preg_match_all('/<figure[^>]*><a [^>]*class="([^"]*)"/', $result['serialized_blocks'], $links);

    $reached = array();
    foreach ($links[1] as $index => $classes) {
        preg_match('/blocks-engine-semantic-[0-9a-f]+-\d+/', $classes, $marker);
        if (str_contains($rule, $marker[0] ?? 'no marker')) $reached[] = $index;
    }
    ++$assertions;
    if (3 !== count($links[1]) || $expected !== $reached) {
        $failures[] = $selector . ' reaches photos ' . json_encode($reached) . ' of ' . count($links[1]);
    }
    ++$assertions;
    if (preg_match('/a:[a-z-]+(?:\(\d\))?(?=,|$)/', $rule)) {
        $failures[] = $selector . ' still matches a link by its place in the figure: ' . $rule;
    }
}

if (array() !== $failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "linked-image-position-rules: {$assertions} assertions passed", PHP_EOL;
