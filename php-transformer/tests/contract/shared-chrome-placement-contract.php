<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\SharedChromeCases;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EntityEquivalence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

/*
 * A site's chrome captured on several routes carries route state that is not
 * part of the chrome: the home route's in-page links resolve to fragment
 * targets the capture placed inside the header, a scroll script left a state
 * class on the home header that no rule renders at rest, and the responsive
 * capture hooked an element whose two viewport styles differed only in
 * spelling. The chrome still renders the same on every route, so every route
 * binds the same parts and the home route keeps its fragment targets.
 */
$hook = 'data-blocks-engine-capture-responsive-0a1b2c3d4e5f';
$css = '.bar{display:flex;gap:12px;background:#123}.bar.is-pinned{transition-delay:0s}.bar.is-pinned.is-revealed{visibility:visible}.signup-row{gap:8px}.consent-box{width:18px;height:18px;accent-color:#123}.join{background:#123;color:#fff}';
$header = static function (string $state, string $targets): string {
    return '<header id="site-top"><section id="site-top-bar" class="bar' . $state . '">' . $targets . '<p class="brand">Brand</p><nav><a href="/">Home</a><a href="/about/">About</a><a href="/#signup">Sign up</a></nav></section></header>';
};
$target = static fn (string $id): string => '<span id="' . $id . '" data-blocks-engine-capture-anchor-target="' . $id . '" data-blocks-engine-capture-anchor-source-id="site-top-bar" aria-hidden="true" style="position: absolute;overflow: hidden;pointer-events: none;width: 0px;height: 0px"></span>';
$footer = static function (string $rowClass, string $rowStyle, string $labelStyle = 'font-weight:700;color:#123'): string {
    return '<footer id="site-bottom"><section class="closing"><h2>Stay in touch</h2><div class="' . $rowClass . '" style="' . $rowStyle . '"><p>Monthly notes</p><p>No spam</p></div><form aria-label="Notes"><label class="consent-label"><input type="checkbox" class="consent-box" name="consent" required> <span class="consent" style="' . $labelStyle . '">Yes, send me notes.</span></label><button type="button" class="join">Join</button></form><p>&copy; Example</p></section></footer>';
};
$page = static fn (string $head, string $header, string $main, string $footer): string => '<!doctype html><html><head><style>' . $head . '</style></head><body>' . $header . '<main>' . $main . '</main>' . $footer . '</body></html>';
$inner = static fn (string $title, string $body): string => $page($css . '@media(max-width:600px){.' . $hook . '{display:grid!important;width: 100%!important}}', $header('', ''), '<h1>' . $title . '</h1><p>' . $body . '</p>', $footer('signup-row ' . $hook, 'display:grid;width:100%'));
$home = $page($css, $header(' is-pinned', $target('signup') . $target('features')), '<h1>Welcome</h1><p><a href="#signup">Join the list</a></p><section><h2>Features</h2><p><a href="#features">Read more</a></p></section>', $footer('signup-row', 'display: grid;width: 100%', 'color: #123;font-weight: 700'));

$cases['equivalent chrome shares parts without leaking route state'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $home,
        'about/index.html' => $inner('About', 'Who we are.'),
        'contact/index.html' => $inner('Contact', 'Write to us.'),
    )),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($hook): void {
        $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
        $templates = ThemeTemplates::rendered($plan);
        $pages = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
        $extracted = array();
        foreach ($plan['diagnostics'] as $diagnostic) if ('wordpress_site_plan_shell_extracted' === ($diagnostic['code'] ?? null)) $extracted[$diagnostic['area']] = $diagnostic;
        foreach (array('header', 'footer') as $area) {
            $assert(3 === ($extracted[$area]['page_count'] ?? null) && array() === ($extracted[$area]['exclusions'] ?? null), "The {$area} joins one shared part on every route, the home route included: " . json_encode($extracted[$area] ?? null));
            $assert(1 === preg_match_all('/<!-- wp:template-part \{[^}]*"area":"' . $area . '"/', $templates['front-page'] ?? ''), "The front-page template binds the shared {$area} part.");
        }
        foreach ($pages as $source => $markup) {
            $assert(!str_contains($markup, 'Brand') && !str_contains($markup, 'Stay in touch') && !str_contains($markup, 'is-pinned'), "{$source} keeps no inline chrome: {$markup}");
        }
        $parts = implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
        $assert(!str_contains($parts, 'is-pinned') && !str_contains($parts, '"anchor":"signup"') && !str_contains($parts, $hook), 'Shared parts carry neither route state nor a capture hook that only restates inline style.');
        $homeDocument = ($templates['front-page'] ?? '') . ($pages['index.html'] ?? '');
        foreach (array('signup', 'features') as $fragment) {
            $assert(1 === substr_count($homeDocument, '"anchor":"' . $fragment . '"'), "The home route keeps its #{$fragment} fragment target outside the shared header.");
            foreach (array('about/index.html', 'contact/index.html') as $source) $assert(!str_contains($pages[$source], '"anchor":"' . $fragment . '"'), "{$source} does not gain the home route's #{$fragment} target.");
        }
    },
);

