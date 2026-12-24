<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Three routes serve one header with a phone menu toggle and an empty overlay
// the page script fills when it opens. The capture opened the menu on the
// front page only: its trigger carries the opened panel state and its overlay
// holds the opened menu with the panel's resting presentation recorded. That
// evidence is a route observation, not a different header.
$root = dirname(__DIR__) . '/fixtures/header-phone-menu-captured-on-one-route/';
$files = array();
foreach (array('index.html', 'about/index.html', 'contact/index.html', 'style.css') as $path) {
    $files[] = array('path' => 'website/' . $path, 'content' => (string) file_get_contents($root . $path));
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(array('header') === array_column($headers, 'slug'), 'one shared header part, got: ' . implode(', ', array_column($headers, 'slug')));
$sources = array_keys($headers[0]['provenance']['sources'] ?? array());
sort($sources);
$assert(array('website/about/index.html', 'website/contact/index.html', 'website/index.html') === $sources, 'the header part serves every route, got: ' . implode(', ', $sources));
// The shared part is the header at rest on every route: the toggle and its
// overlay stay, as they are on the routes where the menu was never opened.
$assert(1 === preg_match('/"className":"toggle\b/', $headers[0]['canonical_block_markup']), 'the header part keeps the menu toggle');
$assert(1 === preg_match('/"className":"overlay\b/', $headers[0]['canonical_block_markup']), 'the header part keeps the menu overlay');
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'site-bar'), $page['slug'] . ': page content does not carry the header');
}
foreach ($plan['templates'] as $template) {
    $assert(!preg_match('/"slug":"header-[a-f0-9]{12}"/', $template['canonical_block_markup']), $template['slug'] . ': no route variant header part');
}

// A theme can print a current-page class no vocabulary knows (a missing space
// turns `current has-children` into `currenthas-children`). On the item that
// links to the served route it is route state, so the route shares the header
// and the menu opened on the front page. On any other item, or beside any other
// difference, it is not.
$root = dirname(__DIR__) . '/fixtures/header-phone-menu-opened-with-interaction-report/';
$headerRoutes = static function (string $oddLabel, string $change = '') use ($root): array {
    $reports = array('capture-receipt.json', 'interaction-states.json');
    $services = '%D8%AE%D8%AF%D9%85%D8%A7%D8%AA%D9%86%D8%A7';
    $files = array(array('path' => 'website/style.css', 'content' => (string) file_get_contents($root . 'style.css')));
    foreach ($reports as $path) $files[] = array('path' => $path, 'content' => (string) file_get_contents($root . $path));
    foreach (array('index.html' => 'index.html', 'about/index.html' => 'about/index.html', rawurldecode($services) . '/index.html' => 'contact/index.html') as $path => $source) {
        $odd = 'contact/index.html' === $source ? $oddLabel : '';
        $class = static fn(string $label): string => $label === $odd ? 'currenthas-children' : 'has-children';
        $menu = '<nav class="menu"><ul><li class="' . $class('About') . '"><a href="/about/" class="menu-link">About</a></li>'
            . '<li class="' . $class('Company') . '"><a href="/company/" class="menu-link">Company</a><ul class="sub"><li class="' . $class('Services') . '"><a href="/' . $services . '/" class="menu-link">Services</a></li></ul></li></ul></nav>';
        $html = (string) preg_replace('~<nav class="menu">.*?</nav>~s', $menu, (string) file_get_contents($root . $source));
        if ('' !== $odd) $html = str_replace('Example Studio</a>', 'Example Studio' . $change . '</a>', $html);
        $files[] = array('path' => 'website/' . $path, 'content' => $html);
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files, 'reports' => $reports))->toWordPressSitePlanView()['wordpress_site_plan'];
    $working = array();
    foreach ($plan['template_parts'] as $part) {
        if ('header' !== $part['area'] || !str_contains($part['canonical_block_markup'], '"blocksEngineDialog"')) continue;
        $working[] = count($part['provenance']['sources'] ?? array());
    }
    if (array(3) === $working && str_contains((string) json_encode($plan), 'currenthas-children')) throw new RuntimeException('the shared header is at rest');
    return $working;
};
foreach (array(
    'the item linking to the route shares the working menu' => array(array(3), 'Services', ''),
    'the submenu holding that item shares the working menu' => array(array(3), 'Company', ''),
    'an item linking elsewhere keeps its own header' => array(array(2), 'About', ''),
    'the item linking to the route, beside other text, keeps its own header' => array(array(2), 'Services', ' 2'),
) as $case => [$expected, $label, $change]) {
    $actual = $headerRoutes($label, $change);
    $assert($expected === $actual, 'an unknown class on ' . $case . ', got: ' . json_encode($actual));
}
echo "shell-header-phone-menu-captured-on-one-route: ok\n";
