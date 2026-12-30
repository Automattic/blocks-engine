<?php
declare(strict_types=1);

/**
 * A positioned inline carrier keeps an uncaptured form control as raw HTML.
 * A control with captured native state converts natively there, as it does
 * anywhere else, so a hidden tag editor field outside a form no longer adds a
 * core/html block. The hidden wrapper stays hidden.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $state): array {
    $html = '<!doctype html><html><head><title>Post</title><style>'
        . '.footer .tags .field{display:block;position:relative;height:28px;margin:0 89px 5px 0}'
        . '.footer .tags .field .frame{position:absolute;top:0;left:0;right:0;bottom:0;border-style:solid;border-width:1px;opacity:.2}'
        . '.footer .tags .field .text{position:relative;z-index:10;box-sizing:border-box;width:100%;height:28px;padding:0 0 1px 9px;border:0}'
        . '</style></head><body><main><p>Post body.</p><div class="footer"><div class="tags"><div class="list"><a href="/tag/a/">#first</a> <a href="/tag/b/">#second</a></div>'
        . '<div style="display:none"> <span class="field"> <input type="text" class="text" title="Enter tags" value=""' . $state . '> <i class="frame"></i> </span>'
        . ' <span class="actions"><a href="/post/">Cancel</a> <a href="/post/">Save</a></span></div></div></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

    return array( (string) $result['serialized_blocks'], $css );
};

$failures = array();
[ $captured, $css ] = $compile(" data-blocks-engine-capture-native-control-state='{\"version\":1,\"kind\":\"input\",\"rendered\":false,\"type\":\"text\",\"value\":\"\",\"defaultValue\":\"\",\"checked\":false,\"defaultChecked\":false,\"indeterminate\":false}'");
if ( str_contains($captured, '<!-- wp:html') ) {
    $failures[] = 'the captured control is preserved as core/html';
}
if ( ! str_contains($captured, '<!-- wp:search') ) {
    $failures[] = 'the captured control does not convert to its native block';
}
if ( 1 !== preg_match('/<div class="wp-block-group (be-inline-geometry-[0-9a-f]+)"><!-- wp:group \{"className":"field /', $captured, $hidden)
    || ! str_contains($css, '.' . $hidden[1] . '{display:none}') ) {
    $failures[] = 'the hidden wrapper no longer hides the field';
}

[ $uncaptured ] = $compile('');
if ( 1 !== preg_match('/<!-- wp:html --><input type="text" class="text"/', $uncaptured) ) {
    $failures[] = 'an uncaptured control in the carrier is no longer preserved as raw HTML';
}

foreach ( $failures as $failure ) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
echo 'Positioned inline captured control native: ' . ( 4 - count($failures) ) . ' passed, ' . count($failures) . ' failed' . PHP_EOL;
exit(array() === $failures ? 0 : 1);