// Each route's own layout places the shared footer: the same rule names the
// footer on every route but declares that route's grid row. One global rule
// cannot hold every placement, so each route keeps its own: a page-scoped
// sheet, or a rule gated to that route in the reconciled inline sheet.
$placed = static fn (int $row, string $title): string => $page($css . '.page{display:grid}#site-bottom{grid-row:' . $row . ';background:#eee}', $header('', ''), '<h1>' . $title . '</h1>', $footer('signup-row', 'display:grid;width:100%'));

$cases['route-owned footer placement'] = array(
    'input' => array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $placed(9, 'Welcome'),
        'about/index.html' => $placed(2, 'About'),
        'contact/index.html' => $placed(3, 'Contact'),
    )),
    'options' => array('index.html' => 9, 'about/index.html' => 2, 'contact/index.html' => 3),
    'expected' => static function (TransformerResult $result, Closure $assert, array $options): void {
        $placement = $result->toArray()['source_reports']['wordpress_site_plan'];
        $footerShell = current(array_filter($placement['diagnostics'], static fn (array $row): bool => 'wordpress_site_plan_shell_extracted' === ($row['code'] ?? null) && 'footer' === ($row['area'] ?? null)));
        $assert(3 === ($footerShell['page_count'] ?? null), 'A footer placed differently by each route still joins one shared part: ' . json_encode($footerShell));
        foreach ($options as $source => $row) {
            foreach ($placement['assets'] as $asset) {
                if ('css' !== ($asset['kind'] ?? null) || !preg_match('/grid-row:\s*' . $row . '\b/', (string) ($asset['content'] ?? ''))) continue;
                $scopes = array_column($asset['scopes'] ?? array(), 'source_path');
                if (array($source) === $scopes) continue;
                preg_match_all('/([^{}]*)\{[^{}]*grid-row:\s*' . $row . '\b[^{}]*\}/', (string) $asset['content'], $rules);
                foreach ($rules[1] as $selector) {
                    $assert(1 === preg_match('/\.be-rs?-[0-9a-f]+/', $selector), "Only {$source} applies its footer placement (row {$row}): " . json_encode($asset['scopes'] ?? null) . ' ' . $selector);
                }
            }
        }
    },
);

// A state class some author rule paints at rest is the chrome's own variant;
// a hook whose rule sets more than the inline style is a width-scoped
// presentation. Either difference gives the home chrome its own variant
// part (#6723): it renders differently, yet stays out of post content.
$responsive = static fn (string $title): string => $page($css . '@media(max-width:600px){.' . $hook . '{display:block!important;width: 100%!important}}', $header('', ''), '<h1>' . $title . '</h1>', $footer('signup-row ' . $hook, 'display:grid;width:100%'));
$variants = array(
    'painted home header state' => array('header', array(
        'index.html' => $page($css . '.bar.is-pinned{background:#900}', $header(' is-pinned', ''), '<h1>Welcome</h1>', $footer('signup-row', 'display:grid;width:100%')),
        'about/index.html' => $page($css, $header('', ''), '<h1>About</h1>', $footer('signup-row', 'display:grid;width:100%')),
        'contact/index.html' => $page($css, $header('', ''), '<h1>Contact</h1>', $footer('signup-row', 'display:grid;width:100%')),
    )),
    'width-scoped home footer presentation' => array('footer', array(
        'index.html' => $page($css, $header('', ''), '<h1>Welcome</h1>', $footer('signup-row', 'display:grid;width:100%')),
        'about/index.html' => $responsive('About'),
        'contact/index.html' => $responsive('Contact'),
    )),
);
foreach ($variants as $name => [$area, $files]) {
    $cases[$name] = array(
        'input' => array('entrypoint' => 'index.html', 'files' => $files),
        'options' => array('area' => $area),
        'expected' => static function (TransformerResult $result, Closure $assert, array $options): void {
            $area = $options['area'];
            $negative = $result->toArray()['source_reports']['wordpress_site_plan'];
            $negativeTemplates = ThemeTemplates::rendered($negative);
            preg_match_all('/"slug":"(' . $area . '[^"]*)"/', $negativeTemplates['front-page'] ?? '', $homeParts);
            preg_match_all('/"slug":"(' . $area . '[^"]*)"/', $negativeTemplates['page'] ?? '', $innerParts);
            $assert(array($area) === array_values(array_unique($innerParts[1])) && 1 === count(array_unique($homeParts[1])) && $area !== $homeParts[1][0], "A home {$area} that renders differently binds its own variant part: " . json_encode(array($homeParts[1], $innerParts[1])));
            $assert(!str_contains(array_column($negative['pages'], 'canonical_block_markup', 'source_path')['index.html'] ?? '', 'header' === $area ? 'Brand' : 'Stay in touch'), "The differing home {$area} leaves post content.");
        },
    );
}

