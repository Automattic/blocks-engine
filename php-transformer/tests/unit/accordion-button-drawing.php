<?php
/** A drawing inside an accordion's button stays in the title; only an arrow takes core's icon slot. */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$art   = '<svg class="art" viewBox="0 0 200 120"><rect width="200" height="120" fill="#f50"/></svg>';
$fixed = '<svg width="100" height="60" viewBox="0 0 200 120"><rect width="200" height="120" fill="#f50"/></svg>';
$arrow = '<svg width="16" height="16" viewBox="0 0 16 16"><path d="M2 5l6 6 6-6" stroke="#000" fill="none"/></svg>';
$photo = '<img aria-hidden="true" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="90" height="50" alt="">';

// Label contents => images in each title, and whether the arrow is the block's icon.
$cases = array(
    'drawing sized by CSS'  => array($art . 'Lamp', 1, false),
    'drawing and arrow'     => array($fixed . 'Lamp' . $arrow, 1, true),
    'hidden image'          => array($photo . 'Lamp', 1, false),
    'arrow after the label' => array('Lamp' . $arrow, 0, true),
    'arrow before it'       => array($arrow . 'Lamp', 0, true),
);

$failures = 0;
foreach ( $cases as $name => [ $label, $images, $hasArrow ] ) {
    $row  = static fn (int $id): string => '<div><button aria-expanded="false" aria-controls="p' . $id . '">' . $label . '</button><div id="p' . $id . '" hidden>Details</div></div>';
    $html = '<!doctype html><html><head><style>.art{width:100%}</style></head><body><main><div>' . $row(1) . $row(2) . '</div></main></body></html>';
    $out  = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();

    preg_match_all('/toggle-title">(.*?)<\/span>/s', $out['serialized_blocks'], $titles);
    $found = array_map(static fn (string $title): int => substr_count($title, '<img'), $titles[1]);
    $icon  = 2 === substr_count($out['serialized_blocks'], 'M2 5l6 6 6-6');
    if ( array($images, $images) !== $found || $hasArrow !== $icon || array() !== ( $out['fallbacks'] ?? array() ) ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $name . ': images ' . json_encode($found) . ', arrow ' . json_encode($icon) . ', fallbacks ' . count($out['fallbacks'] ?? array()) . "\n");
    }
}

echo 'Accordion button drawing: ' . $failures . " failure(s)\n";
exit($failures > 0 ? 1 : 0);
