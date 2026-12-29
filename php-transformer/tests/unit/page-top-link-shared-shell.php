<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The home page names its own body, so its "Back to top" link `#start` leads
// to the top of the home page. Other routes spell the same destination as the
// home page's address. It is one footer: one part serves every route. A
// fragment naming anything below the body is another destination.
$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void { if (!$condition) $failures[] = $message; };
$css = 'footer{background:#222;padding:20px}footer a{color:#fff}';
$document = static fn(string $title, string $bodyId, string $menu, string $body, string $footer): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body' . ('' === $bodyId ? '' : ' id="' . $bodyId . '"') . '>'
    . '<header><nav><a href="' . $menu . '">Start</a><a href="/about/index.html">About</a></nav></header><main><h1>' . $title . '</h1><p>' . $title . ' copy.</p>' . $body . '</main><footer><p>Harbor Studio</p><p>' . $footer . '</p></footer></body></html>';
/** @return array<int,string> The markup of each footer part. */
$footers = static function (string $home, string $about) use ($css): array {
    $files = array('website/style.css' => $css, 'website/index.html' => $home, 'website/about/index.html' => $about);
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_values(array_map(static fn(array $part): string => (string) $part['canonical_block_markup'], array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area'])));
};
$link = static fn(string $href, string $label = 'Back to top'): string => '<a href="' . $href . '">' . $label . '</a>';
$about = static fn(string $footer): string => $document('About', '', '/index.html#start', '', $footer);

$shared = $footers($document('Home', 'start', '#start', '', $link('#start')), $about($link('/index.html')));
$assert(1 === count($shared), 'A link to the top of the home page is one link on every route, got ' . count($shared) . ' footers.');
$assert(1 === preg_match('~href="/(?:#start)?"~', $shared[0] ?? ''), 'The shared link leads to the top of the home page: ' . ($shared[0] ?? ''));

$section = $footers($document('Home', '', '#start', '<section id="start"><h2>Start</h2><p>Begin here.</p></section>', $link('#start')), $about($link('/index.html')));
$assert(2 === count($section), 'A link to a section of the home page is not a link to its top, got ' . count($section) . ' footers.');
$assert(array('href="/"', 'href="/#start"') === (static function (array $parts): array { preg_match_all('~href="[^"]*"~', implode('', $parts), $found); sort($found[0]); return $found[0]; })($section), 'Each footer keeps its own destination.');

$other = $footers($document('Home', 'start', '#start', '', $link('#start')), $about($link('/about/index.html')));
$assert(2 === count($other), 'A link to the top of another page is another destination, got ' . count($other) . ' footers.');

$text = $footers($document('Home', 'start', '#start', '', $link('#start')), $about($link('/index.html', 'Return home')));
$assert(2 === count($text), 'Footers with different text stay apart, got ' . count($text) . ' footers.');

if (array() !== $failures) { fwrite(STDERR, implode(PHP_EOL, array_map(static fn(string $failure): string => 'FAIL: ' . $failure, $failures)) . PHP_EOL); exit(1); }
echo "page-top-link-shared-shell: ok\n";
