<?php
declare(strict_types=1);

/**
 * Compose lowers each captured device variant wrapper on its own to learn its
 * group markup. The site's stylesheet holds many arms that need names
 * the pages carry and the wrapper lacks. Analyzing them again for the wrapper
 * raised compose's peak memory far above that of the same site without the
 * pair; lowering now costs little more than the wrapper itself.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$visibility = '<style data-blocks-engine-capture-device-visibility="">html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="mobile"]),html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"],html:not([data-blocks-engine-capture-selected-document="mobile"]) [data-blocks-engine-capture-device-only="mobile"]{display:none!important}</style>';
$content = '<p>Copy</p><nav><a href="/">Home</a><a href="/about/">About</a></nav>';
$plain = "<div class=\"bar\" tabindex=\"-1\">{$content}</div>";
$pair = "<div id=\"phone\" class=\"bar\" tabindex=\"-1\" data-blocks-engine-capture-device-only=\"mobile\">{$content}</div><div id=\"desk\" class=\"bar\" tabindex=\"-1\" data-blocks-engine-capture-device-hide=\"mobile\">{$content}</div>";

// The pages carry every name the arms ask for, so page pruning keeps them.
$cards = '';
for ($index = 0; $index < 20; ++$index) $cards .= "<div class=\"card-{$index}\"><p class=\"icon-{$index}\">Card {$index}</p></div>";
$css = '.bar{padding:8px;display:flex}';
for ($index = 0; $index < 1500; ++$index) {
    $css .= '.card-' . $index % 20 . ' .card-' . intdiv($index, 20) % 20 . ':not(.quiet) > .icon-' . intdiv($index, 400) . '{color:#' . substr(md5((string) $index), 0, 6) . '}';
}

$prepare = static function (string $chrome) use ($visibility, $cards, $css): array {
    $files = array();
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About') as $path => $title) {
        $body = 'about/index.html' === $path ? $chrome : '';
        $files[$path] = "<!doctype html><html><head><title>{$title}</title>{$visibility}<link rel=\"stylesheet\" href=\"/styles.css\"></head><body>{$body}<main><h1>{$title}</h1><p>Text of {$title}</p>{$cards}</main></body></html>";
    }
    $artifact = array('entrypoint' => 'index.html', 'files' => $files + array('styles.css' => $css));
    $compiler = new ArtifactCompiler();
    $shared = $compiler->prepareShared($artifact);
    return array($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)));
};

/** @return array{markup: string, css: string, peak: int} The composed pages and compose's own peak bytes. */
$compose = static function (array $shared, array $pages): array {
    // As an import does, compose in a compiler that analyzed no page.
    $compiler = new ArtifactCompiler();
    gc_collect_cycles();
    $held = memory_get_usage();
    memory_reset_peak_usage();
    $plan = $compiler->compose($shared, $pages)->toArray()['source_reports']['wordpress_site_plan'];
    return array(
        'peak' => memory_get_peak_usage() - $held,
        'markup' => implode("\n", array_column($plan['pages'], 'canonical_block_markup')),
        'css' => implode("\n", array_column($plan['assets'], 'content')),
    );
};

// Warm the process-wide compose caches without preparing or compiling the
// same pages again. The first compose's cache allocations skew the baseline.
$baseline = $prepare($plain);
$compose(...$baseline);
$without = $compose(...$baseline);
unset($baseline);
$with = $compose(...$prepare($pair));

$failures = array();
foreach (array('blocks-engine-device-only-mobile', 'blocks-engine-device-hide-mobile') as $class) {
    if (1 !== preg_match('/<div [^>]*class="(?=[^"]*\bwp-block-group\b)(?=[^"]*\bbar\b)[^"]*\b' . $class . '\b/', $with['markup'])) $failures[] = "the variant is not a group with .{$class}.";
    if (!str_contains($with['css'], '.' . $class)) $failures[] = "no visibility rule names .{$class}.";
}
$extra = $with['peak'] - $without['peak'];
if ($extra > 0.25 * $without['peak']) {
    $failures[] = sprintf('two variant wrappers raised the peak of compose from %.1f MB to %.1f MB.', $without['peak'] / 1048576, $with['peak'] / 1048576);
}

if (array() !== $failures) {
    fwrite(STDERR, "Device variant lowering memory contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Lowering device variants does not analyze the site's stylesheets again.\n";
