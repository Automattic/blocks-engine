<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// Every route is wrapped in an app root: a layout frame holds a pinned header
// layer, the page's main block and the footer, and a pinned bar follows the
// frame. The shared header and footer are template parts, so the root, the
// frame and the pinned bar belong to the template. The page keeps only main.
$document = static fn (string $title, string $body): string => '<!doctype html><html><head><style>.app{min-height:100vh;display:flex;flex-direction:column}.app>main{flex:1}.top{position:fixed;top:0;left:0;right:0}.cta{position:fixed;bottom:0}</style></head><body><div id="root"><div class="app"><div class="top"><header class="masthead"><nav><a href="index.html">Home</a><a href="about.html">About</a><a href="team.html">Team</a></nav></header></div><main><h1>' . $title . '</h1><p>' . $body . '</p></main><footer class="colophon"><p>Shared footer</p></footer></div><div class="cta"><a href="tel:5551234">Call us</a></div></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $document('Home', 'Welcome'),
    'about.html' => $document('About', 'Who we are'),
    'team.html' => $document('Team', 'Meet us'),
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$parts = array_column($plan['template_parts'], null, 'slug');
$assert(isset($parts['header'], $parts['footer']), 'The shared header and footer are template parts.');
$templates = ThemeTemplates::rendered($plan);

foreach ($plan['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    $assert(!str_contains($markup, 'wp:template-part'), $page['slug'] . ' content holds no template-part block.');
    foreach (array('id="root"', 'app', 'masthead', 'colophon', 'Call us') as $needle) $assert(!str_contains($markup, $needle), $page['slug'] . ' content holds no app wrapper or chrome (' . $needle . ').');
    $assert(str_contains($markup, '>' . ('home' === $page['slug'] ? 'Home' : ucfirst($page['slug'])) . '</h1>') && str_contains($markup, '"tagName":"main"'), $page['slug'] . ' content keeps its own main block.');
}

$runtime = new Runtime();
foreach (array('front-page', 'page') as $slug) {
    $markup = $templates[$slug] ?? '';
    $assert(1 === substr_count($markup, '"slug":"header"') && 1 === substr_count($markup, '"slug":"footer"') && 1 === substr_count($markup, 'wp:post-content'), "The {$slug} template references each part once and has one post-content block.");
    $root = array_values(array_filter($runtime->parseBlocks($markup), static fn (array $block): bool => null !== $block['blockName']));
    $assert(1 === count($root) && 'root' === ($root[0]['attrs']['anchor'] ?? null), "The {$slug} template starts with the app root.");
    $children = array_values(array_filter($root[0]['innerBlocks'], static fn (array $block): bool => null !== $block['blockName']));
    $assert(2 === count($children), "The {$slug} root holds the frame and the pinned bar.");
    $frame = array_values(array_filter($children[0]['innerBlocks'], static fn (array $block): bool => null !== $block['blockName']));
    $names = array_map(static fn (array $block): string => 'core/template-part' === $block['blockName'] ? 'part:' . $block['attrs']['slug'] : $block['blockName'], $frame);
    $assert(3 === count($names) && 'core/group' === $names[0] && 'core/post-content' === $names[1] && 'part:footer' === $names[2], "The {$slug} frame keeps the header layer, post-content and the footer in source order.");
    $assert(str_contains($markup, 'blocks-engine-frame-content') && str_contains($markup, 'Call us'), "The {$slug} template keeps the post-content marker and the pinned bar.");
}

// The theme drops Core's post-content wrapper element for the marked block, so
// the page content stays a direct child of the frame, as in the source.
$functions = '';
foreach ($plan['writes'] as $write) if (str_ends_with((string) $write['target_path'], 'functions.php')) $functions = (string) ($write['payload']['data'] ?? '');
$assert(str_contains($functions, "render_block_core/post-content") && str_contains($functions, 'blocks-engine-frame-content'), 'The theme strips the post-content wrapper for the marked block.');

// A page is left alone when the split is not clearly safe: here the entry page
// has two header references (a desktop and a mobile document).
$pair = static fn (string $variant): string => '<div class="' . $variant . '-document"><div id="root"><div class="app"><header class="masthead"><p>Brand</p></header><main><h1>Home</h1></main><footer class="colophon"><p>Shared footer</p></footer></div></div></div>';
$single = static fn (string $title): string => '<div id="root"><div class="app"><header class="masthead"><p>Brand</p></header><main><h1>' . $title . '</h1></main><footer class="colophon"><p>Shared footer</p></footer></div></div>';
$fallback = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $pair('desktop') . $pair('mobile'), 'about.html' => $single('About'))))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($fallback);
$fallbackTemplates = ThemeTemplates::rendered($fallback);
$fallbackPages = array_column($fallback['pages'], 'canonical_block_markup', 'slug');
$assert(!str_contains($fallbackTemplates['front-page'] ?? '', 'wp:template-part') && str_contains($fallbackPages['home'] ?? '', 'wp:template-part'), 'A page that cannot be split safely keeps its references in place.');

