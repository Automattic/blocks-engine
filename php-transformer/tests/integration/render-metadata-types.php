<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// Also runnable with wp eval-file in an existing WordPress installation.
if (!function_exists('render_block')) {
    $testsDir = getenv('WP_TESTS_DIR');
    if (!is_string($testsDir) || !is_file($testsDir . '/includes/bootstrap.php')) {
        echo "Render metadata WordPress integration skipped: WP_TESTS_DIR is unavailable.\n";
        exit(0);
    }
    require $testsDir . '/includes/bootstrap.php';
}

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NativeSelectRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NativeTextareaRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationAnchorRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$block = static fn (string $name, array $attrs, array $content = array(), array $children = array()): array => array(
    'blockName' => 'core/' . $name, 'attrs' => $attrs, 'innerContent' => $content,
    'innerHTML' => implode('', $content), 'innerBlocks' => $children,
);
$values = array('text', 1, true, null, array('entry'), array('field' => 'value'));

// A valid reference can replay classes or omit a matching item; malformed
// presentation must leave the whole menu using its own items and attributes.
eval(NavigationReferenceItemsRuntime::source());
$item = $block('navigation-link', array('label' => 'About', 'url' => '/about/', 'kind' => 'custom', 'className' => 'entity-item'));
$nav = static fn (array $items, array $metadata = array()): array => $block('navigation', array('metadata' => $metadata, 'overlayMenu' => 'never'), array_fill(0, count($items), null), $items);
$reference = static fn ($presentation): array => array('blocksEngineNavigationItems' => $presentation);
$omit = array('omit' => true, 'label' => 'About', 'omitUrl' => '/about/');
$override = array('className' => 'reference-item');
$items = array($item, $item);
$renderMenu = static function (array $block): string {
    $html = render_block($block);
    return substr($html, (int) strpos($html, '<ul'));
};
$entity = $renderMenu($nav($items));
$assert(str_contains($entity, 'entity-item'), 'Navigation renders its inline items');
$valid = render_block($nav($items, $reference(array($omit, $override))));
$assert(1 === substr_count($valid, 'reference-item') && !str_contains($valid, 'entity-item'), 'Valid references still omit and replay items');
foreach (array_merge($values, array(
    array('first' => $override, 'second' => $omit), array(1, 'text'), array($override, false), array($override),
    array($override, array_replace($omit, array('omitUrl' => array('nested')))),
    array($omit, array('blocksEngineNavigationAnchor' => array('boxes' => array(array('tag' => 'span', 'marker' => array()))))),
)) as $presentation) {
    $assert($entity === $renderMenu($nav($items, $reference($presentation))), 'Malformed reference keeps the entity presentation');
}
foreach (array('text', 1, true, null) as $value) {
    $changed = $item;
    $changed['attrs']['metadata'] = $value;
    $items = array($item, $changed);
    $assert($renderMenu($nav($items)) === $renderMenu($nav($items, $reference(array($omit, $override)))), 'Invalid item metadata prevents reference replay');
}

