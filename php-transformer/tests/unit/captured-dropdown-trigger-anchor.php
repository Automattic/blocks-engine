<?php
declare(strict_types=1);

/**
 * A dropdown that source script placed against its trigger opens there.
 *
 * The panel's inline position holds only for the layout it was captured in, so
 * the capture records the panel's offset from its trigger as well.
 *
 * captured-dropdown-trigger-anchor-browser.mjs runs the written fixture.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

$assert = static function (bool $value, string $message): void {
    if (!$value) {
        fwrite(STDERR, "FAIL $message\n");
        exit(1);
    }
};
$artifact = (require __DIR__ . '/../fixtures/source-placed-scoped-dropdown.php')(true);
$flag = CaptureEvidence::OBSERVED_PLACEMENT . '="true"';
$render = static function (string $anchor) use ($artifact, $flag, $assert): string {
    $artifact['files']['index.html'] = str_replace($flag, $flag . ' ' . CaptureEvidence::DIALOG_ANCHOR . '="' . htmlspecialchars($anchor, ENT_QUOTES) . '"', $artifact['files']['index.html'], $count);
    $assert($count > 0, 'the fixture has an observed panel');
    return render_core_dialogs((new ArtifactCompiler())->compile($artifact)->toArray()['serialized_blocks']);
};
$markup = $render('{"x":-205,"y":29}');
$assert(str_contains($markup, 'data-blocks-engine-dialog-anchor="-205 29"'), 'the native dropdown carries its offset from the trigger');
$assert(!str_contains($markup, CaptureEvidence::DIALOG_ANCHOR), 'the capture evidence itself is spent');
$assert(!str_contains($render('{"x":"1;color:red","y":29}'), 'data-blocks-engine-dialog-anchor'), 'an offset that is not two integers is ignored');

$definition = (new CapturedDialogBlockContract())->definition('custom/captured-dialog');
$card = static fn(int $index): string => '<article><button id="more-' . $index . '" type="button" aria-label="More" aria-expanded="false" aria-controls="panel-' . $index . '">+</button></article>';
$panel = static fn(int $index): string => '<div id="panel-' . $index . '" class="menu" style="top:' . (322 * $index) . 'px;right:24px" data-blocks-engine-presentation="dropdown"'
    . ' data-blocks-engine-placement="in-place" data-blocks-engine-dialog-anchor="-205 29" data-blocks-engine-triggers="more-' . $index . '"><button type="button">Share post</button></div>';
file_put_contents(sys_get_temp_dir() . '/captured-dropdown-trigger-anchor.json', json_encode(array(
    'html' => '<header></header><main>' . $card(1) . $card(2) . '<div style="position:relative">' . $panel(1) . $panel(2) . '</div></main>',
    'css' => 'body{margin:0}header{height:90px}article{position:relative;height:180px}article button{position:absolute;top:20px;right:40px;width:24px;height:24px;padding:0}'
        . '.menu{position:absolute;width:200px;height:52px}@media(max-width:600px){header{height:40px}article{height:300px}article:nth-of-type(2) button{right:auto;left:16px}}' . $definition['assets']['style.css'],
    'script' => $definition['view_js'],
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

echo "Captured dropdown trigger anchor contract passed\n";
