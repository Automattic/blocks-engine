<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// A form provider rebuilds the form from its fallback's readable blocks, in
// place of the page's form. The help text is hidden by an inline style, which
// the engine carries as a class rule. Once engine classes take the theme's
// names, the readable blocks must name the same class the stylesheet styles,
// or the hidden help text shows in the rebuilt form.
$page = '<!doctype html><html><head><title>Subscribe</title><style>.help-block{display:block;color:#737373}</style></head><body><main>'
    . '<form action="/subscribe" method="post" class="signup">'
    . '<h2>Newsletter</h2>'
    . '<div class="form-group"><label for="name">Name</label><div class="controls"><input type="text" id="name" name="name" required></div>'
    . '<div class="help-block" data-for="name" style="display: none">Enter a value</div></div>'
    . '<div class="form-group"><label for="email">Email</label><div class="controls"><input type="email" id="email" name="email" required></div>'
    . '<div class="help-block" data-for="email" style="display: none">Enter a valid email address</div></div>'
    . '<button type="submit">Subscribe</button>'
    . '</form></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $page),
    'class_namespace' => 'example',
))->toWordPressSitePlanView()['wordpress_site_plan'];

$map = $plan[ClassPublisher::MAP_KEY] ?? array();
$assert(array() !== $map, 'The plan publishes its engine classes under the theme namespace.');
$readable = null;
foreach ($plan['quality']['fallbacks'] ?? array() as $fallback) {
    if (is_array($fallback) && is_array($fallback['readable_blocks'] ?? null) && array() !== $fallback['readable_blocks']) $readable = (string) json_encode($fallback['readable_blocks'], JSON_UNESCAPED_SLASHES);
}
$assert(null !== $readable, 'The form fallback carries readable blocks.');

$classes = static function (string $text): array {
    $tokens = array();
    preg_match_all('/class=\\\\?"([^"\\\\]*)|"className":"([^"]*)"/', $text, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) foreach (preg_split('/\s+/', trim(($match[1] ?? '') . ($match[2] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $token) $tokens[$token] = true;
    return $tokens;
};
$readableClasses = $classes($readable);
$stale = array_keys(array_intersect_key($readableClasses, $map));
$assert(array() === $stale, 'Readable form blocks name only published classes; still engine-named: ' . implode(', ', $stale));

// The help text keeps the class the published stylesheet hides it with.
$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null))));
$assert(1 === preg_match('/"className":"help-block ([A-Za-z0-9_-]+)/', $readable, $help), 'The readable help text carries a class for its hidden state.');
$assert(1 === preg_match('/\.' . preg_quote($help[1], '/') . '\{display:none\}/', $css), 'The published stylesheet hides the readable help text by the class it carries: ' . $help[1]);

// A fieldset's caption travels beside the blocks and takes the same names.
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><title>Join</title><style>p{margin:0 0 1em}</style></head><body><main><form action="/join" method="post"><fieldset><legend class="cap">Name</legend><label for="a">First</label><input id="a" name="a"><label for="b">Last</label><input id="b" name="b"></fieldset><button type="submit">Send</button></form></main></body></html>'),
    'class_namespace' => 'example',
))->toWordPressSitePlanView()['wordpress_site_plan'];
$caption = array_filter($plan['quality']['fallbacks'] ?? array(), static fn (array $fallback): bool => str_contains((string) json_encode($fallback['readable_blocks'] ?? null), '"label_attributes":{"className":"cap example-lowered-paragraph"}'));
$assert(array() !== $caption, 'A fieldset caption names the published class that resets its paragraph margins.');

echo "ok\n";
