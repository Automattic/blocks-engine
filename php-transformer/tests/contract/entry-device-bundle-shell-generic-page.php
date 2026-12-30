<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// The front page is the only captured page and was captured with one more
// device document (desktop, middle, mobile) than the two posts (desktop,
// mobile). Its header and footer cannot join the posts' shared parts, so
// they become route device bundle parts. page.html serves no other captured
// route, and the pages authored after the import render through it, so it
// renders those parts too instead of shipping with no site header or footer.
$css = '*{box-sizing:border-box}body{margin:0;font-family:sans-serif}.site-header{padding:16px;border-bottom:1px solid #ddd}.site-footer{border-top:1px solid #ddd;padding:16px}';
$nav = '<nav aria-label="Main"><a href="/">Home</a> <a href="/notes/first-note/">First note</a> <a href="/notes/second-note/">Second note</a></nav>';
$header = static fn(string $s): string => '<header id="site-header' . $s . '" class="site-header"><a href="/" class="brand">Example Journal</a>' . $nav . '</header>';
$footer = static fn(string $s): string => '<footer id="site-footer' . $s . '" class="site-footer"><p>© Example Journal. All rights reserved.</p><a href="/">Back home</a></footer>';
$route = static function (string $title, array $devices, string $head = '') use ($header, $footer): string {
    $body = '';
    foreach ($devices as $device) {
        $s = 'desktop' === $device ? '' : '--' . $device;
        $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">'
            . $header($s) . '<main id="main' . $s . '"><h1>' . $title . '</h1><p>' . $title . ' body copy for this route.</p></main>' . $footer($s) . '</div>';
    }
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title>' . $head . '<link rel="stylesheet" href="/site.css"></head><body>' . $body . '</body></html>';
};
$post = '<meta property="article:published_time" content="2025-01-01T00:00:00Z">';
$files = array(
    'website/site.css' => $css,
    'website/index.html' => $route('Home', array('desktop', 'middle', 'mobile')),
    'website/notes/first-note/index.html' => $route('First note', array('desktop', 'mobile'), $post),
    'website/notes/second-note/index.html' => $route('Second note', array('desktop', 'mobile'), $post),
);

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$parts = array_column($plan['template_parts'], null, 'slug');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$bound = static function (string $slug) use ($templates, $parts): array {
    preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', (string) ($templates[$slug] ?? ''), $match);
    $areas = array();
    foreach ($match[1] as $part) $areas[(string) ($parts[$part]['area'] ?? '')][] = $part;
    return $areas;
};

$page = $bound('page');
foreach (array('header', 'footer') as $area) {
    $assert(1 === count($page[$area] ?? array()), "page.html binds one {$area} part: " . json_encode($page));
    $part = $parts[$page[$area][0]];
    $assert('route_device_bundle' === ($part['provenance']['reason'] ?? null), "page.html's {$area} is the front page's device bundle: " . json_encode($part['provenance'] ?? null));
    $assert(3 === substr_count((string) $part['canonical_block_markup'], '"tagName":"' . $area . '"'), "The {$area} bundle holds the three device copies.");
    // The front page renders the same parts, through front-page.html or page.html.
    $front = isset($templates['front-page']) ? $bound('front-page') : $page;
    $assert(($front[$area] ?? null) === $page[$area], "The front page renders the same {$area} part.");
    // The posts keep their own shared parts.
    $assert(array($area) === ($bound('single')[$area] ?? null), "single.html keeps the posts' shared {$area}.");
}
$assert(!str_contains((string) array_column($plan['pages'], 'canonical_block_markup', 'source_path')['website/index.html'], '"tagName":"footer"'), 'The front page leaves its footer to the template.');

echo "entry-device-bundle-shell-generic-page: ok\n";
