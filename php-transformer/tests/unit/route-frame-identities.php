<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Each page's container carries a page-unique id (and classes derived from
// it) and wraps the site header and footer, as a Wix page does. The inner
// pages share one layout, so they share one template instead of one
// template per page, and each page keeps the container rules it matched.
// One inner page's frame also matches an attribute selector its own
// stylesheet names; the shared frame carries that hook, gated off the rest.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$nav = '<a href="index.html">Home</a> <a href="about.html">About</a> <a href="a.html">A</a> <a href="b.html">B</a>';
$page = static fn(string $title, string $id, string $rows, string $motion = ''): string => '<!doctype html><html><head><title>' . $title . '</title><style>#' . $id . '{display:grid;background:#fafafa}.' . $id . ' .' . $id . '-container{display:grid;grid-template-rows:' . $rows . '}' . ('' === $motion ? '' : '[data-motion="' . $motion . '"]{outline:3px solid #c03}') . '</style></head><body><div id="root"><div id="' . $id . '" class="page ' . $id . '"' . ('' === $motion ? '' : ' data-motion="' . $motion . '"') . '><div class="' . $id . '-container"><header class="site">' . $nav . '</header><main><h1>' . $title . '</h1><p>' . $title . ' text.</p></main><footer class="site"><p>© Co</p></footer></div></div></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', 'home1', 'auto auto auto auto'),
    'about.html' => $page('About', 'abt12', 'auto 40px auto', 'reveal'),
    'a.html' => $page('Alpha', 'pga11', 'auto 10px auto'),
    'b.html' => $page('Beta', 'pgb22', 'auto 20px auto'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$custom = array_diff(array_keys($templates), WordPressSitePlan::NATIVE_TEMPLATE_SLUGS);
if (array() !== $custom) $fail('inner pages that differ only by their container id render through the generic page template, got ' . implode(', ', $custom));
foreach ($plan['pages'] as $page) if (isset($page['metadata']['post_meta']['_wp_page_template'])) $fail($page['slug'] . ' should not select a route template');
preg_match('/"anchor":"(abt12|pga11|pgb22)"/', $templates['page'] ?? '', $shared) || $fail('the page template keeps one inner page container id');
$shared = $shared[1];
if (str_contains($templates['front-page'] ?? '', $shared) || !str_contains($templates['front-page'] ?? '', '"anchor":"home1"')) $fail('the entry route keeps its own frame');

$roots = array_column(array_map(static fn(array $page): array => array('slug' => $page['slug'], 'class' => (string) ($page['document_metadata']['root_attributes']['class'] ?? '')), $plan['pages']), 'class', 'slug');
$route = static function (string $slug) use (&$roots, $fail): string { return preg_match('/be-r-[0-9a-f]+/', $roots[$slug] ?? '', $match) ? $match[0] : $fail($slug . ' carries a route class'); };
$css = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null))));
foreach (array('abt12', 'pga11', 'pgb22') as $id) if ($id !== $shared && str_contains($css, $id)) $fail('no stylesheet still names the replaced container id ' . $id);
$inner = array('about' => 'auto 40px auto', 'a' => 'auto 10px auto', 'b' => 'auto 20px auto');
foreach ($inner as $slug => $rows) {
    preg_match('/\\.' . $shared . '(:where\\(:root:(is|not)\\(([^)]*)\\) \\*\\)) \\.' . $shared . '-container\\1\\{display:grid;grid-template-rows:' . preg_quote($rows, '/') . '\\}/', $css, $rule) || $fail($slug . ' keeps its own container rows under one route gate');
    $classes = explode(',', str_replace('.', '', $rule[3]));
    $others = array_map($route, array_keys(array_diff_key($inner, array($slug => true))));
    // A renamed route matches its own gate; the template's own route matches wherever no other member's route class is.
    if ('is' === $rule[2] ? array($route($slug)) !== $classes : array() !== array_diff($others, $classes) || in_array($route($slug), $classes, true)) $fail($slug . ' rows are gated to its route alone');
}
preg_match('/([^{}]*)\\{outline:3px solid #c03\\}/', $css, $motion) || $fail('the about frame keeps its attribute rule');
preg_match_all('/be-r-[0-9a-f]+/', $motion[1], $gated);
if (array() !== array_diff(array($route('a'), $route('b')), $gated[0]) || in_array($route('about'), $gated[0], true) || !str_contains($motion[1], ':not(')) $fail('the about-only attribute rule is gated off the other inner routes, got ' . $motion[1]);

