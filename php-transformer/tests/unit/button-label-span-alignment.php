<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A span kept inside a button label keeps the alignment its class gives it.
 *
 * Its box was carried inline without `vertical-align`, and a tag reset
 * (`span{vertical-align:baseline}`) then beat the class rule: an icon sat on
 * the baseline and made its button taller than the source's.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$style = static function (string $css) use ($assert): string {
    $html = '<!doctype html><html lang="en"><head><title>Like</title><style>'
        . 'span{margin:0;padding:0;border:0;background:0 0;vertical-align:baseline}.b{background:none;border:0;padding:0;font-size:14px;line-height:1}'
        . '.sr{position:absolute!important;width:1px!important;height:1px!important;overflow:hidden!important}'
        . '.r{display:inline-flex;align-items:center;gap:4px}.i{display:inline-block;width:19px;height:19px}' . $css . '</style></head>'
        . '<body><main><p>Intro</p><div class="row"><button class="b" aria-label="Like"><span class="sr">Not liked</span><span class="r"><span class="i">'
        . '<svg width="19" height="19" viewBox="0 0 19 19"><path d="M1 1h9v9z"/></svg></span></span></button></div></main></body></html>';
    $blocks = (string) ((new ArtifactCompiler())->compile(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $html))
    )->toArray()['serialized_blocks'] ?? '');
    $assert(1 === preg_match('/<span class="i" style="([^"]*)"/', $blocks, $found), 'The icon span stays in the label. Got: ' . $blocks);

    return $found[1];
};

$aligned = $style('.i{vertical-align:middle}');
$assert(str_contains($aligned, 'vertical-align:middle'), 'The span keeps its place in the line. Got: ' . $aligned);

// Negatives: nothing beyond the initial values, and no frozen breakpoint.
$assert(!str_contains($style(''), 'align'), 'A baseline span states no alignment.');
$assert(!str_contains($style('.i{vertical-align:middle}@media (max-width:600px){.i{vertical-align:top}}'), 'vertical-align'), 'An alignment that changes by breakpoint is not frozen.');

echo "button-label-span-alignment: ok\n";
