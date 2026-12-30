<?php
declare(strict_types=1);

/**
 * A captured dropdown opens from the controls of a repeated post card.
 *
 * A post loop repeats one card, so the card's controls lose the ids that named
 * a single post. The panel was bound to those ids only and never opened.
 *
 * captured-dropdown-repeated-card-browser.mjs runs the written fixture.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

$definition = (new CapturedDialogBlockContract())->definition('custom/captured-dialog');
$script = $definition['view_js'];
if (!str_contains($script, "[" . CaptureEvidence::DIALOG_TRIGGER . '][aria-controls="') || str_contains($script, '__DIALOG_TRIGGER__')) {
    fwrite(STDERR, "FAIL a panel whose control ids are gone looks up the controls that name it\n");
    exit(1);
}

$card = '<article style="height:300px;position:relative"><button type="button" aria-label="More" aria-expanded="false" aria-controls="share-panel" '
    . CaptureEvidence::DIALOG_TRIGGER . '="share-panel" style="position:absolute;top:20px;right:40px;width:24px;height:24px">+</button></article>';
$panel = '<div id="share-panel" class="data-blocks-engine-capture-dialog" style="position:absolute;top:50px;right:40px;width:200px" data-blocks-engine-presentation="dropdown"'
    . ' data-blocks-engine-placement="in-place" data-blocks-engine-triggers="more-button-post-1"><button type="button">Share post</button></div>';
file_put_contents(sys_get_temp_dir() . '/captured-dropdown-repeated-card.json', json_encode(array(
    'html' => '<main style="position:relative;width:800px">' . str_repeat($card, 3) . $panel . '</main>',
    'css' => 'body{margin:0}' . $definition['assets']['style.css'], 'script' => $script,
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

echo "Captured dropdown repeated card contract passed\n";