$area = $block('preformatted', array('metadata' => array('blocksEngineTextarea' => array('dataAttributes' => array('data-note' => 'recorded')))), array('<pre>Notes</pre>'));
$option = $block('list-item', array('metadata' => array('blocksEngineSelectOption' => array('value' => 'plan'))), array('<li>Plan</li>'));
$list = $block('list', array('metadata' => array('blocksEngineSelect' => array())), array('<ul>', null, '</ul>'), array($option));
$documents = array(array('block_markup' => serialize_block($area) . serialize_block($list)));
$coreArea = render_block($area);
$coreList = render_block($list);
$coreAreaExcerpt = excerpt_remove_blocks(serialize_block($area));
$coreListExcerpt = excerpt_remove_blocks(serialize_block($list));
eval(RenderMetadataPolicy::source() . NativeTextareaRuntime::source($documents) . NativeSelectRuntime::source($documents));
$assert('<textarea data-note="recorded">Notes</textarea>' === render_block($area), 'Recorded textarea renders natively');
$assert('<select><option value="plan">Plan</option></select>' === render_block($list), 'Recorded select renders natively');
foreach ($values as $value) {
    $editedArea = $area;
    $editedArea['attrs']['metadata']['blocksEngineTextarea']['dataAttributes'] = is_array($value) ? array('data-note' => $value) : $value;
    $editedList = $list;
    $editedList['innerBlocks'][0]['attrs']['metadata']['blocksEngineSelectOption'] = $value;
    $assert($coreArea === render_block($editedArea), 'Textarea preserves Core output for unrecorded metadata');
    $assert($coreAreaExcerpt === excerpt_remove_blocks(serialize_block($editedArea)), 'Unrecorded textarea metadata preserves Core excerpt output');
    $assert($coreList === render_block($editedList), 'Select preserves Core output for unrecorded option metadata');
    $assert($coreListExcerpt === excerpt_remove_blocks(serialize_block($editedList)), 'Unrecorded select metadata preserves Core excerpt output');
}

// Publish a real compiled bootstrap rather than simulating the class matcher.
$source = '<style>.track{display:flex;gap:16px}.box{border:1px solid red}.track-link{color:#fff}</style>'
    . '<header><nav><div class="track">'
    . '<div class="track-item" style="padding:2px 4px"><span class="box" style="border:1px solid red"><a class="track-link" href="/"><span>Home</span></a></span></div>'
    . '<div class="track-item" style="padding:2px 4px"><span class="box" style="border:1px solid red"><a class="track-link" href="/about/"><span>About</span></a></span></div>'
    . '</div></nav></header><main><p>Text</p></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray()['source_reports']['wordpress_site_plan'];
$published = ClassPublisher::publish($plan, 'metadata-test');
$php = array_column($published['writes'], 'payload', 'target_path')['functions.php']['data'];
$marker = null;
foreach ($published[ClassPublisher::MAP_KEY] ?? array() as $engine => $class) {
    if (str_starts_with($engine, 'blocks-engine-navigation-box-')) {
        $marker = $class;
        break;
    }
}
$assert(is_string($marker) && str_contains($php, "_matches_engine_class( '/^blocks-engine-navigation-box-"), 'The published bootstrap recognizes the mapped box marker');

foreach (array('internal' => array(NavigationAnchorRuntime::source(), 'blocks-engine-navigation-box-0123456789ab-1'), 'published' => array(substr($php, 5), $marker)) as $mode => [$runtime, $boxMarker]) {
    $hooks = array('render_block_core/navigation-link', 'render_block_core/navigation-submenu');
    foreach ($hooks as $hook) remove_all_filters($hook);
    eval($runtime);
    foreach (array('navigation-link', 'navigation-submenu') as $name) {
        $base = array('boxes' => array(array('tag' => 'span', 'marker' => $boxMarker)), 'siblings' => array(array('tag' => 'span')));
        $render = static fn (array $presentation): string => render_block($block($name, $item['attrs'] + array('metadata' => array('blocksEngineNavigationAnchor' => $presentation))));
        $assert(str_contains($render($base), '<span class="' . $boxMarker . '">'), $mode . ' renders a valid box marker');
        foreach (array(array('entry'), array('field' => 'value'), 1, true, null) as $value) {
            foreach (array('boxes' => array('marker', 'className'), 'siblings' => array('className', 'style')) as $group => $fields) {
                foreach ($fields as $field) {
                    $changed = $base;
                    $changed[$group][0][$field] = $value;
                    $expected = 'marker' === $field ? $render(array()) : $render($base);
                    $assert($expected === $render($changed), $mode . ' ' . $name . ' ignores malformed ' . $field);
                }
            }
        }
    }
}
echo "Render metadata WordPress integration passed\n";
