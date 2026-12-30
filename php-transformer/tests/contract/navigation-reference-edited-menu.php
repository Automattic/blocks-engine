<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;

// #10053: two menus share one saved menu, and each reference records its own
// item designs. The owner edits the saved menu. Every item it still has keeps
// its design, and an added item takes the resting design of its siblings.
$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };
$menu = static function (string $class, bool $sized): string {
    $item = static fn (string $href, string $text, int $width, string $sub = ''): string => '<li class="' . $class . '-item"' . ($sized ? ' style="width:' . $width . 'px;height:40px"' : '') . '><a class="link" href="' . $href . '">'
        . ($sized ? '<span class="lbl" id="' . strtolower($text) . '-label">' . $text . '</span>' : '<div class="box"><span>' . $text . '</span></div>') . '</a>' . $sub . '</li>';
    return '<nav class="' . $class . '"><ul class="menu">' . $item('/', 'Home', 75) . $item('/about/', 'About', 85)
        . $item('/services/', 'Services', 134, '<ul class="sub"><li class="' . $class . '-sub"><a href="/team/">Team</a></li><li class="' . $class . '-sub"><a href="/work/">Work</a></li></ul>')
        . $item('/contact/', 'Contact', 95) . '</ul></nav>';
};
$page = static fn (string $title, string $main): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>'
    . '.menu{display:flex;margin:0;padding:0;list-style:none}.sub{display:none}li:hover>.sub{display:block}.site .lbl{color:#fff}.page .box{width:100px;height:50px}</style></head><body><header>'
    . $menu('site', true) . '</header><main>' . $main . '</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', '<p>Home body.</p>'),
    'about/index.html' => $page('About', $menu('page', false) . '<p>About body.</p>'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$menus = array_values(array_filter($plan['menus'], static fn (array $menu): bool => is_string($menu['token'] ?? null)));
$assert(1 === count($menus), 'Both menus reference one navigation entity.');
$recorded = array();
foreach (array_merge($plan['template_parts'], $plan['pages']) as $document) {
    preg_match_all('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/-->/s', (string) $document['canonical_block_markup'], $references);
    foreach ($references[1] as $json) {
        $attrs = json_decode($json, true);
        $recorded[str_contains($attrs['className'] ?? '', 'site') ? 'site' : 'page'] = $attrs['metadata']['blocksEngineNavigationItems'] ?? null;
    }
}
$assert(array('page', 'site') === (static function (array $keys): array { sort($keys); return $keys; })(array_keys($recorded)) && array() !== array_filter($recorded), 'At least one reference records its own designs.');

function add_filter(string $hook, callable $callback): void { $GLOBALS['edited_filters'][$hook] = $callback; }
function apply_filters(string $hook, $value) { return $value; }
function wp_strip_all_tags(string $value): string { return strip_tags($value); }
function home_url(string $path = ''): string { return 'https://site.example' . $path; }
function is_front_page(): bool { return '/' === $GLOBALS['edited_route']; }
function is_singular(): bool { return ! is_front_page(); }
function get_queried_object_id(): int { return is_front_page() ? 0 : 7; }
function get_post_type($id): string { return 'page'; }
function get_page_uri($id): string { return trim($GLOBALS['edited_route'], '/'); }
class WP_Block_List extends ArrayObject {}
eval(NavigationReferenceItemsRuntime::source());

// The saved menu as a tree of item attributes, which an edit changes.
$tree = static function (array $blocks) use (&$tree): array {
    return array_map(static fn (array $block): array => array('name' => $block['blockName'], 'attrs' => $block['attrs'], 'items' => $tree($block['innerBlocks'])), array_values(array_filter($blocks, static fn (array $block): bool => null !== $block['blockName'])));
};
$saved = $tree((new Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime())->parseBlocks($menus[0]['block_markup']));
$assert(4 === count($saved) && 2 === count($saved[2]['items']), 'The saved menu holds four items and a submenu of two.');
$render = static function (array $items, string $reference, string $route = '/elsewhere/') use (&$recorded): array {
    $GLOBALS['edited_route'] = $route;
    $flat = array();
    $build = static function (array $items) use (&$build, &$flat): array {
        return array_map(static function (array $item) use (&$build, &$flat): object {
            $block = (object) array('name' => $item['name'], 'parsed_block' => array('attrs' => $item['attrs']), 'inner_blocks' => array());
            $flat[] = $block;
            $block->inner_blocks = $build($item['items']);
            return $block;
        }, $items);
    };
    $metadata = null === $recorded[$reference] ? array() : array('blocksEngineNavigationItems' => $recorded[$reference]);
    ($GLOBALS['edited_filters']['render_block_data'])(array('blockName' => 'core/navigation', 'attrs' => array('metadata' => $metadata)));
    ($GLOBALS['edited_filters']['block_core_navigation_render_inner_blocks'])(new WP_Block_List($build($items)));
    ($GLOBALS['edited_filters']['render_block_core/navigation'])('');
    $result = array();
    foreach ($flat as $block) {
        $attrs = $block->parsed_block['attrs'];
        $anchor = $attrs['metadata']['blocksEngineNavigationAnchor'] ?? array();
        $result[trim(strip_tags($attrs['label']))] = array(
            'class' => $attrs['className'] ?? '', 'label' => $attrs['label'], 'boxes' => array_column($anchor['boxes'] ?? array(), 'className'),
            'width' => preg_match('/(?:^|;)\s*width\s*:\s*([^;]+)/', $anchor['itemStyle'] ?? '', $width) ? trim($width[1]) : '',
        );
    }
    return $result;
};
$link = static fn (string $label, string $url, array $attrs = array()): array => array('name' => 'core/navigation-link', 'attrs' => array('label' => $label, 'url' => $url, 'kind' => 'custom') + $attrs, 'items' => array());
$without = static function (array $items, callable $change) use (&$without): array {
    return array_map(static fn (array $item): array => array('attrs' => $change($item['attrs']), 'items' => $without($item['items'], $change)) + $item, $items);
};
$unwrapped = static fn (string $label): string => (string) preg_replace('/\sid="[^"]*"|>[^<]+</', '', $label);

foreach (array('site', 'page') as $reference) {
    $before = $render($saved, $reference);
    $assert('site' !== $reference || array('75px', '85px', '95px') === array_column(array_intersect_key($before, array_flip(array('Home', 'About', 'Contact'))), 'width'), 'Unedited items keep their own widths.');

    // Add a top-level link and a submenu link.
    $edited = $saved;
    $edited[] = $link('Offers', '/offers/');
    $edited[2]['items'][] = $link('Press', '/press/');
    $after = $render($edited, $reference);
    $assert($before === array_diff_key($after, array('Offers' => true, 'Press' => true)), "{$reference}: adding links changes no other item.");
    $assert($before['Contact']['class'] === $after['Offers']['class'] && $before['Contact']['boxes'] === $after['Offers']['boxes'], "{$reference}: an added link takes its sibling's resting design.");
    $assert($unwrapped($before['Contact']['label']) === $unwrapped($after['Offers']['label']) && ! str_contains($after['Offers']['label'], ' id='), "{$reference}: an added link takes its sibling's label markup without its id.");
    $assert('site' !== $reference || 'auto !important' === $after['Offers']['width'], "{$reference}: an added link does not take its sibling's fixed width.");
    $assert($before['Work']['class'] === $after['Press']['class'] && $after['Press']['class'] !== $after['Offers']['class'], "{$reference}: an added submenu link takes the submenu's design.");

    // On its own page the added link is current as its sibling is on its own.
    $served = $render($edited, $reference, '/offers/');
    $assert($render($saved, $reference, '/contact/')['Contact']['class'] === $served['Offers']['class'], "{$reference}: an added link takes its sibling's current classes on its own page.");
    $assert($before === array_diff_key($served, array('Offers' => true, 'Press' => true)), "{$reference}: every other item rests on the added page.");
    $edited[4] = $link('Offers', 'https://site.example/offers/', array('id' => 7));
    $edited[4]['attrs']['kind'] = 'post-type';
    $assert($served === $render($edited, $reference, '/offers/'), "{$reference}: a link the editor adds by page ID is current on its page.");

    // Remove, swap, rename and duplicate.
    $edited = $saved;
    unset($edited[1]);
    $assert(array_diff_key($before, array('About' => true)) === $render(array_values($edited), $reference), "{$reference}: removing a link changes no other item.");
    $after = $render(array($saved[1], $saved[0], $saved[2], $saved[3]), $reference);
    ksort($after);
    $sorted = $before;
    ksort($sorted);
    $assert($sorted === $after, "{$reference}: swapped links keep their own designs.");
    $edited = $saved;
    $edited[1]['attrs']['label'] = 'Our story';
    $after = $render($edited, $reference);
    $assert($before['About']['class'] === $after['Our story']['class'] && $unwrapped($before['About']['label']) === $unwrapped($after['Our story']['label']), "{$reference}: a renamed link keeps its design around the new text.");
    $assert(array_diff_key($before, array('About' => true)) === array_diff_key($after, array('Our story' => true)), "{$reference}: renaming a link changes no other item.");
    $edited = $saved;
    $edited[] = $saved[1];
    $edited[4]['attrs']['label'] = 'Copy';
    $after = $render($edited, $reference);
    $assert($before === array_diff_key($after, array('Copy' => true)) && $before['Contact']['class'] === $after['Copy']['class'], "{$reference}: a duplicated link is an added link.");

    // A menu saved without places keeps its designs while unedited, and takes
    // resting ones once edited.
    $old = $without($saved, static function (array $attrs): array { unset($attrs['metadata']['blocksEngineNavigationItem']); return $attrs; });
    $assert($before === $render($old, $reference), "{$reference}: an unedited menu without places renders as recorded.");
    if (null === $recorded[$reference]) continue;
    $old[] = $link('Offers', '/offers/');
    $after = $render($old, $reference);
    $assert($before === array_diff_key($after, array('Offers' => true)) && $before['Contact']['class'] === $after['Offers']['class'], "{$reference}: an edited menu without places keeps the designs its recorded labels name.");
    if ('page' === $reference) continue; // Shares no class with the saved items, so none is close.
    // Without recorded labels either, items take the closest resting design.
    $labelled = $recorded[$reference];
    foreach ($recorded[$reference] as $position => $item) unset($recorded[$reference][$position]['label']);
    $recorded[$reference][0]['className'] = 'captured-current ' . $recorded[$reference][0]['className'];
    $recorded[$reference][0]['current'] = true;
    foreach ($render($old, $reference) as $label => $item) {
        $assert(str_contains($item['class'], $reference . (in_array($label, array('Team', 'Work'), true) ? '-sub' : '-item')), "{$reference}: {$label} takes the design of its level.");
        $assert(! str_contains($item['class'], 'captured-current'), "{$reference}: {$label} does not take a design captured as current.");
    }
    $recorded[$reference] = $labelled;
}

echo "Navigation reference edited menu contract passed.\n";