// A runtime entity's source contract losses report its page's stylesheet set.
// Two captures of the same form on routes with different stylesheets are the
// same entity.
$form = array('form' => array('id' => 'newsletter'), 'controls' => array(array('type' => 'email', 'label' => 'Email')), 'bindings' => array(array('role' => 'form', 'source_path' => 'index.html')));
$formVariants = array(
    'stylesheet losses do not split form entities' => array(
        $form + array('source_contract_losses' => array('unsupported_selector:.a:hover')),
        $form + array('source_contract_losses' => array('unsupported_selector:.b:focus')),
        true,
    ),
    'unsupported rule properties do not split form entities' => array(
        $form + array('presentation_graph' => array('unsupported_rules' => array(array('selector' => '.a:hover', 'properties' => array('color'))))),
        $form + array('presentation_graph' => array('unsupported_rules' => array(array('selector' => '.a:hover', 'properties' => array('background'))))),
        true,
    ),
    'different controls split form entities' => array(
        $form,
        array('controls' => array(array('type' => 'text', 'label' => 'Name'))) + $form,
        false,
    ),
);
foreach ($formVariants as $name => [$first, $second, $expected]) {
    $cases[$name] = array(
        'input' => array($first, $second),
        'options' => 'forms',
        'actual' => static fn (array $forms, string $kind): bool => EntityEquivalence::key($forms[0], $kind) === EntityEquivalence::key($forms[1], $kind),
        'expected' => $expected,
    );
}

/**
 * A page backdrop that preceded the chrome inside a shared layout ancestor
 * must still paint behind the chrome once the chrome is a template part.
 *
 * In the source, a positioned site wrapper encloses an absolutely positioned
 * page background and the header, content and footer. The background is
 * sized to that wrapper, so it paints behind the header too. Hoisted into
 * template parts, the header and footer render outside the wrapper, which
 * stays in post-content. The wrapper's box now starts below the header, so
 * the band behind the header falls back to the WordPress canvas (white).
 *
 * The template root (`.wp-site-blocks`) is what spans the chrome and the
 * content in WordPress. It takes over the containing-block role from the
 * wrapper ancestors that held the backdrop, and the chrome roots are kept
 * positioned so they still paint above that backdrop.
 */

$links = '<nav><a href="index.html">Home</a><a href="about.html">About</a><a href="shop.html">Shop</a></nav>';
$backdrop = '<div class="page-bg" style="position:absolute;inset:0;background:#fffaf2"></div>';

