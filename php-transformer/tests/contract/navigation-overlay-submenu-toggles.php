<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationOverlaySubmenuRuntime;

const OVERLAY_TOGGLES = 'blocks-engine-navigation-overlay-submenu-toggles';
const OVERLAY_ONLY_ICON = 'blocks-engine-navigation-overlay-only-submenu-icon';

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// A phone menu whose submenus stay closed behind a button beside each parent
// link. Above the boundary the buttons are gone and hovering opens a submenu.
$item = static fn (string $label, string $toggle, string $children, string $state = ''): string => '<li class="parent' . $state . '"><a href="/' . strtolower($label) . '/">' . $label . '</a>'
    . $toggle . '<ul class="sub">' . $children . '</ul></li>';
$link = static fn (string $label): string => '<li><a href="/' . strtolower($label) . '/">' . $label . '</a></li>';
$toggle = '<button class="submenu-toggle"><span class="arrow"></span><span class="reader">Expand submenu</span></button>';
$base = 'ul{list-style:none;margin:0;padding:0}.menu li{position:relative}.menu a{display:block;padding:10px;color:#fff}'
    . '.reader{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}'
    . '.submenu-toggle{display:block;position:absolute;inset-inline-end:12px;top:12px;width:28px;height:30px;border-radius:50px;background:#615d69}'
    . '.arrow{display:inline-block;padding:3px;border:solid #fafafa;border-width:0 2px 2px 0}'
    . '.sub{display:none}.sub.active{display:block}'
    . '@media(max-width:991px){.panel{position:fixed;top:80px;right:0;width:0;visibility:hidden;opacity:0;background:#292930}.panel.active{width:100%;visibility:visible;opacity:1}}'
    . '@media(min-width:992px){.burger,.submenu-toggle{display:none}.menu{display:flex}.menu a{color:#000}.sub{position:absolute;top:100%;background:#2c2c32}.parent:hover>.sub{display:block}}';
$page = static fn (string $items, string $css = ''): string => '<!doctype html><html><head><style>' . $base . $css . '</style></head><body><header>'
    . '<a href="/">Brand</a><button class="burger" aria-controls="menu" aria-expanded="false" aria-label="Menu"><span></span></button>'
    . '<div class="panel"><nav id="menu" aria-label="Main"><ul class="menu">' . $link('Home') . $items . $link('Contact') . '</ul></nav></div>'
    . '</header><main><p>Body.</p></main></body></html>';
$compile = static function (array $pages): array {
    $files = array();
    foreach ($pages as $path => $html) $files[] = array('path' => $path, 'content' => $html);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => array_key_first($pages), 'files' => $files))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $attrs = 1 === preg_match('/<!-- wp:navigation (\{.*?\}) -->/s', $markup, $match) ? (json_decode($match[1], true) ?: array()) : array();
    $css = '';
    foreach ($result['assets'] ?? array() as $asset) if ('css' === ($asset['kind'] ?? '')) $css .= (string) ($asset['content'] ?? '') . "\n";
    return array('result' => $result, 'markup' => $markup, 'attrs' => $attrs, 'classes' => explode(' ', (string) ($attrs['className'] ?? '')), 'css' => $css);
};
$services = $item('Services', $toggle, $link('Legal') . $link('Medical'));
$closed = $services . $item('Languages', $toggle, $link('Arabic'));

