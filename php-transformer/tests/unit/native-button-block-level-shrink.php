<?php
declare(strict_types=1);

/**
 * The automatic width of a native `<button>` is fit-content even when it is
 * block-level, so it does not fill its line the way a `display:block` link
 * does. Its side margins place it; the inherited `text-align` does not. The
 * placement is saved as the core/buttons justification an owner can edit.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$button = '<button type="button" class="act">Play sound</button>';
$cases = array(
    'automatic side margins centre it'    => array('display:block;margin:10px auto 4px', '', $button, 'center', false),
    'an automatic left margin ends it'    => array('display:block;margin-left:auto', '', $button, 'right', false),
    'no automatic margin starts it'       => array('display:block', '', $button, '', false),
    'text-align does not move a block'    => array('display:block', 'text-align:center', $button, '', false),
    'text-align does not move a flex box' => array('display:flex', 'text-align:center', $button, '', false),
    'a sized ancestor does not widen it'  => array('display:block;margin:0 auto', 'width:300px', $button, 'center', false),
    'text-align moves an inline button'   => array('display:inline-block', 'text-align:center', $button, 'center', false),
    'a block link still fills its line'   => array('display:block', '', '<a href="/play" class="act">Play sound</a>', '', true),
);

$failures = array();
foreach ( $cases as $name => [$control, $card, $markup, $justification, $fills] ) {
    $out = ( new HtmlTransformer() )->transform(
        '<style>.card{' . $card . '}.act{padding:8px 16px;background:#07598f;color:#fff;' . $control . '}</style>'
        . '<main><div class="card"><p>Clip</p>' . $markup . '</div></main>'
    )->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $out['assets'] ?? array()));
    if ( 1 !== preg_match('/<!-- wp:buttons (\{.*?\}) -->/', (string) $out['serialized_blocks'], $wrapper) ) {
        $failures[] = $name . ': no core/buttons block';
        continue;
    }
    $actual = json_decode($wrapper[1], true, 512, JSON_THROW_ON_ERROR)['layout']['justifyContent'] ?? '';
    if ( $justification !== $actual ) {
        $failures[] = $name . ": justified '" . $actual . "', expected '" . $justification . "'";
    }
    if ( $fills !== ( 1 === preg_match('/\.wp-block-button\{width:100%/', $css) ) || ( ! $fills && str_contains($css, 'width:300px;max-width:100%') ) ) {
        $failures[] = $name . ': wrong button width';
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "Block-level native button width tests passed\n";
