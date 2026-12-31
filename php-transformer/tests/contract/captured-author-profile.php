<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$compile = static function (string $marker, string $label = 'Words by '): array {
    $files = array();
    $cards = '';
    $wrap = static fn(string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><style>.pen-name{font-weight:700}.entry-card{padding:16px}</style></head><body><main>' . $body . '</main></body></html>';
    foreach (array('one' => 'Jun Reed', 'two' => 'Mira Vale') as $key => $name) {
        $href = '/people/record-' . $key;
        $avatar = '<a class="portrait" href="' . $href . '"' . $marker . '><img width="24" height="24" src="https://images.example.test/portrait.png" alt="Portrait"></a>';
        $byline = $avatar . '<p class="credit">' . $label . '<a class="pen-name" href="' . $href . '" rel="author"' . $marker . '><strong>' . $name . '</strong></a></p>';
        $title = 'Field Note ' . ucfirst($key);
        $card = '<article class="entry-card"><h2><a href="/notes/' . $key . '/">' . $title . '</a></h2>' . $byline . '</article>';
        $cards = $card . $cards;
        $tag = '' === $label && 'one' === $key ? '<a href="/tag/gardening/" rel="tag">Gardening</a>' : '';
        $files[] = array('path' => 'notes/' . $key . '/index.html', 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $key, 'published' => '2025-01-' . ('one' === $key ? '01' : '02') . 'T00:00:00Z')), 'content' => $wrap($title, '<article><h1>' . $title . '</h1>' . $byline . '<div class="entry-content"><p>Observations for ' . $key . '.</p>' . $tag . '</div></article>'));
        if ('' !== $tag) $files[] = array('path' => 'tag/gardening/index.html', 'content' => $wrap('Gardening', '<h1>Gardening</h1><section class="entries">' . $card . '</section>'));
    }
    $files[] = array('path' => 'index.html', 'content' => $wrap('Field Notes', '<h1>Field Notes</h1><section class="entries">' . $cards . '</section>'));
    $files[] = array('path' => 'staff/index.html', 'metadata' => array('post_type' => 'page'), 'content' => $wrap('Staff', '<h1>Staff</h1><p><a href="/people/record-two"' . $marker . '>Mira Vale</a></p><p><a href="/people/unknown"' . $marker . '>Guest contributor</a></p><p><a class="guest-portrait" href="/people/unknown"' . $marker . '><img src="https://images.example.test/guest.png" alt="Guest portrait"></a></p>'));
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'provenance' => array('source_url' => 'https://journal.example.test/'), 'class_namespace' => 'field-notes', 'files' => $files))->toArray();
};

