<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CommentAreaRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $mark, bool $collapsed = false): array {
    $articleHead = '<meta property="og:type" content="article"><meta property="article:published_time" content="2026-02-01T00:00:00Z">';
    $document = static fn (string $title, string $head, string $body): string => "<!doctype html><html><head><title>{$title}</title>{$head}</head><body>{$body}</body></html>";
    $contents = $collapsed
        ? '<div class="launcher-frame"><button class="launcher" type="button"><span>Draft a note</span></button></div>'
        : '<textarea aria-label="Comment"></textarea><button type="submit">Draft a note</button>';
    $box = static fn (string $class, string $style = '', string $gate = ''): string => '<div class="' . $class . '" style="' . $style . '"' . $mark . $gate . '>' . $contents . '</div>';
    $phone = '<main><article><h1>Field notes</h1><p>Phone article copy.</p><h2>Reader discussion</h2><hr>' . $box('narrow-composer') . '</article></main>';
    $desktop = '<main><article><h1>Field notes</h1><p>Wide article copy.</p><h2>Reader discussion</h2><hr>' . $box('wide-composer', 'width:80%;margin:12px auto 0', ' ' . CaptureEvidence::DEVICE_HIDE . '="mobile"') . '</article></main>';
    $css = '<style>.wide-composer{max-width:38rem}.narrow-composer{width:100%}</style>';
    $files = array(
        'index.html' => $document('Notebook', '', '<main><h1>Notebook</h1><p>Welcome to our notebook.</p>' . $box('other-composer') . '</main>'),
        'field-notes/index.html' => $document('Field notes', $articleHead . $css, '<div class="' . CaptureEvidence::MOBILE_DOCUMENT_CLASS . '">' . $phone . '</div><div class="' . CaptureEvidence::DESKTOP_DOCUMENT_CLASS . '">' . $desktop . '</div>'),
        'stone-notes/index.html' => $document('Stone notes', $articleHead, '<main><article><h1>Stone notes</h1><p>A separate entry without a captured composer.</p></article></main>'),
    );
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files, 'class_namespace' => 'notebook'))->toWordPressSitePlanView()['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};

// The synthetic marker is literal so this test exercises the producer spelling.
$marker = ' data-blocks-engine-capture-comment-form="true"';
$plan = $compile($marker);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$single = $templates['single'];
$form = '<!-- wp:post-comments-form /-->';
$copies = preg_split('~(?=<!-- wp:group \{"className":"data-blocks-engine-capture-desktop-document)~', $single);
$assert(2 === count($copies) && 1 === substr_count($copies[0], $form) && 1 === substr_count($copies[1], $form), 'Each device copy of the single template holds the form, so one shows on every device.');
$assert(1 === preg_match('~Reader discussion.*?<!-- wp:separator\b.*?<!-- wp:post-comments-form /-->~s', $copies[0]), 'The form stands where the source had its composer.');
$assert(strpos($copies[1], '<!-- wp:post-content') < strpos($copies[1], $form), 'A copy that renders the content slot gets the form after it.');
$assert(2 === preg_match_all('~<!-- wp:post-comments-form /--><!-- wp:comment-template -->.*?<!-- wp:comment-content /-->.*?<!-- /wp:comment-template -->~s', $single), 'A submitted comment has a list to appear in.');
$pages = array_column($plan['pages'], null, 'source_path');
$assert('post' === $pages['field-notes/index.html']['post_type'] && 'post' === $pages['stone-notes/index.html']['post_type'], 'Both entries are posts.');
$entry = $pages['field-notes/index.html'];
$entryTemplate = $templates[$entry['route_template'] ?? 'single'];
$placed = preg_replace_callback('~<!-- wp:post-content(?: \{.*?\})? /-->~', static fn (): string => $entry['canonical_block_markup'], $entryTemplate);
$assert(1 === preg_match('~Reader discussion.*?<!-- wp:separator\b.*?<!-- wp:post-comments-form /-->~s', $placed), 'The heading and divider still precede the form.');
$all = implode("\n", array_column(array_merge($plan['pages'], $plan['templates'], $plan['template_parts']), 'canonical_block_markup'));
foreach (array_merge($pages, $plan['template_parts']) as $unit) $assert(!str_contains($unit['canonical_block_markup'], $form), 'Only single-post templates own the form.');
foreach ($templates as $slug => $markup) $assert(str_starts_with((string) $slug, 'single') === str_contains($markup, $form), 'Every single-post layout has the form; no other template does.');
$assert(!str_contains($all, 'Draft a note') && !str_contains($all, 'wp:html'), 'No dead composer or raw fallback is emitted.');
$published = json_encode($plan, JSON_THROW_ON_ERROR);
$assert(!str_contains($published, 'data-blocks-engine-capture-comment-form'), 'No composer evidence is published.');
$assert(!str_contains($single, 'blockVisibility'), 'The shared form is not hidden on the phone by its source device gate.');
$assert('pass' === (new Runtime())->validateBlockSerialization($single)['status'], 'The published single template uses editor-valid blocks.');
$area = '<!-- wp:comments \{"metadata":\{"blocksEngineCommentArea":(?:true|false)\}\} -->\s*<div class="wp-block-comments">.*?</div>\s*<!-- /wp:comments -->';
$assert(1 === preg_match('~<!-- wp:group \{"className":"narrow-composer"\} --><div class="wp-block-group narrow-composer">' . $area . '</div><!-- /wp:group -->~s', $single)
    && 1 === preg_match('~<!-- wp:group \{[^\n]*?"className":"[^"\n]*notebook-wide-composer[^"\n]*"[^\n]*?\} --><div class="wp-block-group[^>]*>' . $area . '</div><!-- /wp:group -->~s', $single), 'The form keeps the source box around it as a native Group.');
$globalCss = implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => in_array('global', array_column($asset['scopes'] ?? array(), 'kind'), true)), 'content'));
$assert(1 === preg_match('~\.notebook-wide-composer\{width:80%[^}]*\}~', $globalCss)
    && 1 === preg_match('~\.notebook-wide-composer\{margin-left:auto[^;]*;margin-right:auto[^}]*\}~', $globalCss), 'The source width and centering reach the form on a new post.');

