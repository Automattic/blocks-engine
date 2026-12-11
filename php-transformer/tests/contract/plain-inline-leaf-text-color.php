<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A plain span lowered directly to core/paragraph owns its text paint, not
// the grid around it. Resolve the same class recipe in each item's scope.
$css = '.item{display:grid;position:relative;min-height:100px}'
    . '.caption{position:absolute;top:0;left:0;color:var(--ink)}';
$html = '<main><div class="item" style="--ink:#314272"><span class="caption">Evening</span><p>Body text.</p></div>'
    . '<div class="item" style="--ink:#79482d"><span class="caption">Morning</span><p>More body text.</p></div></main>';
$transform = static fn (string $extra = ''): string => (new HtmlTransformer())->transform(
    '<!doctype html><html><head><style>' . $css . $extra . '</style></head><body>' . $html . '</body></html>'
)->toArray()['serialized_blocks'];
$check = static function (string $markup, string $label, ?string $color): void {
    if (1 !== preg_match('/<!-- wp:paragraph (\{(?:(?!-->).)*\}) --><p class="([^"]+)"[^>]*>' . $label . '<\/p>/', $markup, $match)) {
        throw new RuntimeException($label . ': expected a native paragraph');
    }
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    if ($color !== ($attrs['style']['color']['text'] ?? null)
        || (null !== $color) !== in_array('has-text-color', explode(' ', $match[2]), true)) {
        throw new RuntimeException($label . ': expected paragraph colour ' . ($color ?? 'to stay in CSS') . ': ' . $match[0]);
    }
};
$markup = $transform();
$check($markup, 'Evening', '#314272');
$check($markup, 'Morning', '#79482d');
$check($transform('.caption:hover{color:#594369}'), 'Evening', null);
$check($transform('@media(max-width:600px){.caption{color:#594369}}'), 'Evening', null);

echo "Plain inline leaf text colour contract passed.\n";