$result = $compile(' data-blocks-engine-capture-author-profile="true"');
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$pages = array_column($plan['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$templates = array_column($plan['templates'] ?? array(), 'canonical_block_markup', 'slug');
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$assert(array('jun-reed', 'mira-vale') === array_column($plan['author_entities'] ?? array(), 'slug'), 'Both authors have proven ownership.');
$archive = $templates['author'] ?? '';
$assert(str_contains($archive, 'entry-card') && str_contains($archive, '"inherit":true') && str_contains($archive, 'wp:query-pagination'), 'The author archive inherits the main query, using the listing card and native pagination.');
$markup = implode('', $pages + $templates + array_column($plan['template_parts'], 'canonical_block_markup', 'slug'));
$assert(!preg_match('~/people/(?:record-|unknown)|data-blocks-engine-capture-author-profile~', $markup), 'No omitted URL or capture attribute ships in block markup.');
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$assert(str_contains($bootstrap, "is_author()") && str_contains($bootstrap, "'author'=>'" . array_column($plan['pages'], 'reconciliation_identity', 'source_path')['index.html'] . "'"), 'Generated author archives borrow presentation from the listing.');
$start = strpos($bootstrap, '$blocks_engine_resolve_author_profiles =');
$assert(false !== $start, 'The published theme includes the profile resolver.');
$end = strpos($bootstrap, '}, 10, 3 );', $start) + strlen('}, 10, 3 );');
eval(substr($bootstrap, $start, $end - $start));

$render = static function (string $html, int $post) use ($assert): void {
    $instance = new WP_Block(array('postId' => $post));
    $hooks = $GLOBALS['author_profile_test_filters'];
    $assert(1 === preg_match('~<!-- wp:post-author-name (\{.*?\}) /-->~s', $html, $name), 'The byline is a dynamic core block.');
    $rendered = $hooks['render_block_core/post-author-name']('', array('attrs' => json_decode($name[1], true, 512, JSON_THROW_ON_ERROR)), $instance);
    $user = get_userdata($post);
    $expected = '<p class="credit">Words by <a class="pen-name" href="' . get_author_posts_url($post) . '" rel="author"><strong>' . $user->display_name . '</strong></a></p>';
    $assert($expected === $rendered, 'The live byline keeps the source layout and follows the post: ' . $rendered);
    $rendered = $hooks['render_block']($html, array(), $instance);
    $assert(str_contains($rendered, 'href="' . get_author_posts_url($post) . '" class="portrait"'), 'The portrait follows the post and retains its markup.');
};
foreach (array($templates['single'] ?? '', $pages['index.html'], $archive) as $surface) {
    $render($surface, 1);
    $render($surface, 3); // A post by an author who was not in the capture.
}
$staff = $GLOBALS['author_profile_test_filters']['render_block']($pages['staff/index.html'], array(), new WP_Block(array()));
$assert(str_contains($staff, 'href="' . get_author_posts_url(2) . '">Mira Vale'), 'The named staff link resolves to the named author, not the displayed post.');
$assert(str_contains($staff, '<a>Guest contributor</a>'), 'An unproven link is inert, and its text survives.');
$assert(str_contains($staff, '<a class="guest-portrait"><img') && str_contains($staff, 'alt="Guest portrait"'), 'An unproven portrait is inert, and its image survives.');
foreach (array($templates['single'], $pages['index.html'], $archive, $pages['staff/index.html']) as $surface) {
    $assert('pass' === (new BlockValidityValidator())->validateBlocks((new Runtime())->parseBlocks($surface))['status'], 'Published blocks pass structural validity checks.');
}
// A standalone linked name also looks like a row of linked metadata. It
// must remain a live byline, not a binding to an imported post's saved HTML.
$standalone = $compile(' data-blocks-engine-capture-author-profile="true"', '')['source_reports']['wordpress_site_plan'];
$tagArchive = array_column($standalone['templates'], 'canonical_block_markup', 'slug')['tag-gardening'] ?? '';
$assert(str_contains($tagArchive, '"inherit":true'), 'The tag archive uses an inherited query.');
$assert(1 === preg_match('~<!-- wp:post-template\b.*?<!-- /wp:post-template -->~s', $tagArchive, $card), 'The tag archive has a post card.');
$parts = array_column($standalone['template_parts'], 'canonical_block_markup', 'slug');
$cardMarkup = preg_replace_callback('~<!-- wp:template-part \{"slug":"([^"]+)"[^>]* /-->~', static fn(array $part): string => $parts[$part[1]] ?? $part[0], $card[0]);
$assert(1 === preg_match('~<!-- wp:post-author-name (\{.*?\}) /-->~s', $cardMarkup, $name), 'A link-only byline in a tag card is a dynamic core block.');
$rendered = $GLOBALS['author_profile_test_filters']['render_block_core/post-author-name']('', array('attrs' => json_decode($name[1], true, 512, JSON_THROW_ON_ERROR)), new WP_Block(array('postId' => 3)));
$assert('<p class="credit"><a class="pen-name" href="' . get_author_posts_url(3) . '" rel="author"><strong>Sam Finch</strong></a></p>' === $rendered, 'A link-only byline keeps its markup and renders for a newly authored post.');

$unmarked = $compile('')['source_reports']['wordpress_site_plan'];
$assert(!in_array('author', array_column($unmarked['templates'], 'slug'), true) && str_contains(implode('', array_column($unmarked['pages'], 'canonical_block_markup')), '/people/unknown'), 'Unmarked links and templates follow the preexisting path.');

// Minimal WordPress render API stand-ins. The callbacks come from the actual
// generated theme rather than a second implementation of the link rules.
function add_filter(string $hook, Closure $callback, int $priority, int $args): void { $GLOBALS['author_profile_test_filters'][$hook] = $callback; }
function get_the_ID(): int { return 1; }
function get_post(int $id): object { return (object) array('post_author' => $id); }
function get_userdata(int $id): object { return (object) array('ID' => $id, 'display_name' => array(1 => 'Jun Reed', 2 => 'Mira Vale', 3 => 'Sam Finch')[$id]); }
function get_user_by(string $field, string $slug): object|false { return 'slug' === $field && 'mira-vale' === $slug ? get_userdata(2) : false; }
function get_author_posts_url(int $author): string { return 'https://published.example.test/subdir/?author=' . $author; }
function wp_kses_post(string $html): string { return $html; }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
class WP_Block
{
    public function __construct(public array $context) {}
}
class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private ?DOMElement $element = null;
    private int $index = 0;

    public function __construct(string $html) { $this->document = HtmlSerialization::parseDocument('<body>' . $html . '</body>'); }
    public function next_tag(string $tag): bool
    {
        $this->element = $this->document->getElementsByTagName(strtolower($tag))->item($this->index++);
        return null !== $this->element;
    }
    public function get_attribute(string $name): ?string { return $this->element?->getAttribute($name); }
    public function set_attribute(string $name, string $value): void { $this->element?->setAttribute($name, $value); }
    public function remove_attribute(string $name): void { $this->element?->removeAttribute($name); }
    public function get_updated_html(): string
    {
        $body = $this->document->getElementsByTagName('body')->item(0);
        return implode('', array_map($this->document->saveHTML(...), iterator_to_array($body->childNodes)));
    }
}
echo "ok\n";