$collapsed = $compile($marker, true);
$collapsedTemplates = array_column($collapsed['templates'], 'canonical_block_markup', 'slug');
$collapsedSingle = $collapsedTemplates['single'];
$collapsedDom = new DOMDocument();
$collapsedDom->loadHTML($collapsedSingle, LIBXML_NOERROR | LIBXML_NOWARNING);
$launchers = (new DOMXPath($collapsedDom))->query('//div[contains(concat(" ", normalize-space(@class), " "), " comment-composer-launcher ")]');
$assert(2 === $launchers->length && 2 === substr_count($collapsedSingle, $form), 'Both collapsed copies keep the launcher and native form.');
foreach ($launchers as $launcher) {
    $assert('Draft a note' === $launcher->firstElementChild?->getElementsByTagName('button')->item(0)?->textContent
        && 'wp-block-comments' === $launcher->lastElementChild?->getAttribute('class'), 'The source launcher stands immediately before its native comments area.');
}
$assert(!str_contains($single, 'comment-composer-launcher'), 'An already expanded composer still renders the form directly.');
$assert('pass' === (new Runtime())->validateBlockSerialization($collapsedSingle)['status'], 'The launcher and form remain editor-valid native blocks.');
foreach (array_merge($collapsed['pages'], $collapsed['template_parts']) as $unit) {
    $assert(!str_contains($unit['canonical_block_markup'], 'comment-composer-launcher'), 'The launcher travels with its form into the single template, not into page content or parts.');
}

// Core's form and comments print fixed ids, so a post renders one area and the
// other device copy only its place.
$bootstrap = array_column($collapsed['writes'], 'payload', 'target_path')['functions.php']['data'];
$assert(str_contains($bootstrap, "'blocks-engine-comment-area'") && str_contains($bootstrap, '.comment-composer-launcher'), 'The generated theme ships the comments runtime and names the published launcher class.');
// The editor runs no launcher script: there the form waits until the comments are selected.
$editorRule = '/:root \\.editor-styles-wrapper \\.comment-composer-launcher>:is\\(\\.wp-block-comments,\\.wp-block-template-part\\):not\\(\\.is-selected,\\.has-child-selected\\) :is\\(\\.wp-block-post-comments-form:not\\(\\.is-selected\\),p\\.wp-block-comment-template\\)\\{display:none\\}/';
$assert(1 === preg_match($editorRule, $bootstrap), 'The editor shows the launcher alone, as a visitor first meets it.');
$expandedBootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'] ?? '';
$assert('' !== $expandedBootstrap && 1 !== preg_match($editorRule, $expandedBootstrap), 'A composer without a launcher keeps its form in the editor.');
$filters = array();
function add_filter(string $hook, callable $callback): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(string $hook, callable $callback): void {}
function get_the_ID(): int { return 7; }
function get_post_meta(int $id, string $key, bool $single): string { return $GLOBALS['post_meta'][$id][$key] ?? ''; }
function wp_register_script(): void {}
function wp_enqueue_script(): void {}
function wp_add_inline_script(): void {}
function wp_scripts(): object { return new class { public function get_data(): bool { return false; } }; }
final class WP_HTML_Tag_Processor
{
    private string $attributes = '';
    public function __construct(private readonly string $html) {}
    public function next_tag(): bool { return true; }
    public function set_attribute(string $name, string $value): void { $this->attributes .= " {$name}=\"{$value}\""; }
    public function get_updated_html(): string { return (string) preg_replace('/^<div/', '<div' . $this->attributes, $this->html); }
}
eval(CommentAreaRuntime::bootstrap());
$render = static function (array $block, string $html): string {
    $early = null;
    foreach ($GLOBALS['filters']['pre_render_block'] as $filter) $early = $filter($early, $block);
    if (null !== $early) return $early;
    foreach ($GLOBALS['filters']['render_block_core/comments'] as $filter) $html = $filter($html, $block);
    return $html;
};
$marked = array('blockName' => 'core/comments', 'attrs' => array('metadata' => array('blocksEngineCommentArea' => false)));
$rendered = '<div class="wp-block-comments"><form id="commentform"></form></div>';
$assert('<div data-blocks-engine-comment-area="7" class="wp-block-comments"><form id="commentform"></form></div>' === $render($marked, $rendered), 'The first copy renders the area.');
$assert('<div class="wp-block-comments" data-blocks-engine-comment-area="7"></div>' === $render($marked, $rendered), 'The next copy renders its empty place, without a second form or repeated ids.');
$assert($rendered === $render(array('blockName' => 'core/comments', 'attrs' => array()), $rendered), 'Other comments blocks are left alone.');

