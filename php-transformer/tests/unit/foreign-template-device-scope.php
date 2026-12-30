<?php
declare(strict_types=1);

/**
 * A capture scopes the shared header's rules to its device document
 * (`:where([data-be-d="desktop"]) …`). The theme's own templates render that
 * document around the header; a plugin's template (a cart, say) references the
 * bare part, so without a document of its own none of those rules match. One
 * document holds the whole template: the capture's device script gives only the
 * first one the device's classes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}" . (null === $actual ? '' : ' Got: ' . json_encode($actual)) . "\n"); exit(1); }
};
$hooks = array();
function add_filter(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['hooks'][$hook][] = array($callback, $arguments); }
function add_action(mixed ...$arguments): void {}
function remove_action(mixed ...$arguments): void {}
function get_stylesheet(): string { return 'example'; }

$load = static function (bool $scoped, string $extra = ''): array {
    static $site = 0;
    $page = static fn(string $title): string => '<html><head><title>' . $title . '</title><style>#masthead{height:90px}</style></head><body>'
        . ($scoped ? '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope>' : '<div class="document">')
        . '<div id="frame"><header id="masthead"><a href="index.html">Example</a><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>'
        . '<main><h1>' . $title . '</h1><p>Copy for ' . $title . '.</p></main><footer id="colophon"><p>Example footer</p></footer></div></div>' . ('Contact' === $title ? $extra : '') . '</body></html>';
    $files = array('index.html' => $page('Home'), 'about.html' => $page('About'), 'contact.html' => $page('Contact'));
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'class_namespace' => 'example-' . ++$site, 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $GLOBALS['hooks'] = array();
    eval('?>' . array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data']);
    return $plan;
};
$render = static function (string $template): string {
    $GLOBALS['_wp_current_template_content'] = $template;
    foreach ($GLOBALS['hooks']['template_include'] ?? array() as [$callback]) $callback('template-canvas.php');
    return $GLOBALS['_wp_current_template_content'];
};
$reference = static fn(array $attrs): string => '<!-- wp:template-part ' . json_encode($attrs) . ' /-->';

$plan = $load(true);
$template = (string) (array_column($plan['templates'], 'canonical_block_markup', 'slug')['page'] ?? '');
$assert(str_contains(strstr($template, '"slug":"header"', true) ?: '', '"desktop"'), 'The theme template renders the header inside the device document.', $template);
$assert($template === $render($template), 'The theme template already has its document.');

$cart = $reference(array('slug' => 'header', 'tagName' => 'header')) . '<main>Cart</main>' . $reference(array('slug' => 'footer', 'theme' => 'example', 'tagName' => 'footer'));
$html = $render($cart);
$assert(1 === preg_match('/^<div class="[^"]+" data-be-d="desktop" data-blocks-engine-capture-device-document="desktop">(.*)<\/div>$/s', $html, $match) && $cart === $match[1], 'One device document holds a plugin template that uses the shared parts.', $html);

// Another theme's part, a part this theme does not ship and a template
// without parts are not ours to dress.
foreach (array($reference(array('slug' => 'header', 'theme' => 'other')), $reference(array('slug' => 'checkout-header')), '<main>Landing</main>') as $other) {
    $assert($other === $render($other), 'The template renders unchanged.', $other);
}

$load(false);
$assert($cart === $render($cart), 'A site without device documents adds none.');

// The device script hides one document of a two-device site, so a plugin
// template never sits in either.
$plan = $load(true, '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope><main><p>Phone copy</p></main></div>');
$assert(str_contains((string) json_encode(array_column($plan['pages'], 'canonical_block_markup')), 'Phone copy'), 'One page has a second device document.');
$assert($cart === $render($cart), 'A site with two device documents adds none.');

echo "foreign-template-device-scope: passed\n";
