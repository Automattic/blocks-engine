<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AlternateLanguageLinks;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// A bilingual site. Its language switch links to the page's own translation
// where the document declares one, and to the other language's home elsewhere.
$slug = static fn(string $text): string => rawurlencode($text);
$about = $slug('من-نحن'); $contact = $slug('اتصل-بنا'); $finance = $slug('ترجمة-القوائم-المالية'); $legal = $slug('ترجمة-قانونية'); $medical = $slug('ترجمة-طبية');
$css = 'header{padding:20px;background:#fff}footer{padding:30px;background:#222}nav ul{display:flex;gap:20px;list-style:none;margin:0;padding:0}a{color:#0a58ca}.btn{display:inline-block;padding:12px 24px;background:#0a58ca;color:#fff;border-radius:6px}';
$menus = array(
    'ar' => array('/index.html' => 'الرئيسية', "/{$about}/index.html" => 'من نحن', "/{$contact}/index.html" => 'اتصل بنا'),
    'en' => array('/en/index.html' => 'Home', '/en/about-us/index.html' => 'About us', '/en/services/index.html' => 'Services', '/en/contact-us/index.html' => 'Contact us'),
);
$page = static function (string $language, string $title, string $switch, ?string $alternate, string $body = '') use ($css, $menus): string {
    $other = 'ar' === $language ? 'en' : 'ar';
    $label = 'ar' === $language ? 'English' : 'العربية';
    $items = '';
    foreach ($menus[$language] as $href => $text) $items .= '<li><a href="' . $href . '">' . $text . '</a></li>';
    return '<!DOCTYPE html><html lang="' . $language . '"><head><meta charset="utf-8"><title>' . $title . '</title>'
        . (null === $alternate ? '' : '<link rel="alternate" href="' . $alternate . '" hreflang="' . $other . '">')
        . '<style>' . $css . '</style></head><body><header><nav><ul>' . $items . '<li><a href="' . $switch . '">' . $label . '</a></li></ul></nav></header>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' body text.</p>' . $body . '</main>'
        . '<footer><p>' . ('ar' === $language ? 'جميع الحقوق محفوظة' : 'All rights reserved') . '</p><p><a href="' . $switch . '">' . $label . '</a></p><ul><li><a href="' . $switch . '">' . $label . '</a></li></ul><div class="actions"><a class="btn" href="' . $switch . '">' . $label . '</a></div></footer></body></html>';
};
$translated = static fn(string $language, string $title, string $target, string $body = ''): string => $page($language, $title, $target, $target, $body);
$files = array(
    'index.html' => $translated('ar', 'الرئيسية', '/en/index.html'),
    rawurldecode($about) . '/index.html' => $translated('ar', 'من نحن', '/en/about-us/index.html', '<p><a href="/en/about-us/index.html">Read in English</a></p>'),
    rawurldecode($contact) . '/index.html' => $translated('ar', 'اتصل بنا', '/en/contact-us/index.html'),
    rawurldecode($finance) . '/index.html' => $translated('ar', 'القوائم المالية', '/en/financial-statement-translation/index.html'),
    rawurldecode($legal) . '/index.html' => $page('ar', 'ترجمة قانونية', '/en/index.html', null),
    rawurldecode($medical) . '/index.html' => $page('ar', 'ترجمة طبية', '/en/index.html', null),
    'en/index.html' => $translated('en', 'Home', '/index.html'),
    'en/about-us/index.html' => $translated('en', 'About us', "/{$about}/index.html"),
    'en/contact-us/index.html' => $translated('en', 'Contact us', "/{$contact}/index.html"),
    'en/financial-statement-translation/index.html' => $translated('en', 'Financial statements', "/{$finance}/index.html"),
    'en/services/index.html' => $page('en', 'Services', '/index.html', null),
    'en/careers/index.html' => $page('en', 'Careers', '/index.html', null),
);
$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$parts = static fn(array $plan, string $area): array => array_values(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']));
$plan = $compile($files);

foreach (array('header', 'footer') as $area) {
    $assert(2 === count($parts($plan, $area)), "Each language has one {$area}, got " . implode(', ', array_column($parts($plan, $area), 'slug')));
}
$markup = implode("\n", array_merge(array_column($plan['template_parts'], 'canonical_block_markup'), array_column($plan['menus'], 'block_markup')));
foreach (array('contact-us', 'financial-statement-translation') as $route) $assert(!preg_match('~"label":"English"[^}]*' . $route . '~', $markup), 'A shared part keeps the link pages without a translation use.');
$assert(str_contains($markup, '"label":"English"'), 'The header switch is a navigation link.');

$pages = array_column($plan['pages'], null, 'source_path');
$aboutPage = $pages[rawurldecode($about) . '/index.html'];
$assert(preg_match('~href="/en/about-us/?"~', $aboutPage['canonical_block_markup']) === 1, 'A page\'s own content keeps its own link: ' . $aboutPage['canonical_block_markup']);
foreach ($plan['pages'] as $row) $assert(!str_contains($row['canonical_block_markup'], AlternateLanguageLinks::LINKS_KEY), 'Page content records no shared fallback.');

// A link that no document declares as its alternate is no language switch.
$undeclared = array_map(static fn(string $html): string => (string) preg_replace('/<link rel="alternate"[^>]*>/', '', $html), $files);
$other = $compile($undeclared);
$assert(!str_contains((string) json_encode($other), AlternateLanguageLinks::LINKS_KEY), 'Undeclared links are not recorded.');
foreach (array('header', 'footer') as $area) $assert(count($parts($other, $area)) > 2, "Undeclared varying links do not merge {$area}s.");

// Run the emitted filter on every route.
class WP_HTML_Tag_Processor
{
    private int $at = 0;
    private ?array $tag = null;
    public function __construct(private string $html) {}
    public function next_tag(string $name): bool {
        if (!preg_match('/<' . $name . '\b[^>]*>/i', $this->html, $tag, PREG_OFFSET_CAPTURE, $this->at)) return false;
        $this->tag = $tag[0]; $this->at = $tag[0][1] + 1;
        return true;
    }
    public function get_attribute(string $name): ?string { return preg_match('/\s' . $name . '="([^"]*)"/', $this->tag[0], $match) ? html_entity_decode($match[1]) : null; }
    public function set_attribute(string $name, string $value): void { $this->html = substr_replace($this->html, preg_replace('/\s' . $name . '="[^"]*"/', ' ' . $name . '="' . htmlspecialchars($value) . '"', $this->tag[0]), $this->tag[1], strlen($this->tag[0])); }
    public function get_updated_html(): string { return $this->html; }
}
function add_filter(string $name, callable $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['filters'][$name][] = $callback; }
function apply_filters(string $name, mixed $value): mixed { return $value; }
function home_url(string $path = ''): string { return 'https://example.test' . $path; }
function is_front_page(): bool { return '/' === $GLOBALS['served']; }
function is_singular(): bool { return true; }
function get_queried_object_id(): int { return 1; }
function get_post_type(int $id): string { return 'page'; }
function get_page_uri(int $id): string { return trim($GLOBALS['served'], '/'); }
function get_post_meta(int $id, string $key, bool $single): string { return ''; }

$bootstrap = array_values(array_filter($plan['writes'], static fn(array $write): bool => 'theme_bootstrap' === $write['kind']))[0];
$functions = (string) ($bootstrap['canonical_payload'] ?? $bootstrap['payload']['data']);
$filter = AlternateLanguageLinks::source($plan['pages'], "is_front_page() ? '/' : ( 0 !== \$document && 'page' === get_post_type( \$document ) ? '/' . trim( (string) get_page_uri( \$document ), '/' ) : null )");
$assert(str_contains($functions, $filter), 'The theme emits the translation link filter.');
eval($filter);

// The switch of each shared part, as WordPress renders its block: a navigation
// link from its entity's attributes, the footer link from its saved markup.
$switches = array();
foreach (array_merge($plan['menus'], $plan['template_parts']) as $document) {
    preg_match_all('~<!-- wp:(\S+) (\{(?:(?!-->).)*?"' . AlternateLanguageLinks::LINKS_KEY . '"(?:(?!-->).)*?\}) (?:/-->|-->(.*?)<!-- /wp:\1 -->)~s', $document['block_markup'] ?? $document['canonical_block_markup'], $blocks, PREG_SET_ORDER);
    foreach ($blocks as $block) {
        $attrs = json_decode($block[2], true);
        $html = 'navigation-link' === $block[1] ? '<li><a href="' . htmlspecialchars($attrs['url']) . '">' . $attrs['label'] . '</a></li>' : $block[3];
        $switches[str_contains($html, 'English') ? 'ar' : 'en'][$block[1]] = array('attrs' => $attrs, 'html' => $html);
    }
}
foreach (array('ar', 'en') as $language) {
    $kinds = array_keys($switches[$language] ?? array());
    sort($kinds);
    $assert(array('button', 'list-item', 'navigation-link', 'paragraph') === $kinds, "The {$language} switch is recorded in navigation, text, list and button links, got " . implode(', ', $kinds));
}
$render = static function (string $served, array $block, ?string $html = null): string {
    $GLOBALS['served'] = $served;
    $html ??= $block['html'];
    foreach ($GLOBALS['filters']['render_block'] as $filter) $html = $filter($html, array('attrs' => $block['attrs']));
    preg_match('/href="([^"]*)"/', $html, $href);
    return '/' . trim(rawurldecode((string) parse_url($href[1], PHP_URL_PATH)), '/');
};
$expected = array(
    'ar' => array('/' => '/en', "/{$about}" => '/en/about-us', "/{$contact}" => '/en/contact-us', '/' . strtolower($finance) => '/en/financial-statement-translation', "/{$legal}" => '/en', "/{$medical}" => '/en', '/new-page' => '/en'),
    'en' => array('/en' => '/', '/en/about-us' => '/' . rawurldecode($about), '/en/contact-us' => '/' . rawurldecode($contact), '/en/financial-statement-translation' => '/' . rawurldecode($finance), '/en/services' => '/', '/en/careers' => '/'),
);
foreach ($expected as $language => $routes) foreach ($routes as $served => $target) foreach ($switches[$language] as $kind => $block) {
    $href = $render($served, $block);
    $assert($target === $href, "The {$kind} switch on {$served} links to {$target}, got {$href}.");
}
// A permalink of the fallback is the same link; an edited URL wins.
foreach ($switches['ar'] as $kind => $block) {
    $assert('/en/contact-us' === $render("/{$contact}", $block, '<a href="https://example.test/en/">English</a>'), "The {$kind} switch follows a stored permalink.");
    foreach (array('/en/careers/', 'https://elsewhere.test/en/') as $edited) $assert('/' . trim(parse_url($edited, PHP_URL_PATH), '/') === $render("/{$contact}", $block, '<a href="' . $edited . '">English</a>'), "An edited {$kind} URL wins.");
}
$GLOBALS['served'] = "/{$contact}";
$assert('<a href="https://elsewhere.test/en/">English</a>' === ($GLOBALS['filters']['render_block'][0])('<a href="https://elsewhere.test/en/">English</a>', array('attrs' => $switches['ar']['paragraph']['attrs'])), 'An edited external URL renders as saved.');

echo "Alternate language links shared chrome contract passed\n";
