<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An inline `font-size: x-small` renders 10px, and the design system measures
// it as 10px. The block must read that preset instead of keeping the keyword.
$compile = static function (string $body): array {
    $html = '<!doctype html><html><head><style>body{font:16px/1.5 Georgia,serif;color:#222;background:#fff}.note{font-size:10px}</style></head><body><main>' . $body . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $paragraphs = array();
    foreach (array_column($plan['pages'], 'canonical_block_markup') as $markup) {
        preg_match_all('/<!-- wp:paragraph (\{.*?\}) -->\s*<p[^>]*>(?:<[^>]+>)*([^<]+)/', $markup, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) $paragraphs[$match[2]] = json_decode($match[1], true);
    }
    return $paragraphs;
};
$assert = static function (bool $ok, string $message, array $actual): void {
    if (!$ok) throw new RuntimeException($message . ' ' . json_encode($actual));
};
$notes = '<p class="note">First caption</p><p class="note">Second caption</p><p style="font-size:10px">Pixel note</p>';

$bound = $compile($notes . '<p style="font-size:x-small">Keyword note</p><p style="font-size:X-Small">Mixed case note</p><p style="font-size:120%">Relative note</p>');
$preset = $bound['Pixel note']['fontSize'] ?? null;
$assert(is_string($preset), 'The pixel size names a preset.', $bound);
foreach (array('Keyword note', 'Mixed case note') as $text) {
    $assert($preset === ($bound[$text]['fontSize'] ?? null) && !isset($bound[$text]['style']['typography']['fontSize']), $text . ' reads the preset its keyword renders.', $bound);
}
$assert('120%' === ($bound['Relative note']['style']['typography']['fontSize'] ?? null), 'A size relative to the parent stays as written.', $bound);

// Browsers size keywords from a smaller table in bare `monospace`, so 10px
// would change that text.
$mono = $compile($notes . '<p style="font-size:x-small;font-family:monospace">Mono note</p>');
$assert('x-small' === ($mono['Mono note']['style']['typography']['fontSize'] ?? null), 'A keyword stays beside bare monospace text.', $mono);
echo "Font size keyword preset binding passed.\n";
