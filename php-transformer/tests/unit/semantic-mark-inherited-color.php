<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

// #8218: a semantic <mark> carrier whose source span inherits its colour must
// keep inheriting instead of falling back to the user-agent `mark` colour,
// while an author rule that colours the span (#7534) keeps winning.
$markStyle = static function (string $rules): array {
    $html = '<!DOCTYPE html><html><head><style>body{color:#f0e9fa;background:#0f0a1c}.fields .t{}' . $rules . '</style></head>'
        . '<body><ul class="fields"><li><a href="/work.html#identity"><span class="t">Brand identity</span><img src="/media/a.webp" alt=""></a></li></ul></body></html>';
    $result = (new HtmlTransformer())->transform($html, array('source' => 'website/index.html'))->toArray();
    if (1 !== preg_match('/<mark\b[^>]*>Brand identity/', $result['serialized_blocks'], $match)) {
        throw new RuntimeException('Missing semantic mark carrier: ' . $result['serialized_blocks']);
    }
    if (!str_contains($match[0], 'blocks-engine-role-semantic')) {
        throw new RuntimeException('Expected a semantic carrier: ' . $match[0]);
    }
    return SourceDeclarations::parse(preg_match('/style="([^"]*)"/', $match[0], $style) ? html_entity_decode($style[1]) : '');
};

$inherits = $markStyle('');
if ('inherit' !== ($inherits['color'] ?? null) && !isset($inherits['--blocks-engine-richtext-marker'])) {
    throw new RuntimeException('Colour-inheriting semantic mark must restate color:inherit, got ' . json_encode($inherits));
}

foreach (array('.fields .t{color:#f00}', '.t:hover{color:#f00}') as $rule) {
    $authored = $markStyle($rule);
    if (isset($authored['color'])) {
        throw new RuntimeException('Author colour rule ' . $rule . ' must keep owning the mark colour, got ' . json_encode($authored));
    }
}

echo "Semantic mark inherited colour passed\n";