$cases = array(
    'closed with toggles' => array($closed, '', true),
    'nested submenus' => array($item('Services', $toggle, $item('Legal', $toggle, $link('Contracts'))), '', true),
    'zero height' => array($closed, '.sub{display:block;height:0;overflow:hidden}', true),
    'one section reported open' => array($services . $item('Languages', str_replace('<button', '<button aria-expanded="true"', $toggle), $link('Arabic')), '.menu>li:nth-child(3)>.sub{display:block}', true),
    'expanded in source' => array($closed, '@media(max-width:991px){.sub{display:block}}', false),
    'expanded on wide phones only' => array($closed, '@media(min-width:700px) and (max-width:991px){.sub{display:block}}', false),
    'hover-only parents' => array($item('Services', '', $link('Legal')), '', false),
    'one parent without a toggle' => array($services . $item('Languages', '', $link('Arabic')), '', false),
    'toggles hidden on phones' => array($closed, '.submenu-toggle{display:none}', false),
    'nested submenu without a toggle' => array($item('Services', $toggle, $item('Legal', '', $link('Contracts'))), '', false),
);
foreach ($cases as $name => [$items, $css, $marked]) {
    $case = $compile(array('index.html' => $page($items, $css)));
    $assert('mobile' === ($case['attrs']['overlayMenu'] ?? null), "{$name}: the menu uses core's phone overlay.");
    $assert($marked === in_array(OVERLAY_TOGGLES, $case['classes'], true), "{$name}: " . ($marked ? 'submenus stay closed behind toggles.' : 'the overlay is left as it was.'));
    $assert($marked === str_contains($case['css'], OVERLAY_TOGGLES), "{$name}: the styles are emitted only with the marker.");
    $assert(str_contains($case['markup'], '"url":"/services/"') && ! isset($case['attrs']['openSubmenusOnClick']), "{$name}: parent labels stay links.");
    if ($marked) {
        $assert(true === ($case['attrs']['showSubmenuIcon'] ?? null), "{$name}: core renders its toggle.");
        $assert(in_array(OVERLAY_ONLY_ICON, $case['classes'], true) && ! in_array('blocks-engine-no-submenu-icon', $case['classes'], true), "{$name}: the wide menu shows no toggle.");
    }
}

// Each toggle keeps the source button's box and paint.
$case = $compile(array('index.html' => $page($closed)));
foreach (array('width:28px', 'height:30px', 'background:#615d69', 'border-radius:50px', 'color:#fafafa') as $declaration) {
    $assert(str_contains($case['css'], $declaration . '!important'), "The overlay toggle carries {$declaration}.");
}
$plain = $compile(array('index.html' => $page($closed, '.submenu-toggle{width:auto;height:auto;background:none;border-radius:0}')));
$assert(str_contains($plain['css'], 'width:44px!important;height:44px!important;background:transparent!important'), 'A toggle without a stated box gets a plain one.');

// A toggle the source also shows beside the wide menu stays there.
$always = $compile(array('index.html' => $page($closed, '.burger{display:none}@media(max-width:991px){.burger{display:block}}@media(min-width:992px){.submenu-toggle{display:block;position:static}}')));
$assert(in_array(OVERLAY_TOGGLES, $always['classes'], true) && ! in_array(OVERLAY_ONLY_ICON, $always['classes'], true), 'A toggle shown at every width is not hidden outside the overlay.');

// Pages that differ only in their current item share one header.
$current = $services . $item('Languages', $toggle, $link('Arabic'), ' current');
$paint = '.current>.submenu-toggle{background:#f00}';
$site = $compile(array('index.html' => $page($closed, $paint), 'languages/index.html' => $page($current, $paint)));
$json = (string) json_encode($site['result'], JSON_UNESCAPED_SLASHES);
preg_match_all('/blocks-engine-navigation-overlay-submenu-toggle-[a-f0-9]{12}/', $json, $markers);
$assert(1 === count(array_unique($markers[0])), 'Every page gives the shared header the same toggle marker.');

