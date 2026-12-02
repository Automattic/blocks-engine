<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A Stencil top banner: an inline-block cell zeroes font-size to kill
// whitespace gaps, and the cell's lone span restores it by a type selector.
// The span's text and link must keep that size in the native output; split
// into separate paragraphs without the span, they inherit 0 and vanish.
$html = '<!doctype html><html><head><style>.static-banner{font-size:0;padding:8px 0}'
    . '.static-banner .static-banner-left,.static-banner .static-banner-right{display:inline-block;width:50%}'
    . '.static-banner .static-banner-left p{font-size:10px;margin:0}.static-banner .static-banner-right span{font-size:10px}</style></head>'
    . '<body><div class="static-banner"><div class="static-banner-left"><p>1 Year Warranty</p></div>'
    . '<div class="static-banner-right"><div class="store-number"><span>phone: <a href="tel:651-633-0095">651-633-0095</a></span></div></div></div></body></html>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
$native = '<!doctype html><html><head><style>' . $css . '</style></head><body>' . $markup . '</body></html>';

$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ('' === $chrome) throw new RuntimeException('Chromium is required for the span typography contract.');
$probe = '<script>const link=document.querySelector(\'a[href^="tel:"]\');const range=document.createRange();range.selectNodeContents(link.closest(".store-number"));'
    . 'document.body.dataset.measured=JSON.stringify([getComputedStyle(link).fontSize,range.toString().replace(/\s+/g," ").trim(),Math.round(range.getBoundingClientRect().height)]);</script>';
$measure = static function (string $document) use ($chrome, $probe): ?array {
    $base = tempnam(sys_get_temp_dir(), 'span-typography-');
    $temp = $base . '.html';
    unlink($base);
    file_put_contents($temp, str_replace('</body>', $probe . '</body>', $document));
    try {
        $output = (string) shell_exec(escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --window-size=800,600 --dump-dom ' . escapeshellarg('file://' . $temp) . ' 2>/dev/null');
    } finally {
        unlink($temp);
    }
    preg_match('/data-measured="([^"]*)"/', $output, $match);
    return json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
};
$source = $measure($html);
// Range height depends on Chromium's installed default fonts. Require a
// visible source line, then compare the exact height in the same browser.
if (null === $source || '10px' !== $source[0] || 'phone: 651-633-0095' !== $source[1] || 0 >= $source[2]) {
    throw new RuntimeException('Unexpected source measurement: ' . json_encode($source));
}
$copy = $measure($native);
if ($copy !== $source) throw new RuntimeException('Span typography must survive lowering: ' . json_encode(array('source' => $source, 'native' => $copy)) . "\n" . $markup);
echo "Inline text span carries author typography contract passed.\n";
