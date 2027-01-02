<?php
declare(strict_types=1);

require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

$cases = array(
    'filter list and table' => array(
        '<table><tr><th>Product</th></tr><tr><td data-row="1">Pencil</td></tr></table><ul data-filter><li><button type="button" data-key="all">All</button></li></ul>',
        'node.dataset.row; node.dataset.key; document.querySelector("[data-filter] li");',
        4, array('data-row' => '1', 'data-key' => 'all', 'type' => 'button', 'data-filter' => ''), array(),
    ),
    'slideshow and empty status' => array(
        '<div data-slides><img src="cover.png" alt="Cover"><button data-next>Next</button><div data-status aria-live="polite"></div></div>',
        'document.querySelector("[data-slides] [data-next]"); /* data-status */',
        2, array('data-slides' => '', 'data-next' => ''), array('inert_live_region_scaffolding'),
    ),
    'icon-only controls in source order' => array(
        '<style>.arrow{width:32px;height:32px}.arrow i{display:block;width:10px;height:10px;background:red}</style><div><button class="arrow" aria-label="Previous" data-direction="prev"><i></i></button><button class="arrow" aria-label="Next" data-direction="next"><i></i></button></div>',
        'document.querySelectorAll("[data-direction]");',
        2, array('aria-label' => 'Previous', 'data-direction' => 'prev'), array(),
    ),
    'empty and repeated text in source order' => array(
        '<section><p data-count="first"></p><p data-count="second"></p><p data-count="third">Same</p><p data-count="fourth">Same</p></section>',
        'node.dataset.count;',
        4, array('data-count' => 'first'), array(),
    ),
    'retained and flattened inline formats' => array(
        '<p>Count <span data-empty></span> <span class="counter" data-counter>04</span> <b data-bold>02</b> <strong data-strong>02</strong> <em data-em>02</em></p><button data-buy>Buy <span data-count>01</span> now</button>',
        'document.querySelector("[data-empty], [data-counter], [data-bold], [data-strong], [data-em], [data-buy], [data-count]");',
        7, array('data-empty' => '', 'data-counter' => '', 'data-bold' => '', 'data-strong' => '', 'data-em' => '', 'data-buy' => '', 'data-count' => ''), array(),
    ),
    'closed and hidden content versus inert templates' => array(
        '<p>Before</p><template data-template><strong data-copy>A</strong></template><dialog id="panel" data-dialog><h2 id="title">Details</h2><p data-body hidden>More information</p><button id="close">Dismiss</button><img id="photo" alt=""></dialog><p>After</p>',
        'document.querySelector("[data-template], [data-copy], [data-dialog], #title, [data-body], #close, #photo");',
        5, array('data-dialog' => '', 'data-body' => '', 'hidden' => ''), array('template', 'template'),
    ),
    'dialog links and retained form fields' => array(
        '<dialog id="panel"><a class="teaser" href="/story/">Read the story</a><label>Find <input id="query" type="search" placeholder="Find"></label><form><label>Room <select id="room"></select></label><label>Day <input id="day" type="date" required></label><output id="estimate" aria-live="polite"></output><button>Go</button></form></dialog>',
        'document.querySelector("#panel, .teaser, #query, #room, #day, #estimate");',
        6, array('type' => 'search', 'aria-live' => 'polite'), array(),
    ),
    'script-owned boxes' => array(
        '<style>.swatch{width:120px}.slot{display:grid;grid-template-columns:repeat(2,1fr)} [data-items]>li{color:red}</style><p>Before</p><img id="swatch" class="swatch" alt=""><div class="slot" id="grid"></div><section data-box></section><ul data-items></ul><p data-copy></p><span id="badge"></span><div class="unrelated"><img alt=""></div><div id="comment"></div><dialog id="panel"><h2>Details</h2><img alt=""></dialog><p>After</p>',
        'const panel = document.getElementById("panel"); panel.querySelector("img"); document.querySelectorAll("#swatch, #grid, [data-box], [data-items], [data-copy], #badge, .unrelated img"); // document.querySelector("#comment");',
        10, array('data-box' => '', 'data-items' => '', 'data-copy' => ''), array('no_retained_element'),
    ),
    'addressed live regions' => array(
        '<style>.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}</style><div id="answer" role="status" aria-atomic="true"></div><h3 id="month" aria-live="polite"></h3><p id="message" aria-live="assertive"></p><p>Photo <span id="position" aria-live="polite"></span></p><div class="sr" id="announcement" aria-live="polite"></div><div id="unused" aria-live="polite"></div>',
        'document.querySelectorAll("#answer,#month,#message,#position,#announcement"); /* unused */',
        5, array('role' => 'status', 'aria-atomic' => 'true', 'aria-live' => 'polite'), array('inert_live_region_scaffolding'),
    ),
    'named inline values with text' => array(
        '<style>.price{color:#a20}</style><p>Flowers: <span data-total-n>03</span>, price: <span class="price" data-total-p>03</span>, <strong class="total">03</strong>, and <span>03</span>.</p><div class="bill" aria-live="polite">Total <strong></strong></div>',
        'document.querySelectorAll("[data-total-n],[data-total-p],.total,.bill strong");',
        5, array('data-total-n' => '', 'data-total-p' => '', 'aria-live' => 'polite'), array(),
    ),
    'standalone field slots' => array(
        '<p>Before</p><input id="entry" type="search"><select id="choices"></select><textarea id="message"></textarea><output id="total"></output><output id="unsupported"><b>None</b></output><p>After</p>',
        'document.querySelectorAll("#entry,#choices,#message,#total,#unsupported");',
        4, array('type' => 'search'), array('unsupported_field'),
    ),
    'drawing geometry' => array(
        '<svg id="drawing" style="display:block" viewBox="0 0 800 900" preserveAspectRatio="xMinYMin meet" width="80" height="90"><path d="M1 1 L9 9" stroke="black"/></svg>',
        'document.getElementById("drawing");',
        1, array(), array(),
    ),
    'card button and folded frame' => array(
        '<article data-card><p>Read the card.</p><div data-frame><button data-buy>Buy now</button></div></article>',
        'document.querySelector("[data-card] [data-frame] [data-buy]");',
        3, array('data-card' => '', 'data-frame' => '', 'data-buy' => ''), array(),
    ),
    'inline stepper' => array(
        '<p>Step <a class="stepper" href="/next/">Forward</a> to continue.</p>',
        'document.querySelector(".stepper");',
        1, array(), array(),
    ),
    'header part and replaced menu button' => array(
        '<header data-head><nav id="menu"><a href="/">Home</a><a href="/about/">About</a></nav><button id="menu-toggle" aria-controls="menu" aria-expanded="false">Menu</button></header><main><p>Welcome</p></main>',
        'const toggle = document.querySelector("[data-head] #menu-toggle"); const menu = document.querySelector("#menu"); toggle.addEventListener("click", () => { menu.classList.toggle("open"); toggle.setAttribute("aria-expanded", "true"); }); document.querySelector("[data-head]");',
        2, array('data-head' => ''), array('superseded_navigation_toggle'),
    ),
);
$artifacts = static function (array $plan): array {
    $units = array();
    foreach (array('pages', 'templates', 'template_parts', 'synced_patterns', 'menus') as $group) {
        foreach ($plan[$group] ?? array() as $document) $units[] = $document['canonical_block_markup'] ?? $document['block_markup'] ?? '';
    }
    return $units;
};
$stripHooks = static function (string $markup): string {
    foreach (array_reverse((new BlockMarkupIndex($markup))->tokens()) as $token) {
        if ($token['closing'] || !str_contains($token['attributes'], 'be-hook-')) continue;
        $attrs = json_decode($token['attributes'], true, 512, JSON_THROW_ON_ERROR);
        $attrs['className'] = trim(preg_replace('/\s*\bbe-hook-[0-9a-f]{16}(?:-x)*\b/', '', $attrs['className']) ?? '');
        if ('' === $attrs['className']) unset($attrs['className']);
        $comment = '<!-- wp:' . $token['name'] . ($attrs ? ' ' . BlockAttributes::encode($attrs) : '') . ($token['self_closing'] ? ' /-->' : ' -->');
        $markup = substr_replace($markup, $comment, $token['offset'], strlen($token['token']));
    }
    $markup = preg_replace('/\s*\bbe-hook-[0-9a-f]{16}(?:-x)*\b/', '', $markup) ?? $markup;
    return str_replace(' class=""', '', $markup);
};

