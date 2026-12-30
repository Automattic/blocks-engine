<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

// A semantic mark inherits when its source did, owns a static authored colour,
// and leaves conditional colour to the projected cascade.
$mark = static function (string $rules): array {
    $html = '<!DOCTYPE html><html><head><style>body{color:#f0e9fa;background:#0f0a1c}.fields .t{}' . $rules . '</style></head>'
        . '<body><ul class="fields"><li><a href="/work.html#identity"><span class="t">Brand identity</span><img src="/media/a.webp" alt=""></a></li></ul></body></html>';
    $result = (new HtmlTransformer())->transform($html, array('source' => 'website/index.html'))->toArray();
    if (1 !== preg_match('/<mark\b[^>]*>Brand identity/', $result['serialized_blocks'], $match)) {
        throw new RuntimeException('Missing semantic mark carrier: ' . $result['serialized_blocks']);
    }
    if (!str_contains($match[0], 'blocks-engine-role-semantic')) {
        throw new RuntimeException('Expected a semantic carrier: ' . $match[0]);
    }
    return array($match[0], SourceDeclarations::parse(preg_match('/style="([^"]*)"/', $match[0], $style) ? html_entity_decode($style[1]) : ''));
};

[, $inherits] = $mark('');
if ('inherit' !== ($inherits['color'] ?? null) && !isset($inherits['--blocks-engine-richtext-marker'])) {
    throw new RuntimeException('Colour-inheriting semantic mark must restate color:inherit, got ' . json_encode($inherits));
}

[$tag, $static] = $mark(':root{--ink:#48564a}.fields .t{color:var(--ink)}.t{color:#f00}');
if ('#48564a' !== ($static['color'] ?? null) || ! str_contains($tag, ' has-inline-color"')) {
    throw new RuntimeException('Static contextual colour must be carried as a native RichText colour: ' . $tag);
}

foreach (array(
    '.t:hover{color:#f00}',
    '.fields .t{color:#f00}.fields a:hover .t{color:#0f0}',
    '.fields .t{color:#f00}@media(max-width:600px){.fields .t{color:#0f0}}',
    ':root{--ink:#f00}.fields .t{color:var(--ink)}@media(max-width:600px){:root{--ink:#0f0}}',
    '.fields .t{color:#f00!important}',
) as $rule) {
    [, $authored] = $mark($rule);
    if (isset($authored['color'])) {
        throw new RuntimeException('Author colour rule ' . $rule . ' must keep owning the mark colour, got ' . json_encode($authored));
    }
}

echo "Semantic mark inherited colour passed\n";
