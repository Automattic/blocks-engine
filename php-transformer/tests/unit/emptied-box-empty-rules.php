<?php
declare(strict_types=1);

/**
 * A box whose only content is unseen (an unused list, whitespace) is saved
 * without it. Where an author rule asks for `:empty`, the saved box must
 * still answer as the source box did.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
foreach ( array(
    'margin behind :not(:empty)' => array( '.info :not(:empty).box{margin-bottom:32px}', '<div class="box"><div><ul></ul></div></div>', true ),
    'hidden when empty, holds an element' => array( 'div:empty{display:none}.box{height:40px;background:#c30}', '<div class="box"><span></span></div>', true ),
    'hidden when empty, holds whitespace' => array( 'div:empty{display:none}.box{height:40px;background:#c30}', '<div class="box"> </div>', true ),
    'empty in the source' => array( 'p:empty{display:none}.box:empty{height:40px;background:#c30}', '<div class="box"><!-- none --></div>', false ),
    'no rule asks' => array( 'p:empty{display:none}.box{height:40px;background:#c30}', '<div class="box"><span></span></div>', false ),
) as $case => [ $css, $box, $filled ] ) {
    $markup = (string) ( new HtmlTransformer() )->transform(
        '<style>.info{display:flow-root}' . $css . '</style><main><div class="info"><p>Text</p>' . $box . '</div><p>After</p></main>',
        array( 'static_site' => true )
    )->toArray()['serialized_blocks'];
    $html = (string) preg_replace('/<!--.*?-->|\n/s', '', $markup);
    if ( 1 !== preg_match('/<div class="[^"]*\bbox\b[^"]*"[^>]*>(<div|<\/div>)/', $html, $match) || $filled !== ( '<div' === $match[1] ) ) {
        $failures[] = $case . ': ' . $html;
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, "FAIL emptied-box-empty-rules\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "PASS emptied-box-empty-rules\n";