foreach ($cases as $label => [$html, $script, $count, $attributes, $reasons]) {
    $input = array('files' => array('index.html' => $html));
    $base = $compiler->compile($input)->toArray();
    $result = $compiler->compile($input, array('script_hooks' => $script . ' /* EVIDENCE_ONLY_SENTINEL */'))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    $report = $plan['script_hooks']['index.html'] ?? array();
    $hooks = $report['hooks'] ?? array();
    $assert('blocks-engine/script-hooks/v1' === ($report['schema'] ?? null) && $count === count($hooks), "$label: placed hook count", json_encode($report));
    $assert($reasons === array_column($report['unplaced'] ?? array(), 'reason'), "$label: unplaced elements give reasons", json_encode($report));
    $emitted = $artifacts($plan);
    $markup = implode("\n", $emitted);
    $classes = array();
    foreach (HtmlTagScanner::scan($markup, '*') as $tag) {
        array_push($classes, ...preg_split('/\s+/', HtmlTagScanner::attribute($tag['tag'], 'class')));
    }
    $actual = array();
    foreach ($hooks as $class => $record) {
        $occurrences = count(array_keys($classes, $class, true));
        if (0 === $occurrences) $occurrences = substr_count($markup, ' ' . $class . '"'); // Dynamic navigation host.
        $assert(1 === $occurrences, "$label: each class has one carrier", $class);
        $actual += $record['attributes'];
    }
    $assert($attributes === array_replace($attributes, $actual) && !array_diff_assoc($attributes, $actual), "$label: source attributes survive", json_encode($actual));
    $undecorated = array_map($stripHooks, $emitted);
    if ('retained and flattened inline formats' === $label) {
        $undecorated = str_replace(
            array('<span data-empty></span>', '<span class="counter" data-counter>04</span>'),
            array('', '<mark class="counter" data-counter="" style="background-color:transparent;color:inherit" role="none">04</mark>'),
            $undecorated
        );
    } elseif ('closed and hidden content versus inert templates' === $label) {
        $undecorated = preg_replace('~<!-- wp:image [^>]+ -->\s*<figure id="photo"[^>]*><img alt=""\s*/></figure>\s*<!-- /wp:image -->~', '', $undecorated);
    } elseif ('dialog links and retained form fields' === $label) {
        $undecorated = preg_replace('~<!-- wp:custom/authored-input \{"type":"search","id":"query"[^>]+ -->.*?<!-- /wp:custom/authored-input -->~s', '<!-- wp:paragraph {"className":"blocks-engine-synthetic-paragraph"} --><p class="blocks-engine-synthetic-paragraph">Find: Find</p><!-- /wp:paragraph -->', $undecorated);
    }
    $baseUnits = $artifacts($base['source_reports']['wordpress_site_plan']);
    $assert(!isset($base['source_reports']['wordpress_site_plan']['script_hooks']), "$label: hooks are opt-in");
    if ('script-owned boxes' === $label) {
        $without = implode("\n", $baseUnits);
        foreach (array('section', 'ul', 'span') as $tag) {
            $assert(!str_contains($without, '<' . $tag) && str_contains($markup, '<' . $tag), "new empty $tag carrier");
        }
        $assert(!str_contains($without, 'id="swatch"') && str_contains($markup, 'style="width:120px;height:auto"'), 'source image sizing survives without src');
        $assert(3 === substr_count($markup, '<img '), 'all three selector-matched image slots survive');
        $assert(in_array('comment', array_column($report['unplaced'], 'id'), true), 'mentions in comments do not retain empty nodes');
    } elseif ('addressed live regions' === $label || 'named inline values with text' === $label) {
        $without = implode("\n", $baseUnits);
        foreach ($hooks as $class => $row) {
            if ('named inline values with text' === $label && 'div' === $row['tag']) continue;
            $tag = $row['tag'];
            $assert((bool) preg_match('~<' . $tag . '\\b[^>]*\\b' . $class . '\\b[^>]*>~', $markup), 'hook points to its own tag', $class);
        }
        if ('addressed live regions' === $label) {
            $assert(!str_contains($without, 'id="month"') && str_contains($markup, '<h3 id="month"'), 'empty month becomes a heading only with the option');
            $assert(str_contains($markup, '"blocksEngineRuntimeAttributes":{"role":"status","aria-atomic":"true"}'), 'native group exposes live semantics through render metadata');
            $assert(!str_contains($markup, 'id="unused"') && (bool) preg_match('~<div id="announcement"[^>]*\\bsr\\b~', $markup), 'unaddressed live region stays omitted and the hidden one keeps its class');
            $assert((bool) preg_match('~<p[^>]*>Photo <span[^>]*aria-live="polite"[^>]*></span></p>~', $markup), 'inline status stays in the paragraph with its ARIA attribute');
        } else {
            $assert(str_contains($without, '<strong><mark class="total"') && (bool) preg_match('~<mark[^>]*data-total-p~', $without), 'without hooks, authored formats use their usual mark carriers');
            $assert(str_contains($markup, '<span data-total-n') && (bool) preg_match('~<span(?=[^>]*data-total-p)(?=[^>]*class="[^"]*\bprice\b[^"]*\bbe-hook-)[^>]*>03</span>~', $markup), 'named spans keep their inline tags, classes and text');
            $assert(str_contains($markup, 'and <span>03</span>.'), 'unnamed inline with identical text is unchanged');
            $assert((bool) preg_match('~<strong class="total be-hook-[^" ]+">03</strong>~', $markup), 'named strong retains its class and text');
            $assert((bool) preg_match('~Total\s*<strong[^>]*be-hook-[^" ]+"[^>]*></strong></p>~', $markup), 'live value stays next to its label in its paragraph');
        }
        $assert(!str_contains($markup, 'data-blocks-engine-script-hook-inline'), 'internal slot marker is not published');
    } elseif ('standalone field slots' === $label) {
        $without = implode("\n", $baseUnits);
        $assert(!str_contains($without, '<select') && str_contains($markup, '<select id="choices"'), 'empty select reuses the authored select block');
        foreach ($hooks as $class => $row) {
            $assert((bool) preg_match('~<' . $row['tag'] . '\b[^>]*\bid="' . $row['id'] . '"[^>]*' . $class . '~', $markup), 'hook is on its own field', $row['id']);
        }
    } else {
        $assert($baseUnits === $undecorated, "$label: other block bytes are unchanged", implode("\n", $baseUnits) . "\n---\n" . implode("\n", $undecorated));
    }
    if ('header part and replaced menu button' === $label) {
        foreach (array($markup, implode("\n", $baseUnits)) as $menuMarkup) {
            $assert(str_contains($menuMarkup, 'blocks-engine-native-responsive-navigation') && str_contains($menuMarkup, '"overlayMenu":"mobile"'), 'the phone toggle is replaced by native responsive navigation in both compiles');
        }
    }
    if ('drawing geometry' === $label) {
        $assert(str_contains($markup, '<!-- wp:image ') && !str_contains($markup, '<svg'), 'the drawing stays a picture');
        $assert(array('viewBox' => '0 0 800 900', 'preserveAspectRatio' => 'xMinYMin meet', 'width' => '80', 'height' => '90') === reset($hooks)['svg'], 'hook row exposes original SVG geometry');
    }
    $assert(!str_contains(json_encode($result), 'EVIDENCE_ONLY_SENTINEL'), "$label: script text was not emitted");
    if ('closed and hidden content versus inert templates' === $label) {
        $assert(array('panel', 'title', '', 'close', 'photo') === array_column($hooks, 'id'), 'only retained dialog content is placed');
        $assert((bool) preg_match('~<figure id="photo"[^>]*\bbe-hook-[a-f0-9]+"><img alt=""\s*/></figure>~', $markup), 'empty photo saves as a native image with no URL or fallback text');
        $shell = array_key_first($hooks);
        $assert(str_contains($markup, '<div id="panel" class="wp-block-group ' . $shell . '"'), 'the dialog hook is on its native Group shell');
    }
    if ('dialog links and retained form fields' === $label) {
        $assert(in_array('query', array_column($hooks, 'id'), true), 'search hook is placed on a native input');
        $carriers = array();
        foreach (HtmlTagScanner::scan($markup, '*') as $tag) {
            foreach (preg_split('/\s+/', HtmlTagScanner::attribute($tag['tag'], 'class')) as $class) {
                if (isset($hooks[$class])) $carriers[$class] = $tag['tag'];
            }
        }
        foreach ($hooks as $class => $record) {
            if ('dialog' === $record['tag']) continue;
            $carrier = $carriers[$class] ?? '';
            $assert(str_starts_with($carrier, '<' . $record['tag'] . ' '), 'hook goes on the retained link or raw field itself', $carrier);
            $assert($record['id'] === HtmlTagScanner::attribute($carrier, 'id'), 'carrier retains the field identity', $carrier);
        }
    }
    if ('empty and repeated text in source order' === $label) {
        preg_match_all('/<p class="[^"]*(be-hook-[a-f0-9]{16}(?:-x)*)[^\"]*">/', $markup, $carriers);
        $values = array_map(static fn(string $class): string => $hooks[$class]['attributes']['data-count'] ?? '', $carriers[1]);
        $assert(array('first', 'second', 'third', 'fourth') === $values, 'repeated text carriers pair with their source in order');
    }
    if ('icon-only controls in source order' === $label) {
        $assert(array('prev', 'next') === array_column(array_column($hooks, 'attributes'), 'data-direction'), 'icon-only source values stay in order');
        $groups = array_values(array_filter((new BlockMarkupIndex($markup))->tokens(), static fn(array $token): bool => 'group' === $token['name'] && str_contains($token['attributes'], 'be-hook-')));
        foreach (array_keys($hooks) as $index => $class) {
            $attrs = json_decode($groups[$index]['attributes'] ?? '{}', true);
            $assert(str_contains($attrs['className'] ?? '', $class) && array('prev', 'next')[$index] === ($attrs['metadata']['blocksEngineControlBox']['data-direction'] ?? null), 'hook is on its own control group');
        }
        $assert(in_array(array('hook' => 'render_block_core/group', 'feature' => 'script_hooks'), $plan['theme']['bootstrap_units'], true), 'published control restores its hook class after restoring authored attributes');
    }
}