// One document may hold device islands, rather than a complete copy per
// device. The absence of a default composer is part of that document.
$island = static fn (string $device): string => '<div ' . CaptureEvidence::DEVICE_ONLY . '="' . $device . '"><hr><div' . $marker . '><button type="button">Write a field note</button></div></div>';
$islandPost = '<html><head><title>Garden journal</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-03-01T00:00:00Z"></head><body><main><article><h1>Garden journal</h1><p>The first seedlings are ready.</p></article><section><h2>More from the garden</h2><p>A guide to starting seeds.</p></section><section><h2>Garden discussion</h2>' . $island('mobile') . $island('tablet') . '</section></main></body></html>';
$islands = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<h1>Garden notebook</h1>', 'journal/index.html' => $islandPost), 'class_namespace' => 'garden'))->toWordPressSitePlanView()['wordpress_site_plan'];
$islandEntry = array_column($islands['pages'], null, 'source_path')['journal/index.html'];
$islandTemplate = array_column($islands['templates'], 'canonical_block_markup', 'slug')[$islandEntry['route_template'] ?? 'single'];
$islandPlaced = preg_replace_callback('~<!-- wp:post-content(?: \{.*?\})? /-->~', static fn (): string => $islandEntry['canonical_block_markup'], $islandTemplate);
$islandDom = new DOMDocument();
$islandDom->loadHTML($islandPlaced, LIBXML_NOERROR | LIBXML_NOWARNING);
$islandLaunchers = (new DOMXPath($islandDom))->query('//section[h2="Garden discussion"]/div/div[contains(concat(" ", normalize-space(@class), " "), " comment-composer-launcher ")]');
$assert(2 === $islandLaunchers->length && 2 === substr_count($islandEntry['canonical_block_markup'], $form), 'Unfactored composers stay in their original device islands after the article and recommendations.');
foreach ($islandLaunchers as $i => $launcher) {
    $gate = $launcher->parentNode->previousSibling;
    $other = 0 === $i ? 'tablet' : 'mobile';
    $assert($gate instanceof DOMComment && str_contains($gate->textContent, '"desktop":false')
        && str_contains($gate->textContent, '"' . $other . '":false'), 'Each composer keeps its original device gate.');
}
$index = new BlockMarkupIndex($islandTemplate);
$fallback = null;
foreach ($index->ranges() as $range) {
    $block = substr($islandTemplate, $range['offset'], $range['length']);
    if (!preg_match('~^<!-- wp:group (\{.*?\}) -->~s', $block, $attrs)) continue;
    $attrs = json_decode($attrs[1], true, flags: JSON_THROW_ON_ERROR);
    if (isset($attrs['metadata']['blocksEngineCommentAreaFallback'])) $fallback = array('blockName' => 'core/group', 'attrs' => $attrs);
}
$assert(null !== $fallback, 'The generic single template still offers a fallback composer.');
$assert($rendered === $render($fallback, $rendered), 'An authored post still renders the fallback.');
$GLOBALS['post_meta'][7] = $islandEntry['metadata']['post_meta'];
$assert('' === $render($fallback, $rendered), 'The fallback wrapper takes no space on a post with its own device-only composers.');

$ordinary = $compile('');
foreach (array($ordinary, $compile(str_replace('true', 'false', $marker))) as $unmarked) {
    $ordinaryMarkup = implode("\n", array_column(array_merge($unmarked['pages'], $unmarked['templates']), 'canonical_block_markup'));
    $assert(!str_contains($ordinaryMarkup, $form) && str_contains($ordinaryMarkup, 'Draft a note'), 'Only the exact true value establishes a captured composer.');
}

echo "captured-comment-form: ok\n";
