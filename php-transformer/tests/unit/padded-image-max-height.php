<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #9271: a border-box max-height includes the image's own padding. The figure
// takes the padding with the author's class, so the image inside it must be
// capped at what is left. The cap is null where nothing may be added.
$reset = '*{box-sizing:border-box}';
$cases = array(
    'padding moves with the class' => array($reset . '.frame{padding:4px}.photo{max-height:20rem}', 'calc(20rem - 4px - 4px)'),
    'uneven sides' => array($reset . '.frame{padding:4px 9px 1rem}.photo{max-height:320px}', 'calc(320px - 4px - 1rem)'),
    'one side' => array($reset . '.frame{padding-bottom:1rem}.photo{max-height:20rem}', 'calc(20rem - 1rem)'),
    'logical padding' => array($reset . '.frame{padding-block:2px 6px}.photo{max-height:20rem}', 'calc(20rem - 2px - 6px)'),
    'bare img padding stays on the image' => array($reset . 'img{padding:4px}.photo{max-height:20rem}', null),
    'content-box cap excludes padding' => array('.frame{padding:4px}.photo{max-height:20rem}', null),
    'inline padding only' => array($reset . '.frame{padding:0 4px}.photo{max-height:20rem}', null),
    'uncapped' => array($reset . '.frame{padding:4px}.photo{width:100%}', null),
    'cap set at one breakpoint' => array($reset . '.frame{padding:4px}@media (min-width:700px){.photo{max-height:20rem}}', null),
);
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
$failures = 0;
foreach ( $cases as $name => [$css, $expected] ) {
    $html = '<!doctype html><html><head><style>' . $css . '.photo{width:100%;aspect-ratio:3/2;object-fit:cover}</style></head><body><main><p>Hat</p><img class="frame photo" src="hat.png" alt="Hat" width="960" height="640"></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'hat.png' => $png)))->toArray();
    $caps = array();
    array_walk_recursive($result['source_reports']['wordpress_site_plan'], static function (mixed $value) use (&$caps): void {
        if ( is_string($value) && preg_match_all('/(\.be-inline-geometry-[0-9a-f]+)[^{},]* img\{max-height:(calc\([^}]*\))\}/', $value, $matches, PREG_SET_ORDER) ) {
            foreach ( $matches as $match ) $caps[$match[2]] = substr($match[1], 1);
        }
    });
    $actual = array_key_first($caps);
    if ( $actual !== $expected || (null !== $expected && ! str_contains($result['serialized_blocks'], $caps[$expected])) ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $name . ': expected ' . ($expected ?? 'no cap') . ', got ' . ($actual ?? 'no cap') . PHP_EOL);
    }
}
exit($failures > 0 ? 1 : 0);
