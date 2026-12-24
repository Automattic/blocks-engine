<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * An inline style that removes a border its class paints stays on the block.
 *
 * The class rule still reaches the block, so a dropped `border-width:0` let
 * the class border paint and pushed the content in by its width.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$border = static function (string $css, string $inline) use ($assert): ?array {
    $html = '<!doctype html><html lang="en"><head><title>Cards</title><style>div{border:0}' . $css . '.card{padding:9px}</style></head>'
        . '<body><main><p>Intro</p><div class="card" style="' . $inline . '"><h2>One</h2><p>Two</p></div></main></body></html>';
    $blocks = (string) ((new ArtifactCompiler())->compile(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $html))
    )->toArray()['serialized_blocks'] ?? '');
    $assert(1 === preg_match('/<!-- wp:group (\{"className":"card[^\n]*?\}) -->/', $blocks, $found), 'The card stays a group. Got: ' . $blocks);

    return json_decode($found[1], true)['style']['border'] ?? null;
};

$painted = '.card{border-style:solid;border-width:1px;border-color:#ccc}';
foreach (array('border-width:0', 'border-width:0px;color:red', 'border:0', 'border:none', 'border-style:none') as $inline) {
    $assert(array('width' => '0px') === $border($painted, $inline), $inline . ' keeps the class border off. Got: ' . json_encode($border($painted, $inline)));
}
$assert(array('width' => '0px') === $border('@media (min-width:600px){.card{border:1px solid #ccc}}', 'border:0'), 'A border only a condition paints is kept off too.');

// Negatives: nothing to clear, and a reset that does not win.
$assert(null === $border('', 'border:0'), 'A reset over no border adds nothing.');
$assert('1px' === ($border($painted, 'color:red')['width'] ?? null), 'A class border with no inline reset stays.');
$assert('0px' !== ($border('.card{border:1px solid #ccc !important}', 'border:0')['width'] ?? null), 'An important class border still beats the inline reset.');

echo "inline-border-reset-over-class-border: ok\n";