// A page inside the menu's only section opens that section. It still shares the
// site header and page template. A menu that is open without the current page in
// it, or without a toggle that says so, keeps its own.
$opened = str_replace('<button', '<button aria-expanded="true"', $toggle);
$legal = '<li aria-current="page"><a href="/legal/">Legal</a></li>';
$open = '.open>.sub{display:block}';
$section = static function (string $items) use ($compile, $page, $services, $open): array {
    $files = array('index.html' => $page($services, $open), 'contact/index.html' => $page($services, $open), 'medical/index.html' => $page($services, $open), 'legal/index.html' => $page($items, $open));
    $plan = $compile($files)['result']['source_reports']['wordpress_site_plan'];
    $legalPage = array_column($plan['pages'], null, 'slug')['legal'];
    return array(
        'inline' => str_contains($legalPage['canonical_block_markup'], '<!-- wp:navigation '),
        'headers' => count(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area'])),
        'custom' => array_values(array_diff(array_column($plan['templates'], 'slug'), \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::NATIVE_TEMPLATE_SLUGS, array(\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates::AUTHORED_PAGE))),
    );
};
$own = $section($item('Services', $opened, $legal . $link('Medical'), ' open'));
$assert(array('inline' => false, 'headers' => 1, 'custom' => array()) === $own, 'A page that opens its own section shares the header and template: ' . json_encode($own));
foreach (array('no current page' => $item('Services', $opened, $link('Legal') . $link('Medical'), ' open'), 'no reported state' => $item('Services', $toggle, $legal . $link('Medical'), ' open')) as $name => $items) {
    $alone = $compile(array('index.html' => $page($items, $open)));
    $assert(! in_array(OVERLAY_TOGGLES, $alone['classes'], true), "{$name}: an open menu is left as it was.");
    $separate = $section($items);
    $assert($separate !== $own, "{$name}: the page keeps its own header: " . json_encode($separate));
}

// The generated theme installs the filter only for a marked navigation.
$bootstrap = static function (array $case): string {
    foreach ($case['result']['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write) {
        if ('functions.php' === ($write['target_path'] ?? '')) return (string) $write['payload']['data'];
    }
    return '';
};
$assert('' !== $bootstrap($case) && str_contains($bootstrap($case), 'hasCustomOverlay'), 'A marked navigation installs the overlay submenu filter.');
$assert(! str_contains($bootstrap($compile(array('index.html' => $page($item('Services', '', $link('Legal')))))), 'hasCustomOverlay'), 'Other navigations do not.');

// The filter adds the flag to core's context and leaves the rest alone.
final class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private ?DOMElement $tag = null;
    public function __construct(string $html) { $this->document = new DOMDocument(); $this->document->loadHTML('<body>' . $html . '</body>', LIBXML_NOERROR); }
    public function next_tag(array $query): bool
    {
        foreach ($this->document->getElementsByTagName(strtolower($query['tag_name'])) as $node) {
            if (in_array($query['class_name'], explode(' ', $node->getAttribute('class')), true)) { $this->tag = $node; return true; }
        }
        return false;
    }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string $value): void { $this->tag->setAttribute($name, $value); }
    public function get_updated_html(): string { return (string) $this->document->saveHTML($this->tag); }
}
$filters = array();
function add_filter(string $name, callable $callback): void { $GLOBALS['filters'][$name] = $callback; }
function add_action(string $name, callable $callback): void { $GLOBALS['actions'][$name][] = $callback; }
function wp_print_inline_script_tag(string $script): void { echo $script; }
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
eval(NavigationOverlaySubmenuRuntime::source());
$filter = $filters['render_block_core/navigation'];
$nav = static fn (string $class, ?string $context): string => '<nav class="wp-block-navigation ' . $class . '"' . (null === $context ? '' : ' data-wp-context="' . htmlspecialchars($context, ENT_QUOTES) . '"') . '><ul></ul></nav>';
$context = array('overlayOpenedBy' => array('click' => false, 'hover' => false, 'focus' => false), 'type' => 'overlay', 'ariaLabel' => 'Menü "A" & B');
$document = new DOMDocument();
$document->loadHTML($filter($nav(OVERLAY_TOGGLES, (string) json_encode($context))), LIBXML_NOERROR);
$assert($context + array('hasCustomOverlay' => true) === json_decode($document->getElementsByTagName('nav')->item(0)->getAttribute('data-wp-context'), true), 'Each submenu follows its own state in a marked navigation.');
$assert(1 === count($GLOBALS['actions']['wp_footer'] ?? array()), 'A marked navigation keeps its open submenus while focus moves inside the overlay.');
$filter($nav(OVERLAY_TOGGLES, (string) json_encode($context)));
$assert(1 === count($GLOBALS['actions']['wp_footer']), 'The focus script is printed once per page.');
foreach (array($nav('other', (string) json_encode($context)), $nav(OVERLAY_TOGGLES, null), $nav(OVERLAY_TOGGLES, '{broken'), $nav(OVERLAY_TOGGLES, '{"type":"submenu"}')) as $html) {
    $assert($html === $filter($html), 'A navigation without the marker or core\'s overlay context is returned unchanged.');
}

echo "navigation overlay submenu toggles contract passed\n";
