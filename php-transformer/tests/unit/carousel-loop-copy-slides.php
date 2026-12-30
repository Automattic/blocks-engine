<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A looping slider's copies of its own slides are dropped by structure: the
// list repeats one sequence of distinct slides, and the originals are the run
// without the class every copy shares (or come first when copies are not
// marked). Rendering of the marked case is covered by
// carousel-loop-copy-slides-browser.mjs.
$failures = array();
$slide = static fn (string $n, string $class = 'card'): string => '<li class="' . $class . '"><a href="/item-' . $n . '/"><img src="/' . $n . '.jpg" alt=""></a><h3>Item ' . $n . '</h3></li>';
$carousel = static function (array $slides): array {
    $html = '<!doctype html><html><head><title>Loop</title></head><body><div class="cards carousel"><button class="prev" aria-label="Previous">Previous</button><ul class="cards-track">'
        . implode('', $slides) . '</ul><button class="next" aria-label="Next">Next</button></div></body></html>';
    $blocks = (new HtmlTransformer())->transform($html, array())->toArray()['serialized_blocks'];
    if (1 !== preg_match('/<!-- wp:[^ ]+\/authored-carousel (\{.*?\}) -->/', $blocks, $match)) return array('slideCount' => null, 'blocks' => $blocks);
    return json_decode($match[1], true) + array('blocks' => $blocks);
};
$items = static fn (array $result): array => preg_match_all('/<h3[^>]*>Item ([A-Z])<\/h3>/', $result['blocks'], $m) ? $m[1] : array();

foreach (array(
    'copies appended without a marker' => array(array('A', 'B', 'C', 'D', 'A', 'B', 'C', 'D'), array(), array('A', 'B', 'C', 'D')),
    'marked copies on both sides' => array(array('C', 'D', 'A', 'B', 'C', 'D', 'A', 'B'), array(0, 1, 6, 7), array('A', 'B', 'C', 'D')),
    'distinct slides' => array(array('A', 'B', 'C', 'D'), array(), array('A', 'B', 'C', 'D')),
    'identical slides are authored' => array(array('A', 'A', 'A'), array(), array('A', 'A', 'A')),
    'a partial repeat is authored' => array(array('A', 'B', 'C', 'A', 'D'), array(), array('A', 'B', 'C', 'A', 'D')),
) as $label => [$sequence, $copies, $expected]) {
    $slides = array();
    foreach ($sequence as $index => $n) $slides[] = $slide($n, in_array($index, $copies, true) ? 'card card-copy' : 'card');
    $result = $carousel($slides);
    if (count($expected) !== ($result['slideCount'] ?? null)) $failures[] = $label . ': slideCount ' . var_export($result['slideCount'] ?? null, true) . ' !== ' . count($expected);
    if ($expected !== $items($result)) $failures[] = $label . ': slides ' . implode(',', $items($result)) . ' !== ' . implode(',', $expected);
    if (0 !== ($result['initialSlide'] ?? null)) $failures[] = $label . ': initialSlide ' . var_export($result['initialSlide'] ?? null, true) . ' !== 0';
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "carousel-loop-copy-slides: ok\n";
