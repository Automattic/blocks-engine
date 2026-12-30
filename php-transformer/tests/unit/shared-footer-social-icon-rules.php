<?php
declare(strict_types=1);

/**
 * The same footer at two positions is one shared part. The part carries one
 * page's icon classes, so the rules painting those icons must reach every page
 * that renders it. A page with another icon at the same position keeps its own.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteShellVariants;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page = static fn (string $title, string $note, string $icon): string => '<!doctype html><html><head><title>' . $title . '</title><style>.site-footer{padding:24px;background:#f4f4f4}.social{display:flex;gap:8px}</style></head><body>'
    . '<header><p class="brand">Brand</p><nav><a href="/">Home</a><a href="/about/">About</a><a href="/terms/">Terms</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
    . '<footer class="site-footer"><p>&copy; 2035 by Example.' . $note . '</p><ul class="social"><li><a href="https://www.linkedin.com/company/example"><img src="/' . $icon . '" alt="LinkedIn" width="24" height="24" data-blocks-engine-capture-glyph-color="#000000"></a></li>'
    . '<li><a href="https://www.instagram.com/example"><img src="/ig.svg" alt="Instagram" width="24" height="24" data-blocks-engine-capture-glyph-color="#000000"></a></li></ul></footer></body></html>';
$shapes = array('in' => 'M1 1h20v20z', 'ig' => 'M2 1h20v20z', 'other' => 'M3 1h20v20z');
$compile = static function (array $pages) use ($shapes): array {
    $files = array();
    foreach ($pages as $path => $content) $files[] = array('path' => $path, 'content' => $content);
    foreach ($shapes as $name => $shape) $files[] = array('path' => $name . '.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#000" d="' . $shape . '"/></svg>', 'mime_type' => 'image/svg+xml');
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$markers = static fn (string $markup): array => preg_match_all('/blocks-engine-social-source-item-[a-f0-9]{12}/', $markup, $matches) ? array_values(array_unique($matches[0])) : array();
$footers = static fn (array $plan): array => array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)));
$painted = static function (array $plan, string $marker, string $source, string $icon) use ($shapes): bool {
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || !RouteShellVariants::stylesheetAppliesToPages($asset, array($source))) continue;
        foreach (explode('}', (string) $asset['content']) as $rule) {
            if (str_contains($rule, $marker) && str_contains($rule, rawurlencode($shapes[$icon]))) return true;
        }
    }
    return false;
};

// Deeper in the document, with a footer attribute the blocks do not keep: the two
// groups compile their footers apart and share them once they are blocks.
$shell = static fn (string $page): string => str_replace(array('<body>', '</body>', '<p>&copy;'), array('<body><div class="shell">', '</div></body>', '<p data-seen="1">&copy;'), $page);
// The entry page has no footer: its stylesheet serves every route and would hide a missing rule.
$routes = array(
    'index.html' => (string) preg_replace('/<footer.*<\/footer>/s', '', $page('Welcome', '', 'in.svg')),
    'about/index.html' => $page('About', '', 'in.svg'),
    'team/index.html' => $page('Team', '', 'in.svg'),
    'terms/index.html' => $shell($page('Terms', '', 'in.svg')),
    'legal/index.html' => $shell($page('Legal', '', 'in.svg')),
);
$plan = $compile($routes);
$shared = $footers($plan);
$assert(1 === count($shared), 'One footer part serves every route: ' . json_encode(array_column($shared, 'slug')));
$icons = $markers($shared[0]['canonical_block_markup']);
$assert(2 === count($icons), 'The part carries both icons: ' . $shared[0]['canonical_block_markup']);
foreach (array_diff(array_keys($routes), array('index.html')) as $source) {
    $assert($painted($plan, $icons[0], $source, 'in') && $painted($plan, $icons[1], $source, 'ig'), 'The shared icons are painted on ' . $source);
}

$used = array();
foreach ($plan['assets'] as $asset) if ('css' === ($asset['kind'] ?? null)) $used += array_flip($markers((string) $asset['content']));
$assert(2 === count($used), 'Links drawn alike share one class wherever they sit: ' . json_encode(array_keys($used)));

// The same footer with another icon at that position is another footer.
$routes = array_slice($routes, 0, 3, true) + array('terms/index.html' => $page('Terms', '', 'other.svg'), 'legal/index.html' => $page('Legal', '', 'other.svg'));
$plan = $compile($routes);
$drawn = array();
foreach ($footers($plan) as $part) foreach ($part['placement']['source_paths'] ?? array() as $source) {
    foreach (array('in', 'other') as $icon) if ($painted($plan, $markers($part['canonical_block_markup'])[0], $source, $icon)) $drawn[$source][] = $icon;
}
ksort($drawn);
$assert(array('about/index.html' => array('in'), 'legal/index.html' => array('other'), 'team/index.html' => array('in'), 'terms/index.html' => array('other')) === $drawn, 'Each page draws its own icon: ' . json_encode($drawn));

echo "Shared footer social icon rules: passed\n";