// The page's own backdrop names the route token in ids and in a class that no
// id spells out, which its per-device class record repeats as escaped JSON.
// The pages still share one template and each keeps its own backdrop colour. A
// page whose link or script names its backdrop, or whose frame has another
// box, keeps a template of its own. The page with another box still places the
// one stored backdrop, in its own colour; the linked and scripted ones do not.
$backdrop = static fn(string $title, string $token, string $color, string $content = '', string $extra = ''): string => '<!doctype html><html><head><title>' . $title . '</title><style>.backdrop_' . $token . '{position:fixed;inset:0}#canvas_' . $token . '{background:' . $color . ';height:100%}.site{padding:8px}.badge{padding:4px}</style></head><body><div id="root"><div class="backdrop_' . $token . ' layer" data-blocks-engine-capture-device-class="{&quot;desktop&quot;:&quot;backdrop_' . $token . ' layer&quot;,&quot;mobile&quot;:&quot;layer&quot;}"><div id="canvas_' . $token . '" class="canvas"><div id="tint_canvas_' . $token . '" class="tint"></div></div></div>' . $extra . '<header class="site">' . $nav . '</header><main id="' . $token . '"><h1>' . $title . '</h1><p>' . $title . ' text.</p>' . $content . '</main><footer class="site"><p>© Co</p></footer></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $backdrop('Home', 'hm0aa', '#010101'),
    'about.html' => $backdrop('About', 'ab1bb', '#020202'),
    'a.html' => $backdrop('Alpha', 'al2cc', '#030303'),
    'b.html' => $backdrop('Beta', 'be3dd', '#040404'),
    'linked.html' => $backdrop('Linked', 'ln4ee', '#050505', '<p><a href="#canvas_ln4ee">Backdrop</a></p>'),
    'scripted.html' => str_replace('</body>', '<script>document.getElementById("canvas_sc5ff").dataset.ready = "1";</script></body>', $backdrop('Scripted', 'sc5ff', '#060606')),
    'odd.html' => $backdrop('Odd', 'od6gg', '#070707', '', '<div class="badge"><p>New here</p></div>'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$custom = array_values(array_diff(array_keys($templates), WordPressSitePlan::NATIVE_TEMPLATE_SLUGS));
sort($custom);
if (array('page-linked', 'page-odd', 'page-scripted') !== $custom) $fail('only pages with a real difference or a used id keep a template, got ' . implode(', ', $custom));
if (!str_contains($templates['page-linked'], 'id="canvas_ln4ee"') || !str_contains($templates['page-scripted'], 'id="canvas_sc5ff"')) $fail('a linked or scripted id stays on its page');
$frame = $templates['page'] . implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
if (1 !== preg_match_all('/id="canvas_(ab1bb|al2cc|be3dd)"/', $frame, $shared)) $fail('the pages share one backdrop');
$shared = array($shared[0][0], $shared[1][0]);
if (3 !== preg_match_all('/backdrop_' . $shared[1] . ' layer/', $frame) || 1 === preg_match('/_(?:' . implode('|', array_diff(array('ab1bb', 'al2cc', 'be3dd'), array($shared[1]))) . ')/', $frame)) $fail('the class follows the id it is built with');
$css = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null))));
$gates = array();
foreach (array('home' => '#010101', 'about' => '#020202', 'a' => '#030303', 'b' => '#040404', 'odd' => '#070707') as $slug => $color) {
    preg_match('/#canvas_' . $shared[1] . ':where\\(:root:(is|not)\\(([^)]*)\\) \\*\\)[^{}]*\\{[^}]*' . $color . '/', $css, $rule) || $fail($slug . ' keeps its own backdrop colour');
    $gates[$slug] = $rule[1] . ' ' . $rule[2];
}
// Pages made later in WordPress match the open gate.
if (!str_starts_with($gates['home'], 'is ')) $fail('a new page does not take the entry page backdrop');
$backdrops = array_keys(array_filter(array_column($plan['template_parts'], 'canonical_block_markup', 'slug'), static fn(string $markup): bool => str_contains($markup, 'id="canvas_')));
if (isset($templates['front-page'])) $fail('an entry page with the same frame renders through the page template');
if (1 !== count($backdrops)) $fail('one part stores the shared backdrop, got ' . implode(', ', $backdrops));
foreach (array('page' => 1, 'page-odd' => 1, 'page-linked' => 0, 'page-scripted' => 0) as $slug => $references) if ($references !== substr_count($templates[$slug], '"slug":"' . $backdrops[0] . '"')) $fail($slug . ' places the shared backdrop ' . $references . ' times');
if (str_contains($templates['page-odd'], 'canvas_')) $fail('a frame with another box repeats no backdrop');
// Route classes follow the source path, so they are the ones read above.
$roots = array_column(array_map(static fn(array $page): array => array('slug' => $page['slug'], 'class' => (string) ($page['document_metadata']['root_attributes']['class'] ?? '')), $plan['pages']), 'class', 'slug');
foreach ($gates as $slug => $gate) if (str_starts_with($gate, 'is ') !== str_contains($gate, $route($slug))) $fail($slug . ' colour is gated to its route, got ' . $gate);

