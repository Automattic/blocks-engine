<?php
declare(strict_types=1);

/**
 * Radio pills: the chosen pill's rule must be able to repaint the label text,
 * and a rule on `fieldset` must reach the group it becomes (#10426).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        throw new RuntimeException($message);
    }
};

$pill = '<label class="chip"><input type="radio" name="kind" checked><span>All</span></label>';
$html = '<style>fieldset{border:0;padding:0;display:flex}.chip span{padding:9px;background:white;color:black}'
    . '.chip input:checked + span{background:#34101b;color:white}</style>'
    . '<main><h1>Homes</h1><form><fieldset><legend>Type</legend>' . $pill . $pill . '</fieldset></form></main>';
$result = ( new HtmlTransformer() )->transform($html, array( 'static_site' => true ))->toArray();
$markup = $result['serialized_blocks'];

$assert(1 === preg_match('/<label class="chip"><input[^>]*><span[^>]*style="([^"]*)"/', $markup, $span), 'The pill keeps its label text: ' . $markup);
$assert(! str_contains($span[1], 'white') && ! str_contains($span[1], 'black'), 'The unchosen colours are not written inline, where they beat the chosen ones: ' . $span[1]);
$assert(str_contains($span[1], 'padding:9px'), 'A value no state changes stays on the text: ' . $span[1]);

$css = implode('', array_column($result['assets'], 'content'));
$assert(1 === preg_match('/\.(blocks-engine-source-fieldset-[\w-]+)[^{]*\{[^}]*display:flex/', $css, $marker), 'The fieldset rule is rewritten to its source marker');
$assert(1 === preg_match('/<div class="[^"]*' . $marker[1] . '[^"]*"><!-- wp:[^>]*authored-input/', $markup), 'The group holding the pills carries the marker: ' . $markup);

echo "Choice pill checked style passed.\n";
