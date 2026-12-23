<?php
declare(strict_types=1);

/**
 * A rich-text carrier's style holds a marker made from its document's CSS. When
 * no delivered rule names that marker it says nothing, so frame chrome repeated
 * on pages with different CSS is still one part, and the front page needs no
 * template of its own.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$page = static fn (string $title, string $css, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="site.css">' . $css . '</head><body>'
    . '<div class="frame"><header><a href="index.html">Home</a> <a href="about.html">About</a></header><main><h1>' . $title . '</h1>' . $main . '</main><footer><p>Example Street 1</p></footer></div>'
    . '<div class="pinned"><p><a href="tel:123" class="tip"><span class="label">Phone</span> Call</a></p></div></body></html>';
$compile = static function (string $label) use ($page): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'site.css' => '.pinned{position:fixed;bottom:0;left:10px}.frame{padding:10px}' . $label . '{background:#000;color:#fff;padding:5px}',
        'index.html' => $page('Home', '<style>.hero{color:#123456}</style>', '<p class="hero">Welcome</p>'),
        'about.html' => $page('About', '', '<p>About us</p>'),
        'team.html' => $page('Team', '', '<p>The team</p>'),
    )))->toWordPressSitePlanView()['wordpress_site_plan'];
    $chrome = implode('', array_column(array_merge($plan['templates'], $plan['template_parts']), 'canonical_block_markup'));
    preg_match_all('/--blocks-engine-richtext-marker:([a-z0-9-]+)/', $chrome, $markers);
    return array(array_column($plan['templates'], 'slug'), $markers[1], implode('', array_column($plan['assets'], 'content')));
};

[$slugs, $markers] = $compile('.label');
$assert(!in_array('front-page', $slugs, true), 'The front page renders through page.html.');
$assert(array('1') === $markers, 'The one shared carrier keeps the property without an unused name, got ' . json_encode($markers));

// A marker a rule selects stays, and the rule still finds it.
[, $markers, $css] = $compile('.tip .label');
$assert(1 === count($markers) && str_starts_with($markers[0], 'blocks-engine-richtext-') && str_contains($css, $markers[0]), 'A marker a delivered rule names is kept, got ' . json_encode($markers));

fwrite(STDOUT, "idle-richtext-markers contract passed\n");
