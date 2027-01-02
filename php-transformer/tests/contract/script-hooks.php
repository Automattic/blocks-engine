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
        'document.querySelector("[data-slides] [data-next], [data-status]");',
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
        6, array('data-counter' => '', 'data-bold' => '', 'data-strong' => '', 'data-em' => '', 'data-buy' => '', 'data-count' => ''), array('flattened_inline_text'),
    ),
    'closed and hidden content versus inert templates' => array(
        '<p>Before</p><template data-template><strong data-copy>A</strong></template><dialog id="panel" data-dialog><h2 id="title">Details</h2><p data-body hidden>More information</p><button id="close">Dismiss</button><img id="photo" alt=""><span id="status" aria-live="polite"></span></dialog><p>After</p>',
        'document.querySelector("[data-template], [data-copy], [data-dialog], #title, [data-body], #close, #photo, #status");',
        4, array('data-dialog' => '', 'data-body' => '', 'hidden' => ''), array('template', 'template', 'no_retained_element', 'inert_live_region_scaffolding'),
    ),
    'dialog links and retained form fields' => array(
        '<dialog id="panel"><a class="teaser" href="/story/">Read the story</a><label>Find <input id="query" type="search" placeholder="Find"></label><form><label>Room <select id="room"></select></label><label>Day <input id="day" type="date" required></label><output id="estimate" aria-live="polite"></output><button>Go</button></form></dialog>',
        'document.querySelector("#panel, .teaser, #query, #room, #day, #estimate");',
        5, array('type' => 'date', 'aria-live' => 'polite'), array('no_retained_element'),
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
        'document.querySelector("[data-head] #menu-toggle, #menu");',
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
    $assert($artifacts($base['source_reports']['wordpress_site_plan']) === array_map($stripHooks, $emitted), "$label: unhooked block bytes are unchanged");
    $assert(!str_contains(json_encode($result), 'EVIDENCE_ONLY_SENTINEL'), "$label: script text was not emitted");
    if ('closed and hidden content versus inert templates' === $label) {
        $assert(array('panel', 'title', '', 'close') === array_column($hooks, 'id'), 'only retained dialog content is placed');
        $shell = array_key_first($hooks);
        $assert(str_contains($markup, '<div id="panel" class="wp-block-group ' . $shell . '"'), 'the dialog hook is on its native Group shell');
    }
    if ('dialog links and retained form fields' === $label) {
        $assert(array('query') === array_column($report['unplaced'], 'id'), 'descriptive text is not a carrier for a search input');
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