$backdropInput = static function (string $header, string $before, bool $attributed = false) use ($links): array {
    $document = static function (string $title, string $suffix) use ($header, $before, $links): string {
        $footer = '<footer id="site-footer" class="site-footer"><p>Dunbar footer</p>' . $links . '</footer>';
        return '<div id="site" class="site" style="position:relative">' . $before
            . '<div id="root" class="root" style="position:relative">' . str_replace('>Shop<', '' === $suffix ? '>Shop<' : '>Shop now<', $header)
            . '<main><h1>' . $title . '</h1><p>Body copy.</p></main>' . $footer . '</div></div>';
    };
    // A capture that marks each device document with its scope attributes
    // partitions the parts as layout-shells rather than class-only groups.
    $marker = static fn(string $device): string => $attributed ? ' data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope=""' : '';
    $page = static fn(string $title): string => '<div class="data-blocks-engine-capture-desktop-document"' . $marker('desktop') . '>' . $document($title, '') . '</div><div class="data-blocks-engine-capture-mobile-document"' . $marker('mobile') . '>' . $document($title, 'mobile') . '</div>';
    return array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Home'),
        'about.html' => $page('About'),
        'shop.html' => $page('Shop'),
    ));
};

$header = '<header id="site-header" class="site-header"><p>Dunbar Oaks</p>' . $links . '</header>';

$context = static function (TransformerResult $result): array {
    $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
    return array(
        'parts' => array_column($plan['template_parts'], null, 'area'),
        'css' => implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['path'] ?? ''), 'shared-chrome-context')), 'content')),
    );
};

$cases['positioned ancestor backdrop transfer'] = array(
    'input' => $backdropInput($header, $backdrop),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $backed = $context($result);
        $headerPart = $backed['parts']['header'] ?? array();
        $assert('shared_shell' === ($headerPart['placement']['kind'] ?? null) && !empty($headerPart['ancestor_context']['preceded']), '1a: the fixture hoists a preceded header into a shared part: ' . json_encode($headerPart['placement'] ?? null));
        $assert(array('site', 'site--data-blocks-engine-capture-mobile') === ($headerPart['ancestor_context']['backdrop_ids'] ?? null), '1b: the header records the ancestors that held its backdrop, in every viewport variant: ' . json_encode($headerPart['ancestor_context'] ?? null));
        $assert(str_contains($backed['css'], ':where(.wp-site-blocks){position:relative}'), '1c: the template root becomes the backdrop containing block: ' . $backed['css']);
        $assert(str_contains($backed['css'], '.wp-site-blocks #site,.wp-site-blocks #site--data-blocks-engine-capture-mobile{position:static}'), '1d: the backdrop wrappers give up their containing-block role on the front end only: ' . $backed['css']);
        $assert(!preg_match('/#root(?:--data-blocks-engine-capture-mobile)?[,{]/', $backed['css']), '1e: an ancestor that holds only chrome and content keeps its positioning: ' . $backed['css']);
        $assert(str_contains($backed['css'], ':where(#site-header){z-index:1}'), '1f: the #2550 header root lift still holds: ' . $backed['css']);
        $assert(1 === preg_match('/:where\([^)]*#site-header[,)][^{]*\{position:relative\}/', $backed['css']) && 1 === preg_match('/:where\([^)]*#site-footer[,)][^{]*\{position:relative\}/', $backed['css']) && str_contains($backed['css'], '#site-header--data-blocks-engine-capture-mobile'), '1g: header and footer roots stay positioned above the backdrop: ' . $backed['css']);
    },
);

$cases['unpreceded header keeps containment'] = array(
    'input' => $backdropInput($header, ''),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $plain = $context($result);
        $assert('shared_shell' === ($plain['parts']['header']['placement']['kind'] ?? null), '2a: the unpreceded header still hoists.');
        $assert(array() === ($plain['parts']['header']['ancestor_context']['backdrop_ids'] ?? array()), '2b: no backdrop ancestors without preceding content: ' . json_encode($plain['parts']['header']['ancestor_context'] ?? null));
        $assert(!str_contains($plain['css'], 'wp-site-blocks'), '2c: no containing-block transfer without a backdrop: ' . $plain['css']);
    },
);

$cases['unanchored header keeps containment'] = array(
    'input' => $backdropInput('<header class="site-header"><p>Dunbar Oaks</p>' . $links . '</header>', $backdrop),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $unanchored = $context($result);
        $assert('shared_shell' === ($unanchored['parts']['header']['placement']['kind'] ?? null), '3a: the unanchored header still hoists.');
        $assert(!str_contains($unanchored['css'], 'wp-site-blocks'), '3b: no containing-block transfer when a chrome root cannot be lifted: ' . $unanchored['css']);
    },
);

// 5. A mobile document whose site container is capped at 320px (Wix's
// non-responsive mobile sheet) keeps it there; the desktop container, which
// spans the page, still hands its role to the template root.
$mobileCap = '<style>:where(.data-blocks-engine-capture-mobile-document) #site{width:320px;margin:0 auto}</style>';

