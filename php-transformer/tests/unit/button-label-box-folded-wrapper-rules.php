<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A box kept inside a button label keeps what rules through its folded
 * wrapper gave it.
 *
 * `.wrap .in{font-size:14px}` stopped matching once `.wrap` folded into the
 * button, so the weaker `.in{font-size:16px}` set the label's size.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$tag = static function (string $css) use ($assert): string {
    $html = '<!doctype html><html lang="en"><head><title>Label</title><style>button{background:none;border:0;padding:16px}.ph{--s:14px}'
        . '.in{font-size:16px}.tx{color:red}.ed{height:0;display:block}' . $css . '</style></head><body><main><p>Intro</p><div class="ph">'
        . '<button class="b"><div class="wrap"><div class="in"><span class="ed">Write</span><span class="tx">Write</span></div></div></button></div></main></body></html>';
    $blocks = (string) ((new ArtifactCompiler())->compile(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $html))
    )->toArray()['serialized_blocks'] ?? '');
    $assert(1 === preg_match('/<span class="in"[^>]*>/', $blocks, $found), 'The label keeps its box. Got: ' . $blocks);

    return $found[0];
};

$sized = $tag('.wrap .in{font-size:var(--s)!important}');
$assert('<span class="in" style="font-size:14px">' === $sized, 'The box keeps the size set through its wrapper. Got: ' . $sized);

// Negatives: rules that still match, that lose, or that change by breakpoint.
$assert('<span class="in">' === $tag(''), 'A box with only its own rules states nothing.');
$assert('<span class="in">' === $tag('.wrapper .in{font-size:14px}'), 'A rule for another wrapper is not carried.');
$assert('<span class="in">' === $tag('.wrap .in{font-size:14px}.in{font-size:16px!important}'), 'A rule that loses is not carried.');
$assert('<span class="in">' === $tag('.wrap .in{font-size:14px}@media (max-width:600px){.wrap .in{font-size:12px}}'), 'A size that changes by breakpoint is not frozen.');

echo "button-label-box-folded-wrapper-rules: ok\n";
