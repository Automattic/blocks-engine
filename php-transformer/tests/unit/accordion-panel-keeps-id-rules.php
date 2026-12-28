<?php
/**
 * WordPress gives every accordion panel a generated id, so author rules naming
 * the source id must also reach the panel by its class.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$item = static fn (string $id, string $title): string => '<li class="item"><h3><button type="button" aria-expanded="true" aria-controls="' . $id . '"><span>' . $title . '</span></button></h3><div id="' . $id . '" role="region"><div class="in"><p>Dense data</p></div></div></li>';
$html = '<html><head><style>:is(#pn,[id^="pn__"]) .in{padding-bottom:30px}#pn{border-left:3px solid red}#other{border-top:2px solid blue}</style></head><body><main><section><h2>D</h2><ul class="list">'
    . $item('pn', 'Challenge') . $item('p2', 'Solution') . '</ul><div id="other"><p>Text</p></div></section></main></body></html>';
$result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => $html ) ) ))->toArray();
$css = '';
foreach ( $result['assets'] ?? array() as $asset ) {
    if ( 'css' === ( $asset['kind'] ?? '' ) && 'editor' !== ( $asset['role'] ?? '' ) ) {
        $css .= $asset['content'] ?? '';
    }
}

$class = 'blocks-engine-editor-anchor-pn';
$failed = 0;
foreach ( array(
    'The panel keeps its source id as a class' => 1 === preg_match('/<div[^>]*class="wp-block-accordion-panel [^"]*' . $class . '/', $result['serialized_blocks'] ?? ''),
    'A rule on the panel id also reaches that class' => str_contains($css, ':is(#pn,.' . $class . '){border-left:3px solid red}'),
    'So does a rule on content inside the panel' => str_contains($css, ':is(:is(#pn,.' . $class . '),[id^="pn__"]) .in{padding-bottom:30px}'),
    'An id WordPress leaves alone needs no alternative' => str_contains($css, '}#other{border-top:2px solid blue}'),
) as $message => $ok ) {
    if ( ! $ok ) {
        ++$failed;
        fwrite(STDERR, "FAIL: {$message}\n{$css}\n");
    }
}
if ( $failed > 0 ) {
    exit(1);
}
echo "Accordion panels keep id rules.\n";
