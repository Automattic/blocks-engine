<?php
declare(strict_types=1);

/**
 * Wordmark analysis keeps only rules a wordmark element can be a candidate
 * for (Automattic/blocks-engine#8039).
 *
 * RouteShellVariants::withWordmarkRouteState() reads every route stylesheet
 * with all declarations. A device-selected capture gates each route's rules
 * behind `:where([data-be-d="desktop"])` arms, and keeping every arm's parsed
 * selector while the shells were extracted held over 100 MB of a 512 MB
 * import. This test asserts:
 *
 * (a) thousands of device-gated arms no header element can match leave the
 *     result byte-identical, and the pass's peak heap stays under HEAP_LIMIT;
 * (b) a rule a header element can match still decides the result;
 * (c) the rule limit still counts every rule with a declaration, so a sheet
 *     over it leaves the pages as they are, retained rules or not.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteShellVariants;

/**
 * Keeping every arm peaked about 85 MB over the pass's input here; keeping
 * candidates, about 46 MB, most of it the stylesheet's transient stream.
 */
const HEAP_LIMIT = 64 * 1024 * 1024;

// Fail on the limit, not on the default memory limit.
ini_set('memory_limit', '512M');

$fail = static function (string $message): never {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};

$header = '<!-- wp:paragraph {"className":"brand"} --><p class="brand"><a class="brand-link" href="/">Garden Studio</a></p><!-- /wp:paragraph -->';
$pages = array();
foreach (array('/' => true, '/about/' => false) as $path => $entrypoint) {
    $pages[] = array('source_path' => trim($path, '/') . 'index.html', 'entrypoint' => $entrypoint, 'route' => array('path' => $path), 'post_type' => 'page', 'document_metadata' => array('title' => 'Garden Studio'), 'shell_candidates' => array(array('area' => 'header', 'markup' => $header)));
}
$wordmark = '.brand-link{font-size:24px;font-family:Georgia}';
$sheet = static fn (string $css): array => array(array('kind' => 'css', 'content' => $css, 'source_path' => 'site.css'));
$arms = static function (int $count): string {
    $css = '';
    for ($i = 0; $i < $count; ++$i) {
        $component = sprintf('comp-%08x', $i * 2654435761 % 4294967296);
        $css .= sprintf(':where([data-be-d="desktop"]) :where(.wp-block-template-part):has(> :where(.blocks-engine-editor-anchor-%1$s)) :where(:where(.blocks-engine-editor-anchor-%1$s)):where(:not(:where([data-be-d="desktop"]) :where(#%1$s))):not(#be-i-%2$d.be-c-0){color:#%3$06x;margin:%2$dpx}', $component, $i % 7, $i) . "\n";
    }
    return $css;
};

$promoted = RouteShellVariants::withWordmarkRouteState($pages, $sheet($wordmark));
if (true !== ($promoted[0]['shell_candidates'][0]['wordmark_route_state'] ?? null) || !str_contains($promoted[0]['shell_candidates'][0]['template_part_markup'] ?? '', 'wp:site-title ')) {
    $fail('the shared brand link must be promoted to a site title, else this test measures nothing');
}

// (a)
$gated = $sheet($wordmark . "\n" . $arms(2000));
gc_collect_cycles();
$before = memory_get_usage();
memory_reset_peak_usage();
$result = RouteShellVariants::withWordmarkRouteState($pages, $gated);
$peak = memory_get_peak_usage() - $before;
if ($result !== $promoted) {
    $fail('device-gated arms no header element can match must not change the result');
}
if ($peak > HEAP_LIMIT) {
    $fail(sprintf('the wordmark pass over 2,000 device-gated arms peaked %.1f MB over its input; limit is %.1f MB', $peak / 1048576, HEAP_LIMIT / 1048576));
}

// (b)
$boxed = RouteShellVariants::withWordmarkRouteState($pages, $sheet($wordmark . $arms(200) . '.brand-link{padding:12px}'));
if (isset($boxed[0]['shell_candidates'][0]['wordmark_route_state'])) {
    $fail('a box rule on the brand link must still keep it from becoming a site title');
}

// (c)
$unrelated = '';
for ($i = 0; $i <= 50000; ++$i) $unrelated .= '.u' . $i . '{color:red}';
$limited = RouteShellVariants::withWordmarkRouteState($pages, $sheet($wordmark . $unrelated));
if ($limited !== $pages) {
    $fail('a sheet over the rule limit must leave the pages as they are, even when no rule is retained');
}

echo sprintf('ok - wordmark pass over 2,000 device-gated arms peaked %.1f MB over its input', $peak / 1048576) . PHP_EOL;
