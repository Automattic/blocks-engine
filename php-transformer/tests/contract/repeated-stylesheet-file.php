<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// A desktop and a phone document each brought one widget's style, so the page
// links two files with the same rule on either side of a sheet that both
// devices load. The browser needs the rule once; both links keep their place.
$page = static fn(string $title, string $links): string => '<!doctype html><html><head><title>' . $title . '</title>' . $links . '</head><body><main><h1>' . $title . '</h1><div class="cover"><p>Text</p></div></main></body></html>';
$link = static fn(string $path, string $media = ''): string => '<link rel="stylesheet" href="' . $path . '"' . ('' === $media ? '' : ' media="' . $media . '"') . '>';
$rule = '.cover{padding:12px;outline:3px solid #246}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Harbour', $link('css/phone.css', '(max-width:700px)') . $link('css/site.css') . $link('css/desktop.css', '(min-width:701px)') . $link('other/desktop.css', 'print')),
    'boats.html' => $page('Boats', $link('css/site.css')),
    'css/phone.css' => $rule,
    'css/site.css' => '.cover{outline-width:1px}h1{color:#246}',
    'css/desktop.css' => $rule . "\n",
    'other/desktop.css' => $rule,
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$links = array();
foreach (ThemeBootstrap::documentStylesheets($plan, 'index.html') as $sheet) {
    if (preg_match('~/(?:css|other)/(?:phone|site|desktop)[^/]*\.css$~', $sheet['target_path']) && 'editor' !== $sheet['stylesheet_target']) $links[] = array(preg_replace('~^assets/~', '', $sheet['target_path']), $sheet['media']);
}
$assert(array(array('css/phone.css', '(max-width:700px)'), 'site', array('css/phone.css', '(min-width:701px)'), array('other/desktop.css', 'print')) === array_map(static fn(array $row): mixed => str_starts_with($row[0], 'css/site') ? 'site' : $row, $links), 'Both links load one file at their own place and width: ' . json_encode($links));
$assert(count(array_unique(array_column(ThemeBootstrap::documentStylesheets($plan, 'index.html'), 'handle'))) === count(ThemeBootstrap::documentStylesheets($plan, 'index.html')), 'Each link keeps its own handle.');
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$assert(str_contains($bootstrap, 'css/phone.css') && ! str_contains($bootstrap, "'assets/css/desktop.css'"), 'The theme links the one file.');

echo "repeated-stylesheet-file: ok\n";
