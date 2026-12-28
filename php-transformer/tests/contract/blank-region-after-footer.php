<?php
declare(strict_types=1);

/**
 * Blank space after the page's footer does not push the shared footer down.
 *
 * The footer becomes a template part after the post content. An empty padded
 * region that follows it in the source would render above it from there. The
 * space shows nothing, so it is not saved, and the post is left without an
 * empty block. A region that is drawn, addressed or in front of the footer is.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };
$css = '.bar{padding:20px}.colophon{padding:24px}#region{max-width:900px;margin:0 auto;padding:32px}@media (max-width:600px){#region{padding:22px}}';
$head = '<header class="bar"><a href="/index.html">Acme</a></header>';
$footer = '<footer class="colophon">© 2026 Acme</footer>';
$region = '<div class="region" id="region" name="Posts"></div>';
$compile = static function (string $body, string $extraCss = '', string $script = '') use ($css, $head, $footer): array {
    $page = static fn(string $content): string => '<!doctype html><html><head><title>Acme</title><link rel="stylesheet" href="/s.css"></head><body>' . $content . ('' === $script ? '' : '<script src="/a.js"></script>') . '</body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page($head . '<main><h1>Home</h1><p>Welcome.</p><a href="/2026/12/note.html">Note</a></main>' . $footer),
        '2026/12/note.html' => $page($body),
        's.css' => $css . $extraCss,
    ) + ('' === $script ? array() : array('a.js' => $script))))->toArray()['source_reports']['wordpress_site_plan'];
    $post = array_column($plan['pages'], null, 'source_path')['2026/12/note.html'];
    return array($post['canonical_block_markup'], ThemeTemplates::rendered($plan)[$post['route_template'] ?? ('post' === $post['post_type'] ? 'single' : 'page')] ?? '');
};

// The source body, then whether the region keeps its block.
$cases = array(
    'a blank region after the footer' => array($head . $footer . $region, false),
    'nested blank boxes after the footer' => array($head . $footer . '<div id="region"><div class="region"></div></div>', false),
    'a blank region after the wrapper the footer ends' => array('<div class="page">' . $head . '<p>Copy.</p>' . $footer . '</div>' . $region, false),
    'a region with a background' => array($head . $footer . $region, true, '.region{background:#eee}'),
    'a region with a border on phones only' => array($head . $footer . $region, true, '@media (max-width:600px){.region{border-top:1px solid #999}}'),
    'a region a pseudo-element draws' => array($head . $footer . $region, true, '.region::before{content:"";display:block;height:4px;background:red}'),
    'a region inside a painted wrapper' => array('<div class="page">' . $head . $footer . $region . '</div>', true, '.page{background:#eee}'),
    'a region a script fills' => array($head . $footer . $region, true, '', 'document.getElementById("region").textContent = "Loaded";'),
    'a region a link points to' => array($head . $footer . $region, true, '', '', '<a href="#region">Skip</a>'),
    'a region before a painted box' => array($head . $footer . $region . '<div class="strip"></div>', true, '.strip{height:8px;background:red}'),
    'a region before the footer' => array($head . '<p>Copy.</p>' . $region . $footer, true),
);
foreach ($cases as $name => $case) {
    $body = '' === ($case[4] ?? '') ? $case[0] : str_replace('</header>', $case[4] . '</header>', $case[0]);
    [$content, $template] = $compile($body, $case[2] ?? '', $case[3] ?? '');
    $assert($case[1] === str_contains($content, 'region'), $name . ($case[1] ? ' keeps its block: ' : ' leaves no block: ') . $content);
    if ('a blank region after the footer' === $name) {
        $assert('' === trim($content), 'The post holds no empty block: ' . $content);
        $assert(str_contains($template, '"slug":"header"'), 'The header is still shared when the post is empty: ' . $template);
        $slot = strpos($template, 'wp:post-content');
        $assert(false !== $slot && $slot < strpos($template, '"slug":"footer"') && $slot > strpos($template, '"slug":"header"'), 'The shared header and footer stay around the post content: ' . $template);
    }
}

echo "blank-region-after-footer: ok\n";
