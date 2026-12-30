<?php
declare(strict_types=1);

/**
 * A shared header compiles on its own and ships its stylesheet projection on
 * every route. A pseudo-element rule for an element the header does not
 * contain must stay with the pages that own it: left raw, it paints on the
 * block wrapper that carries the source class, beside the lowered button.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = '.tip{position:relative;opacity:0;padding:14px;border:0;background:#283945;color:#fff}'
    . '.tip::after{content:"";position:absolute;right:-7px;border:7px solid #283945}'
    . '.top{position:relative;padding:8px}.top::before{content:"";position:absolute;height:3px;background:#c00}'
    . '.top > ::after{content:"*"}';
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
    . '<header class="top"><a href="/">Brand</a><nav><ul><li><a href="/a">Alpha</a></li><li><a href="/b">Beta</a></li></ul></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Text.</p></main>'
    . '<div class="dock"><button type="button" class="tip">Need help choosing?</button></div></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'content' => $page('First')),
    array('path' => 'website/second/index.html', 'content' => $page('Second')),
    array('path' => 'website/style.css', 'content' => $css),
)))->toArray();

$sheet = '';
foreach ( $result['source_reports']['compiled_site']['assets'] ?? array() as $asset ) {
    if ( 'website/style.css' === ($asset['path'] ?? '') ) $sheet = (string) $asset['content'];
}
$failures = array();
$check = static function (bool $condition, string $message) use (&$failures, $sheet): void {
    if ( ! $condition ) $failures[] = $message . ': ' . $sheet;
};
$check(1 !== preg_match('/(?:^|[},])\s*\.tip::after\s*[,{]/', $sheet), 'the header projection must not ship the page button\'s raw ::after rule');
$check(1 === preg_match('/\.wp-block-button__link\)[^{},]*::after/', $sheet), 'the arrow stays on the lowered button');
$check(1 === preg_match('/\.top[^{},]*::before/', $sheet), 'the header keeps the pseudo-element of its own element');
$check(1 === preg_match('/\.top[^{},]*>[^{},]*::after/', $sheet), 'a combinator-ended host matches any element of the header');
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Shared part pseudo-element rules passed\n";
