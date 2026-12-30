<?php
declare(strict_types=1);

/** Content a page hides only once its startup script marked the root stays readable after the import drops that script. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$repairs = static function (string $css, string $body): string {
    $html = '<!doctype html><html class="js" lang="en" data-blocks-engine-capture-script-class="js"><head><title>T</title><style>' . $css . '</style></head><body>' . $body . '</body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $rules = '';
    foreach ( $result['source_reports']['wordpress_site_plan']['writes'] as $write ) {
        if ( 1 === preg_match('~/engine-support-after-author-[^/]*\.css$~', $write['target_path'] ?? '') ) {
            preg_match_all('~:root [^{}]*\{[^{}]*(?:display:revert|visibility:visible|max-height:none)[^{}]*\}~', $write['payload']['data'] ?? '', $found);
            $rules .= implode('', $found[0]);
        }
    }
    return $rules;
};
$question = static fn (int $n): string => '<div class="faq"><h2><button type="button" aria-expanded="false" aria-controls="a' . $n . '">Question ' . $n . '</button></h2><div class="answer" id="a' . $n . '"><p>Answer ' . $n . '.</p></div></div>';

$failures = 0;
foreach ( array(
    // Core gives an accordion panel its own id, so the repair names the class that carries the source's.
    'accordion' => array( '.js .answer{display:none}.js .open .answer{display:block}', '<main><h1>Cafe</h1>' . $question(1) . $question(2) . '</main>', ':root .blocks-engine-editor-anchor-a1{display:revert!important}:root .blocks-engine-editor-anchor-a2{display:revert!important}' ),
    'accordion without the class' => array( '.answer{max-height:0;overflow:hidden}', '<main><h1>Cafe</h1>' . $question(1) . $question(2) . '</main>', ':root .blocks-engine-editor-anchor-a1{max-height:none!important;overflow:visible!important}:root .blocks-engine-editor-anchor-a2{max-height:none!important;overflow:visible!important}' ),
    'plain button' => array( '.js .answer{display:none}', '<main><button type="button">Question</button><div class="answer"><p>Answer.</p></div></main>', ':root .answer{display:revert!important}' ),
    'section shown on scroll' => array( '.js .reveal{visibility:hidden}', '<main><section class="reveal"><p>Text</p></section></main>', ':root .reveal{visibility:visible!important}' ),
    'hidden without the class too' => array( '.js .note{display:none}.note{display:none}', '<main><div class="note"><p>Text</p></div></main>', '' ),
    'menu in the header' => array( '.js .menu{display:none}', '<header><button type="button">Menu</button><ul class="menu"><li><a href="/a">A</a></li></ul></header><main><p>Text</p></main>', '' ),
) as $case => [$css, $body, $expected] ) {
    $actual = $repairs($css, $body);
    if ( $expected !== $actual ) {
        fwrite(STDERR, 'FAIL ' . $case . ': ' . $actual . PHP_EOL);
        ++$failures;
    }
}
if ( 0 < $failures ) {
    exit(1);
}
echo "script class hidden content: passed\n";
