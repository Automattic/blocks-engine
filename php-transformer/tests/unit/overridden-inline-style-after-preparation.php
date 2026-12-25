<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$assert = static function (bool $condition, string $label) use (&$failures): void {
    if ( ! $condition ) {
        $failures[] = $label;
    }
};

/** The compiled heading of a page whose author sheet is `$css`. */
$heading = static function (string $css, string $markup): string {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( array(
            'path' => 'index.html',
            'content' => '<!doctype html><html><head><title>t</title><style>' . $css . '</style></head><body><main>' . $markup . '</main></body></html>',
        ) ),
    ))->toArray();
    preg_match('/<!-- wp:heading.*?<!-- \/wp:heading -->/s', $result['serialized_blocks'] ?? '', $match);

    return $match[0] ?? '';
};

// Preparation reads the presentation of a heading around styled inline text
// before the overridden inline value is dropped.
$markup = '<div id="x"><h1 style="font-size:48px"><span>Posts</span></h1><p>Text</p></div>';
$overridden = $heading('#x h1{font-size:36px !important}#x span{color:red}', $markup);
$assert(str_contains($overridden, 'Posts'), 'The page compiles to a heading block.');
$assert(! str_contains($overridden, '48px'), 'An inline size an important author rule beats is not saved on the block.');

$kept = $heading('#x h1{font-size:36px}#x span{color:red}', $markup);
$assert(str_contains($kept, '"fontSize":"48px"'), 'An inline size that beats a normal author rule stays on the block.');

$important = $heading('#x h1{font-size:36px !important}#x span{color:red}', str_replace('48px', '48px !important', $markup));
$assert(str_contains($important, '48px'), 'An important inline size still beats an important author rule.');

if ( array() !== $failures ) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'Overridden inline style after preparation: 4 assertions passed.' . PHP_EOL;
