<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Equal-height cards: a flex row stretches its columns to the tallest one and
// each card fills its column with `height:100%`. That percentage is definite,
// so the card's `1fr` row takes the spare height of a shorter card. As a
// content-sized track it leaves that height to the `auto` row above, which
// pushes the text under the picture down.
$failures = array();
$css = static function (string $html): string {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    return implode("\n", array_column($result['assets'] ?? array(), 'content'));
};
$card = static fn (string $text): string => '<div class="column"><div class="panel"><div class="card"><div class="picture"><img src="a.jpg" alt="Picture"></div><div class="copy"><h3>Title</h3><p>' . $text . '</p></div></div></div></div>';
$cards = $card('Short.') . $card('A much longer text that needs several lines.');
$rules = '.column{flex:1}.panel{height:100%}.card{display:grid;height:100%;grid-template-rows:auto 1fr}';
$kept = '/\.card\{[^}]*grid-template-rows:auto 1fr/';
$collapsed = '/\.card\{[^}]*grid-template-rows:auto minmax\(auto,max-content\)/';

$cases = array(
    'a card filling a stretched flex column' => array('.row{display:flex}' . $rules, $cards, $kept),
    'a card filling a stretched grid column' => array('.row{display:grid;grid-template-columns:1fr 1fr}' . $rules, $cards, $kept),
    'a conditional card filling a stretched column' => array('.row{display:flex}.column{flex:1}.panel{height:100%}@media (min-width:800px){.card{display:grid;height:100%;grid-template-rows:auto 1fr}}', $cards, $kept),
    'a card in a column nothing can make taller' => array('.row{display:flex}' . $rules, $card('Short.'), $collapsed),
    'a card in a row that does not stretch' => array('.row{display:flex;align-items:flex-start}' . $rules, $cards, $collapsed),
    'a card whose panel has no height' => array('.row{display:flex}' . str_replace('.panel{height:100%}', '', $rules), $cards, $collapsed),
    'a card in block columns' => array($rules, $cards, $collapsed),
);
foreach ( $cases as $name => [$style, $content, $expected] ) {
    $output = $css('<style>' . $style . '</style><div class="row">' . $content . '</div>');
    if ( ! preg_match($expected, $output) ) {
        $failures[] = "{$name}: expected {$expected}\n" . $output;
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n\n", $failures) . "\n");
    exit(1);
}

echo "percentage-height-grid-fractional-row: ok\n";
