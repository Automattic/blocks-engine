<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A menu row's price is a text-only span in a justify-between flex row, styled
// by utility classes that only set text properties: `white-space:nowrap` and
// `font-weight`. Like any typography-only flex item, the span is the paragraph
// itself. white-space (and its text-wrap / white-space-collapse longhands) is
// an inherited text property that adds no box, just like font-weight. Without
// it on that list, every price became a group around a paragraph that
// inherits the group's typography. On a 17-item menu those wrappers made the
// page block_wrapper_heavy (loop signature 8a150cf0d07b).
$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$css = '*,:after,:before{box-sizing:border-box;border:0 solid;margin:0;padding:0}ul{list-style:none}'
    . 'h3{font-size:inherit;font-weight:inherit}.menu{font-family:Georgia,serif;font-size:16px;line-height:1.5;width:300px}'
    . '.flex{display:flex}.justify-between{justify-content:space-between}.gap-6{gap:24px}.text-xl{font-size:20px}.text-sm{font-size:14px}'
    . '.whitespace-nowrap{white-space:nowrap}.text-nowrap{text-wrap:nowrap}.font-semibold{font-weight:600}';
$item = static fn(string $name, string $note, string $class, string $price): string => '<li class="flex justify-between gap-6"><div><h3 class="text-xl">' . $name . '</h3><p class="text-sm">' . $note . '</p></div>'
    . '<span class="' . $class . ' font-semibold">' . $price . '</span></li>';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><ul class="menu">'
    . $item('Espresso', 'House blend, pulled short and sweet.', 'whitespace-nowrap', 'From $4.00 each')
    . $item('Flat White', 'Velvety microfoam over a double shot.', 'text-nowrap', 'From $5.00 each')
    . '</ul></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');

foreach (array('whitespace-nowrap' => 'From $4.00 each', 'text-nowrap' => 'From $5.00 each') as $class => $price) {
    $assert(1 === preg_match('/<p class="[^"]*\b' . $class . '\b[^"]*\bfont-semibold\b[^"]*">' . preg_quote($price, '/') . '<\/p>/', $markup), $class . ': the price span is one paragraph carrying its classes' . "\n" . $markup);
    $assert(1 !== preg_match('/<div class="wp-block-group[^"]*\b' . $class . '\b/', $markup), $class . ': no group wraps the price paragraph' . "\n" . $markup);
}

// The paragraph must lay out as the span did: the same unwrapped line at the
// same weight and position, in a row too narrow for the price to fit wrapped.
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ('' === $chrome) throw new RuntimeException('Chromium is required for the nowrap price contract.');
$probe = '<script>document.body.dataset.measured=JSON.stringify([...document.querySelectorAll("li")].map(li=>{const price=li.lastElementChild;const range=document.createRange();range.selectNodeContents(price);const r=range.getBoundingClientRect();const lis=li.getBoundingClientRect();'
    . 'return [price.textContent,getComputedStyle(price).fontWeight,range.getClientRects().length,Math.round(r.left-lis.left),Math.round(r.top-lis.top),Math.round(r.width),Math.round(lis.height)]}));</script>';
$measure = static function (string $document) use ($chrome, $probe): ?array {
    $base = tempnam(sys_get_temp_dir(), 'nowrap-price-');
    $temp = $base . '.html';
    unlink($base);
    file_put_contents($temp, str_replace('</body>', $probe . '</body>', $document));
    try {
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --window-size=800,600 --dump-dom ' . escapeshellarg('file://' . $temp) . ' 2>/dev/null');
    } finally {
        unlink($temp);
    }
    preg_match('/data-measured="([^"]*)"/', $output, $match);
    return json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
};
$source = $measure($html);
$assert(is_array($source) && 2 === count($source) && 1 === $source[0][2] && '600' === $source[0][1], 'Unexpected source measurement: ' . json_encode($source));
$native = $measure('<!doctype html><html><head><style>' . implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')) . '</style></head><body>' . $markup . '</body></html>');
$assert($native === $source, 'The price paragraph lays out as the source span: ' . json_encode(array('source' => $source, 'native' => $native)));

echo "Nowrap flex item text span paragraph contract passed.\n";