$compilePlan = static fn(array $files, array $options = array()): array => $compiler->compile(array('files' => $files), $options)->toArray()['source_reports']['wordpress_site_plan'];
$publishedCss = static fn(array $plan): string => implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
$html = '<link rel="stylesheet" href="site.css"><header><nav><a href="/">Home</a><div class="filters"><a href="/offers/">Hidden offers</a></div></nav></header><main><p>Welcome</p></main>';
$stateRule = '.enhanced .filters{display:flex}';
$unrelatedRule = '.missing{color:red}';
$files = array('index.html' => $html, 'site.css' => '.filters{display:none}' . $stateRule . $unrelatedRule);
$script = 'const state = flag ? "enhanced" : "collapsed"; document.body.classList.add(state); /* STYLE_EVIDENCE_SENTINEL */';
$base = $compilePlan($files);
$hooks = $compilePlan($files, array('script_hooks' => $script));
$scriptFiles = array_replace($files, array('index.html' => $html . '<script src="state.js"></script>', 'state.js' => $script));
$asset = $compilePlan($scriptFiles);
$assert(!str_contains($publishedCss($base), $stateRule) && !str_contains(implode("\n", $artifacts($base)), 'Hidden offers'), 'without hooks, unreachable state and hidden navigation content are omitted');
$assert(str_contains($publishedCss($asset), $stateRule) && str_contains($publishedCss($hooks), $stateRule), 'literal conditional state keeps the same author rule as a script file');
$assert(!str_contains(implode("\n", $artifacts($hooks)), 'Hidden offers'), 'style-only evidence does not change native navigation items');
$assert(!str_contains($publishedCss($hooks), $unrelatedRule) && !str_contains(json_encode($hooks), 'STYLE_EVIDENCE_SENTINEL'), 'literal write evidence does not retain unrelated rules or publish the script');
$computed = $compilePlan($files, array('script_hooks' => 'document.body.classList.add(getState());'));
$assert(str_contains($publishedCss($computed), $unrelatedRule), 'computed class writes keep undecidable rules');