// A popup that a button in the content opens mounts at the end of its document,
// after the footer. It is that route's content: neither its form nor its markup
// keeps the route from the shared page template. A popup the footer bar opens
// belongs to the frame. A popup can hold a main of its own (a side cart), which
// is not the page's main.
$popup = static fn (string $key, string $body): string => '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '">' . $body . '</div>';
$trigger = static fn (string $key, string $label): string => '<button id="open-' . $key . '" type="button" data-blocks-engine-capture-disclosure-label="' . $label . '" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-haspopup="dialog">' . $label . '</button>';
$form = '<form action="/join" method="post"><label for="email">Email</label><input id="email" type="email" name="email"><button type="submit">Send</button></form>';
$scoped = static fn (string $title, string $content): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><div id="root"><header class="masthead"><nav><a href="index.html">Home</a><a href="about.html">About</a><a href="team.html">Team</a></nav></header><main><h1>' . $title . '</h1>' . $content . '</main><footer class="colophon"><p>Shared footer</p></footer><div class="cta"><p>Call us</p>' . $trigger('hours', 'Hours') . $popup('hours', '<p>Open daily</p>') . '</div></div></div></body></html>';
$probe = static fn (string $key, string $label, string $body): array => array('status' => 'captured', 'trigger' => array('selector' => '#open-' . $key, 'tag' => 'button', 'label' => $label, 'ariaHaspopup' => 'dialog', 'dataBindings' => array()), 'dialog' => array('html' => $body, 'htmlBytes' => strlen($body), 'htmlTruncated' => false));
$hours = $probe('hours', 'Hours', '<p>Open daily</p>');
$popupPages = array(
    'index' => array($scoped('Home', '<p>Welcome</p>'), array($hours)),
    'about' => array($scoped('About', '<p>Who we are</p>'), array($hours)),
    'team' => array($scoped('Team', $trigger('join', 'Join') . $popup('join', $form)), array($hours, $probe('join', 'Join', $form))),
    'shop' => array($scoped('Shop', $trigger('cart', 'Cart') . $popup('cart', '<main class="cart" style="padding:24px"><p>Your cart is empty</p></main>')), array($hours, $probe('cart', 'Cart', '<main class="cart" style="padding:24px"><p>Your cart is empty</p></main>'))),
    'work' => array($scoped('Work', $trigger('filter', 'Filter') . $popup('filter', '<p>Newest first</p>')), array($hours, $probe('filter', 'Filter', '<p>Newest first</p>'))),
);
$files = $routes = $states = array();
foreach ($popupPages as $name => [$html, $probes]) {
    $url = 'https://example.test/' . ('index' === $name ? '' : $name . '.html');
    $files[] = array('path' => $name . '.html', 'content' => $html);
    $routes[] = array('url' => $url, 'path' => $name . '.html');
    $states[] = array('sourceUrl' => $url, 'components' => captured_components($probes));
}
$files[] = array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $routes)));
$files[] = array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => $states)));
$popups = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($popups);
$popupTemplates = ThemeTemplates::rendered($popups);
$assert(array() === preg_grep('/^page-/', array_map('strval', array_keys($popupTemplates))), 'No route with a popup gets a template of its own: ' . implode(', ', array_keys($popupTemplates)));
$assert(str_contains($popupTemplates['page'], '"slug":"header"') && str_contains($popupTemplates['page'], '"slug":"footer"'), 'The page template holds the shared header and footer.');
$assert(1 === substr_count($popupTemplates['page'], '"blocksEngineDialog"') && str_contains($popupTemplates['page'], 'Open daily'), 'The popup that the footer bar opens stays in the template.');
$own = array('home' => array(), 'about' => array(), 'team' => array('open-join', 'Send'), 'shop' => array('open-cart', 'Your cart is empty'), 'work' => array('open-filter', 'Newest first'));
foreach ($popups['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    $assert(!str_contains($markup, 'masthead') && !str_contains($markup, 'colophon') && !str_contains($markup, 'wp:template-part') && !str_contains($markup, 'Open daily'), $page['slug'] . ' content holds no chrome.');
    $needles = $own[$page['slug']];
    $assert((array() === $needles ? 0 : 1) === substr_count($markup, '"data-blocks-engine-triggers":'), $page['slug'] . ' content holds only its own popup.');
    if (array() !== $needles) $assert(str_contains($markup, 'id="' . $needles[0] . '"') && str_contains($markup, '"data-blocks-engine-triggers":"' . $needles[0] . '"') && str_contains($markup, $needles[1]), $page['slug'] . ' keeps the popup, its trigger and its body together.');
}
$binding = array_column($popups['runtime_declarations'], null, 'kind')['entity_collection']['payload']['entities'][0]['bindings'][0];
$assert($binding['search_block_markup'] === substr(array_column($popups['pages'], 'canonical_block_markup', 'slug')['team'], $binding['position']['offset'], $binding['position']['length']), 'The form binding of the popup points at the form in the page content.');

echo "shell-frame-hoist: ok\n";