// A button in the frame, outside the header and footer, carries a marker for
// the rules it matched. Pages whose own stylesheets give that button another
// hover colour still share one template, and each keeps its own.
$docked = static fn(string $title, string $token, string $color, string $button): string => str_replace(array('</style>', '</footer>'), array('.dock{position:fixed;bottom:0;right:0;display:flex}.dock .act{display:block;height:44px;width:44px;background:#123456;color:#fff;text-align:center}.dock .act:hover{background:' . $button . '}.dock .act .lbl{position:absolute;white-space:nowrap}</style>', '</footer><div class="dock" id="dock"><a class="act" role="button" href="tel:123"><span class="lbl">Chat</span></a></div>'), $backdrop($title, $token, $color));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $backdrop('Home', 'hm0aa', '#010101'),
    'about.html' => $docked('About', 'ab1bb', '#020202', '#a10000'),
    'a.html' => $docked('Alpha', 'al2cc', '#030303', '#a20000'),
    'b.html' => $docked('Beta', 'be3dd', '#040404', '#a30000'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$custom = array_diff(array_keys($templates), WordPressSitePlan::NATIVE_TEMPLATE_SLUGS);
if (array() !== $custom) $fail('pages whose frames differ by a button marker share the page template, got ' . implode(', ', $custom));
$frame = $templates['page'] . implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
if (1 !== count(array_unique(preg_match_all('/blocks-engine-control-[a-f0-9]{12}-\d+/', $frame, $markers) ? $markers[0] : array()))) $fail('the shared frame carries one button marker');
$css = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null))));
foreach (array('about' => '#a10000', 'a' => '#a20000', 'b' => '#a30000') as $slug => $color) {
    preg_match('/([^{}]*' . $markers[0][0] . '[^{}]*)\{[^}]*' . $color . '/', $css, $rule) || $fail($slug . ' keeps its own button hover colour');
    preg_match('/:root:(is|not)\(([^)]*)\)/', $rule[1], $gate) || $fail($slug . ' button hover colour is gated to its route, got ' . $rule[1]);
    if (('is' === $gate[1]) !== str_contains($gate[2], $route($slug))) $fail($slug . ' button hover colour is gated to its route, got ' . $rule[1]);
}

// Two pages of one layout, captured differently: on one the tablet capture
// also saw the shared footer line fade in. A third page looks like them, but
// its button carries the marker of another page's rules. The first two share
// the page template and all of them share the footer; the third stays apart
// without keeping the first two from sharing.
$fading = static function (string $title, string $token, string $color, string $button, array $devices, string $extra = '') use ($docked): string {
    $evidence = htmlspecialchars((string) json_encode(array(
        'attributes' => array('data-reveal' => array('before' => null, 'after' => 'done')), 'threshold' => array(0.15), 'repeat' => false, 'devices' => $devices,
        'cssAnimations' => array(array('name' => 'fade', 'timing' => array('duration' => 900), 'frames' => array())),
    )), ENT_QUOTES);
    $inline = htmlspecialchars((string) json_encode(array_fill_keys($devices, '')), ENT_QUOTES);
    $line = '<div id="line" class="line" style="animation-name: none !important;" data-reveal="done" data-blocks-engine-capture-device-inline="' . $inline . '" data-blocks-engine-capture-viewport-entrance="' . $evidence . '"><p>Open daily</p></div>';
    return str_replace(array('<p>© Co</p>', '<div class="dock"'), array('<p>© Co</p>' . $line, $extra . '<div class="dock"'), $docked($title, $token, $color, $button));
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $fading('Home', 'hm0aa', '#010101', '#a10000', array('mobile'), '<div class="badge"><p>Welcome</p></div>'),
    'about.html' => $fading('About', 'ab1bb', '#020202', '#a20000', array('mobile')),
    'a.html' => $fading('Alpha', 'al2cc', '#030303', '#a20000', array('mobile', 'tablet')),
    'b.html' => $fading('Beta', 'be3dd', '#040404', '#a10000', array('mobile')),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
if (1 !== count($footers) || 4 !== count($footers[0]['placement']['source_paths'] ?? array())) $fail('a footer whose entrance one capture saw on another device is one footer, got ' . json_encode(array_map(static fn(array $part): array => $part['placement']['source_paths'] ?? array(), $footers)));
$assigned = array_column(array_map(static fn(array $page): array => array('slug' => $page['slug'], 'template' => $page['metadata']['post_meta']['_wp_page_template'] ?? 'page'), $plan['pages']), 'template', 'slug');
if ('page' !== $assigned['about'] || 'page' !== $assigned['a'] || 'page-b' !== $assigned['b']) $fail('two pages of one layout share a template beside a look-alike page, got ' . json_encode($assigned));
echo "ok\n";