$cases['mobile width-capped backdrop stays contained'] = array(
    'input' => $backdropInput($header, $backdrop . $mobileCap),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $capped = $context($result);
        $assert(str_contains($capped['css'], '.wp-site-blocks #site{position:static}'), '5a: the full-width desktop container still moves: ' . $capped['css']);
        $assert(!str_contains($capped['css'], '#site--data-blocks-engine-capture-mobile'), '5b: the 320px mobile container keeps its own box: ' . $capped['css']);
    },
);

// 6. The same capture with scope-attributed device documents (Wix): the
// chrome roots are still found inside each device-document shell.

$cases['scope-attributed device shells transfer backdrop'] = array(
    'input' => $backdropInput($header, $backdrop, true),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $attributed = $context($result);
        $assert(str_contains($attributed['css'], ':where(.wp-site-blocks){position:relative}') && str_contains($attributed['css'], ':where(#site-header){z-index:1}'), '6: layout-shell device documents keep the backdrop transfer and header lift: ' . $attributed['css']);
    },
);

// 4. A narrower, stacked wrapper (#page{max-width:960px;z-index:2}) is a box
// the template root does not share: moving its containing-block role would
// widen the backdrop to the page and drop the wrapper's stacking context.
$narrowInput = static function (bool $split) use ($links): array {
    $doc = static fn(string $title): string => '<style>#page{position:relative;max-width:960px;margin:0 auto;z-index:2}.deco{position:absolute;inset:0;background:#fdf}</style>'
        . '<div id="page" class="site"><div class="deco"></div><header id="masthead" class="site-header">' . $links . '</header><main><h1>' . $title . '</h1></main><footer id="colophon">© x</footer></div>';
    $page = static fn(string $title): string => $split
        ? '<div class="data-blocks-engine-capture-desktop-document">' . $doc($title) . '</div><div class="data-blocks-engine-capture-mobile-document">' . str_replace(array('id="', '>Shop<'), array('id="m-', '>Shop now<'), $doc($title)) . '</div>'
        : $doc($title);
    return array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home'), 'about.html' => $page('About'), 'shop.html' => $page('Shop')));
};
foreach (array('single document' => false, 'split capture' => true) as $name => $split) {
    $cases['stacked width-capped backdrop: ' . $name] = array(
        'input' => $narrowInput($split),
        'expected' => static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $css = implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => str_contains((string) ($asset['path'] ?? ''), 'shared-chrome-context')), 'content'));
            $assert(!str_contains($css, '{position:static}') && !str_contains($css, '.wp-site-blocks{'), 'A width-capped, z-indexed wrapper keeps its containing-block role: ' . $css);
        },
    );
}

/**
 * The detached-chrome paint-order rule from #2260 (`:where(#root){z-index:1}`)
 * must address the shared header part's root, never a descendant.
 *
 * A hoisted header renders before post-content, so page content that preceded
 * it in the source (a fixed page background) would otherwise paint over it.
 * The rule lifts the part's root. When it instead names the first anchored
 * group inside the part, a Wix header's background layer
 * (`#bgLayers_comp-…`, positioned, painted black as a 1px frame beneath the
 * content) is lifted above its own sibling content and the whole header
 * renders as a black box.
 */

$background = '<div class="page-bg" style="position:fixed;inset:0;background:#eee"></div>';
$layers = '<div id="bgLayers_strip" class="layers" style="position:absolute;inset:0;background:#000"></div>';
$content = '<div class="content" style="position:relative;margin:1px;background:#ffd">' . $links . '</div>';

$paintInput = static function (string $header, bool $preceded) use ($background): array {
    $document = static function (string $title) use ($header, $preceded, $background): string {
        $main = '<main><h1>' . $title . '</h1></main>';
        $before = $preceded ? $background : '';
        return '<div class="data-blocks-engine-capture-desktop-document"><div class="frame">' . $before . $header . $main . '</div></div>'
            . '<div class="data-blocks-engine-capture-mobile-document"><div class="frame">' . $before . str_replace('>Shop<', '>Shop now<', $header) . $main . '</div></div>';
    };
    return array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $document('Home'),
        'about.html' => $document('About'),
        'shop.html' => $document('Shop'),
    ));
};