$literalPlan = $compilePlan(array('index.html' => '<main><div class="controls"><p role="status"></p><span title="current">Current</span></div><div id="helper-target"></div><template><i title="example"></i></template><aside><i title="example">Example</i></aside></main><footer>Footer</footer>'), array('script_hooks' => <<<'JS'
const $ = s => document.querySelector(s);
const within = (s, root = document) => root.querySelector(s);
const controls = document.querySelector('.controls');
within('[role=status]', controls).textContent = 'Ready';
$('.controls [role=status]', document).textContent = 'Ready';
$('#helper-target', controls).textContent = 'Loaded';
controls.matches('[class="controls"]');
controls.closest('main');
document.querySelectorAll('i[title="example"]');
document.querySelector('footer, :unsupported()');
JS));
$literalReport = $literalPlan['script_hooks']['index.html'];
$literalRows = array_merge(array_values($literalReport['hooks']), $literalReport['unplaced']);
$assert(in_array('status', array_column(array_column($literalReport['hooks'], 'attributes'), 'role'), true), 'compound role selector finds and retains its empty status slot');
$assert(in_array('helper-target', array_column($literalReport['hooks'], 'id'), true), 'literal helper call with an extra argument finds its target');
$assert(2 === count(array_keys(array_column($literalRows, 'tag'), 'i', true)), 'all matching elements are reported, even inside an inert template');
$assert(!in_array('footer', array_column($literalRows, 'tag'), true), 'an unsupported arm skips the selector list');

$attributePlan = $compilePlan(array('index.html' => '<style>[data-di]{transition:opacity .2s}.on [data-di][aria-hidden]{opacity:1}</style><main><h2 data-di="one">First heading</h2><p data-di="two" aria-hidden="true">A paragraph.</p></main>'), array('script_hooks' => 'document.body.classList.add("on");'));
$attributeHooks = $attributePlan['script_hooks']['index.html']['hooks'];
$assert(array(array('aria-hidden' => 'true')) === array_column($attributeHooks, 'attributes'), 'stylesheet-only rows cover lost attributes even in unmatched states, not already-carried data attributes');
