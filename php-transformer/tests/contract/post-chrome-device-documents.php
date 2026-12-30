<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\BindingAnchors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

// Minimal WordPress HTML API stand-in for the generated post-content filter.
class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private Iterator $tags;

    public function __construct(string $html)
    {
        $this->document = new DOMDocument();
        @$this->document->loadHTML('<html><body>' . $html . '</body></html>');
        $this->tags = $this->document->getElementsByTagName('*')->getIterator();
    }

    public function next_tag(): bool { $this->tags->next(); return $this->tags->valid(); }
    public function get_attribute(string $name): ?string { return $this->tags->current()->getAttribute($name); }
    public function set_attribute(string $name, string $value): void { $this->tags->current()->setAttribute($name, $value); }
    public function get_updated_html(): string
    {
        $html = '';
        foreach ($this->document->getElementsByTagName('body')->item(0)->childNodes as $node) $html .= $this->document->saveHTML($node);
        return $html;
    }
}

function add_filter(string $hook, Closure $callback): void { $GLOBALS['postContentFilter'] = $callback; }

$compiler = new ArtifactCompiler();
$cases = array(
    'single' => array(false, false, false, false),
    'devices' => array(true, false, false, false),
    'single + leaf' => array(false, true, false, false),
    'devices + leaf' => array(true, true, false, false),
    'devices + article anchors' => array(true, true, false, false),
    'different device bodies' => array(true, true, true, false),
    'devices + sidebar form' => array(true, true, false, true),
);
foreach ($cases as $case => [$devices, $leaf, $differentBodies, $form]) {
    $files = array('index.html' => '<h1>Journal</h1>');
    foreach (array('alpha', 'beta', 'gamma') as $i => $slug) {
        $title = ucfirst($slug) . ' story';
        $date = '2026-01-0' . ($i + 1);
        $files['index.html'] .= '<a href="/' . $slug . '.html">' . $title . '</a>';
        $chrome = '<header><p>Journal header</p></header><main><article class="post-column"><h1 class="post-title">' . $title . '</h1><time datetime="' . $date . '">' . $date . '</time><div class="entry"><p>Intro for ' . $slug . '</p><p>Middle for ' . $slug . '</p><p>End for ' . $slug . '</p></div>' . ($leaf ? '<div class="actions"><button type="button" id="like-' . $slug . '">Like</button></div>' : '') . '</article><aside class="journal-sidebar"><p>About the journal</p></aside></main><footer><p>Journal footer</p></footer>';
        if ('devices + article anchors' === $case) {
            $chrome = str_replace('<p>Middle for ', '<h2 id="prompt-1" data-blocks-engine-capture-responsive-fragment="prompt-1">Prompt one</h2><p><a href="#prompt-1">Jump to prompt</a></p><input id="prompt-control" required><p>Middle for ', $chrome);
        }
        if ($form) $chrome = str_replace('</aside>', '<form name="contact-form"><label>Email <input name="email" type="email"></label><button type="submit">Send</button></form></aside>', $chrome);
        if ('devices + leaf' === $case) {
            // The share trigger precedes the label row in the flex layout.
            $chrome = str_replace('</article>', '<div class="post-bottom"><div class="post-footer"><p class="post-footer-line-2">Article labels</p></div><div class="post-share-buttons post-share-buttons-bottom"><button type="button" id="share-' . $slug . '" class="sharing-button" aria-label="Share">Share</button><div class="share-buttons-container" hidden><p>Sharing options</p></div></div></div></article>', $chrome);
        }
        $capture = '';
        $profiles = 'devices + article anchors' === $case && 1 === $i ? array('mobile', 'desktop') : array('desktop', 'mobile');
        foreach ($profiles as $profile) {
            $copy = $differentBodies && 'mobile' === $profile ? str_replace('Middle for ', 'Mobile-only middle for ', $chrome) : $chrome;
            if ('devices + article anchors' === $case && 'mobile' === $profile) {
                $copy = str_replace(array('id="prompt-1"', 'id="prompt-control"'), array('id="prompt-1--data-blocks-engine-capture-mobile"', 'id="prompt-control--data-blocks-engine-capture-mobile"'), $copy);
            }
            $capture .= '<div class="data-blocks-engine-capture-' . $profile . '-document" data-blocks-engine-capture-device-document="' . $profile . '" data-blocks-engine-capture-document-scope="">' . $copy . '</div>';
        }
        $style = 'devices + leaf' === $case ? '<style>.post-column{max-width:' . (800 + $i) . 'px}.post-bottom{display:flex}.post-footer{order:1;flex:1}.post-share-buttons-bottom{margin-right:16px}.sharing-button{width:24px;padding:0}</style>' : '';
        $files[$slug . '.html'] = '<!doctype html><html><head>' . $style . '<title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body>' . ($devices ? $capture : $chrome) . '</body></html>';
    }
    $plan = $compiler->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $fallbacks = array_column(array_filter($plan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_post_device_chrome_retained' === $row['code']), null, 'source_path');
    // Read each template as it renders: chrome several article templates
    // repeat is stored in a part they reference.
    $articleChrome = array();
    foreach ($plan['template_parts'] as $part) if (str_starts_with($part['slug'], 'article-chrome')) $articleChrome['<!-- wp:template-part {"slug":"' . $part['slug'] . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->'] = $part['canonical_block_markup'];
    $templates = array_map(static fn(string $markup): string => strtr($markup, $articleChrome), $templates);
    $single = $templates['single'];
    $assert = static function (bool $condition, string $message) use ($case): void {
        if (!$condition) throw new RuntimeException($case . ': ' . $message);
    };
    $assert(str_contains($single, '<!-- wp:post-title') && str_contains($single, '<!-- wp:post-date') && str_contains($single, 'post-column'), 'single keeps the title, date and article column');
    $assert(2 === substr_count($single, '<!-- wp:template-part'), 'single keeps the shared header and footer');
    $assert(str_contains($single, 'journal-sidebar'), 'single keeps the sidebar');
    $posts = array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
    $assert(3 === count($posts), 'all articles import as posts');
    if ('devices + leaf' === $case) {
        $assert(1 === preg_match('/post-footer-line-2.*?<button\b[^>]*>\s*Share\s*<\/button>/s', $single), 'the authored footer keeps the share button that gives the label row its inset');
        $deliveries = ThemeBootstrap::stylesheetDelivery($plan['assets'], $plan['pages'], $plan['theme']['document_roots'] ?? array())['enqueues'];
        $template = array_column($posts, 'route_template', 'source_path')['alpha.html'];
        $assert('single' !== $template, 'the representative still uses its imported template');
        $representative = array_filter($deliveries, static fn(array $row): bool => 'alpha.html' === $row['route']);
        $assert(array() !== $representative, 'the representative has route stylesheets');
        foreach ($representative as $row) {
            $assert(str_contains($row['condition'], "'' === get_page_template_slug( get_queried_object_id() )"), 'the representative’s route stylesheet also loads for unpinned posts');
            $assert(str_contains($row['condition'], "'" . $template . "' === get_page_template_slug( get_queried_object_id() )"), 'the representative’s route stylesheet still loads for its imported template');
        }
        $bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
        $assert(str_contains($bootstrap, "['kind'=>'post_template','template'=>'single']"), 'the editor publishes a stylesheet scope for single');
    }
    if ($form) {
        $units = array_merge($plan['pages'], $plan['templates'], $plan['template_parts'], $plan['synced_patterns'] ?? array());
        $units = array_filter($units, static fn(array $unit): bool => isset($unit['source_path']));
        $documents = array_column($units, 'canonical_block_markup', 'source_path');
        $assert(count($units) === count($documents), 'every document has a distinct source path');
        $forms = array();
        foreach (BindingAnchors::anchoredDeclarations($plan, $plan['runtime_records'] ?? array(), $plan['runtime_entity_records'] ?? array()) as $declaration) {
            foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
                $source = $binding['source_path'];
                $assert(isset($documents[$source]) && substr_count($documents[$source], $binding['search_block_markup']) >= $binding['occurrence'], 'binding has its declared occurrence in its owning document');
                if ('form' === $binding['role']) {
                    $assert(BindingAnchors::positionMatches($binding['position'], new BlockMarkupIndex($documents[$source]), $binding['search_block_markup']), 'the form binding has an exact block position');
                    $forms[$source][$binding['position']['offset']] = true;
                }
            }
        }
        $formTemplates = array_merge(array('single'), array_column($posts, 'route_template'));
        foreach ($formTemplates as $slug) {
            $assert(2 === count($forms['wordpress-site-plan/templates/' . $slug . '.html'] ?? array()), 'both device forms bind to ' . $slug);
        }
    }
    if ($devices && $leaf) {
        $assert(2 === substr_count($single, '<!-- wp:post-content'), 'both device copies have a body slot in the hierarchy template');
        $assert(!str_contains($single, 'like-'), 'authored posts do not inherit a captured post’s control');
    }
    if ('devices + article anchors' === $case) {
        $bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
        $assert(1 === preg_match("~^add_filter\\( 'render_block_core/post-content',.*?^\\}, 10, 2 \\);~ms", $bootstrap, $filter), 'the plan emits a post-content render filter');
        eval($filter[0]);
        $render = $GLOBALS['postContentFilter'];
    }
    foreach ($posts as $post) {
        $body = $post['canonical_block_markup'];
        $slug = basename($post['source_path'], '.html');
        if ($differentBodies) {
            $assert(str_contains($body, 'Mobile-only middle for ' . $slug) && str_contains($body, '>Middle for ' . $slug), 'both distinct bodies survive');
            $assert(!str_contains($templates[$post['route_template']], '<!-- wp:post-title'), 'retained captures still use their original frame');
            $diagnostic = $fallbacks[$post['source_path']] ?? array();
            $assert('page' === ($diagnostic['unit'] ?? null) && 'distinct_device_bodies' === ($diagnostic['reason_code'] ?? null), 'each retained post reports why device factoring was declined');
            continue;
        }
        $assert(!isset($fallbacks[$post['source_path']]), 'factored posts do not report a device fallback');
        $assert(!str_contains($body, '<h1') && str_contains($body, 'End for ' . $slug), 'post content keeps the article without the title');
        if ('devices + article anchors' === $case) {
            $assert(str_contains($body, '<h2') && str_contains($body, 'id="prompt-1"') && str_contains($body, 'href="#prompt-1"') && str_contains($body, '"anchor":"prompt-1"'), 'the editable body keeps the desktop heading and fragment link');
            $assert(1 === preg_match('/<input\b[^>]*\bid="prompt-control"[^>]*\srequired\b[^>]*>/', $body), 'the editable body keeps the required control');
            $assert(!str_contains($body, 'data-blocks-engine-capture-mobile'), 'the editable body has no mobile-suffixed anchors');
            $assert('single' !== $post['route_template'] && !str_contains($templates[$post['route_template']], 'Prompt one'), 'the imported template owns the chrome, not the article heading');
        }
        if (!$devices || !$leaf) continue;
        $assert(1 === substr_count($body, 'Intro for ' . $slug) && !str_contains($body, 'like-'), 'one editable body with no per-post controls');
        $template = $templates[$post['route_template'] ?? 'single'];
        if ('devices + article anchors' === $case) {
            foreach (array($template, $single) as $design) {
                foreach ((new BlockMarkupIndex($design))->topLevel() as $range) {
                    $copy = substr($design, $range['offset'], $range['length']);
                    if (!preg_match('/data-blocks-engine-capture-(desktop|mobile)-document/', $copy, $device)) continue;
                    $assert(1 === preg_match('/<!-- wp:post-content (\{.*?\}) \/-->/', $copy, $slot), 'each device has a body slot');
                    $rendered = $render('<div class="wp-block-post-content"><h2 id="prompt-1" data-blocks-engine-capture-responsive-fragment="prompt-1">Prompt one</h2><p><a href="#prompt-1">Jump to prompt</a></p></div>', array('attrs' => json_decode($slot[1], true)));
                    $id = 'prompt-1' . ('mobile' === $device[1] ? '--data-blocks-engine-capture-mobile' : '');
                    $assert(str_contains($rendered, 'id="' . $id . '"'), 'the ' . $device[1] . ' slot renders its own fragment ID');
                    $assert(str_contains($rendered, 'href="#prompt-1"') && str_contains($rendered, 'data-blocks-engine-capture-responsive-fragment="prompt-1"'), 'both copies keep the shared fragment runtime contract');
                    $assert(!str_contains($rendered, 'wp-block-post-content'), 'device slots remain wrapperless');
                }
            }
        }
        $copies = 0;
        foreach ((new BlockMarkupIndex($template))->topLevel() as $range) {
            $copy = substr($template, $range['offset'], $range['length']);
            if (!preg_match('/data-blocks-engine-capture-(desktop|mobile)-document/', $copy, $match)) continue;
            ++$copies;
            $title = strpos($copy, '<!-- wp:post-title');
            $date = strpos($copy, '<!-- wp:post-date');
            $content = strpos($copy, '<!-- wp:post-content');
            $assert(false !== $title && false !== $date && false !== $content && $title < $date && $date < $content, 'each capture binds the title, date and body in order');
            $anchor = 'like-' . $slug . ('mobile' === $match[1] ? '--data-blocks-engine-capture-mobile' : '');
            $assert(str_contains($copy, 'id="' . $anchor . '"'), 'the capture keeps its original control anchor');
        }
        $assert(2 === $copies, 'each imported template preserves both device documents');
    }
    if ($devices && $leaf) $assert(!in_array('wordpress_site_plan_post_chrome_order_retained', array_column($plan['diagnostics'], 'code'), true), 'no order-retained fallback for factored documents');
}
echo "post chrome device documents: passed\n";