$cases['anchored header paints above preceding content'] = array(
    'input' => $paintInput('<header id="site-header" class="site-header" style="position:relative">' . $layers . $content . '</header>', true),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $anchored = $context($result);
        $assert('shared_shell' === ($anchored['parts']['header']['placement']['kind'] ?? null) && !empty($anchored['parts']['header']['ancestor_context']['preceded']), '1a: the fixture hoists a preceded header into a shared part: ' . json_encode($anchored['parts']['header']['placement'] ?? null));
        $assert(str_contains($anchored['css'], ':where(#site-header){z-index:1}'), '1b: the preceded header part root is lifted above earlier page content: ' . $anchored['css']);
        $assert(!str_contains($anchored['css'], 'bgLayers_strip'), '1c: the background layer inside the header is not lifted: ' . $anchored['css']);
    },
);

$cases['unanchored header does not lift a descendant'] = array(
    'input' => $paintInput('<header class="site-header" style="position:relative">' . $layers . $content . '</header>', true),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $unanchored = $context($result);
        $assert('shared_shell' === ($unanchored['parts']['header']['placement']['kind'] ?? null), '2a: the unanchored header still hoists into a shared part.');
        $assert(!str_contains($unanchored['css'], 'bgLayers_strip'), '2b: no descendant is lifted when the part root has no anchor: ' . $unanchored['css']);
        $assert(!str_contains($unanchored['css'], 'z-index'), '2c: no paint-order rule without a root anchor: ' . $unanchored['css']);
    },
);

$cases['unpreceded header needs no paint-order lift'] = array(
    'input' => $paintInput('<header id="site-header" class="site-header" style="position:relative">' . $layers . $content . '</header>', false),
    'expected' => static function (TransformerResult $result, Closure $assert) use ($context): void {
        $first = $context($result);
        $assert(!str_contains($first['css'], 'z-index'), '3: an unpreceded header gets no paint-order rule: ' . $first['css']);
    },
);

// 4. A root that is not a group block (Wix's scroll-state header) still names
// the root, inside each viewport partition, and never the background layer.
$method = new ReflectionMethod(SharedChromeStylesheets::class, 'partRootAnchors');
$variant = static fn(string $class, string $id): string => '<!-- wp:group {"className":"' . $class . '"} -->' . "\n" . '<div class="wp-block-group ' . $class . '">'
    . '<!-- wp:custom/scroll-state {"tagName":"header","anchor":"' . $id . '"} --><header id="' . $id . '">'
    . '<!-- wp:group {"anchor":"bgLayers_' . $id . '"} --><div id="bgLayers_' . $id . '" class="wp-block-group"></div><!-- /wp:group -->'
    . '</header><!-- /wp:custom/scroll-state --></div>' . "\n" . '<!-- /wp:group -->';

foreach (array(
    'partitioned scroll-state roots' => array($variant('data-blocks-engine-capture-desktop-document', 'SITE_HEADER') . "\n" . $variant('data-blocks-engine-capture-mobile-document', 'SITE_HEADER--data-blocks-engine-capture-mobile'), array('SITE_HEADER', 'SITE_HEADER--data-blocks-engine-capture-mobile')),
    'one unpartitioned root' => array('<!-- wp:group {"anchor":"site-top","tagName":"header"} --><header id="site-top" class="wp-block-group"><!-- wp:group {"anchor":"inner"} --><div id="inner" class="wp-block-group"></div><!-- /wp:group --></header><!-- /wp:group -->', array('site-top')),
    'anchored descendant beneath unanchored root' => array('<!-- wp:group {"className":"shell"} --><div class="wp-block-group shell"><!-- wp:group {"anchor":"inner"} --><div id="inner" class="wp-block-group"></div><!-- /wp:group --></div><!-- /wp:group -->', array()),
    'multiple unpartitioned siblings' => array('<!-- wp:group {"anchor":"a"} --><div id="a" class="wp-block-group"></div><!-- /wp:group --><!-- wp:group {"anchor":"b"} --><div id="b" class="wp-block-group"></div><!-- /wp:group -->', array()),
) as $name => [$markup, $expected]) {
    $cases[$name] = array(
        'input' => $markup,
        'actual' => static fn (string $input): array => $method->invoke(null, $input),
        'expected' => $expected,
    );
}

SharedChromeCases::run($cases);
