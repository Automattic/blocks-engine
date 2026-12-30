<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AuthoredPostColumn;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\BindingAnchors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$cases = array(
    'proven' => array(true, false),
    'ambiguous' => array(false, false),
    'provider form' => array(true, true),
    // Adding the measured layout to the slot used to leave the form's byte
    // position behind, even though the form block itself didn't change.
    'measured provider form' => array(true, true, 'plain'),
    'measured form with navigation' => array(true, true, 'navigation'),
    'measured form with published classes' => array(true, true, 'published'),
);
foreach ($cases as $case => $options) {
    [$proven, $withForm] = $options;
    $variant = $options[2] ?? null;
    $files = array('index.html' => '<h1>Journal</h1>');
    $sidecars = array();
    // Different sections: neither post's route-specific chrome merges into the other's design.
    foreach (array('2026/alpha', '2025/beta') as $i => $path) {
        $slug = basename($path);
        $title = ucfirst($slug) . ' story';
        $date = '2026-01-0' . ($i + 1);
        $body = '<div class="entry-content" id="body-' . $slug . '"><p' . (null === $variant ? '' : ' data-blocks-engine-node-id="copy"') . '>Article for ' . $slug . '</p><p>End for ' . $slug . '</p></div>';
        $files['index.html'] .= '<a href="/' . $path . '.html">' . $title . '</a>';
        $nav = 'navigation' === $variant ? '<nav aria-label="Journal topics"><ul><li><a href="/">Journal</a></li><li><a href="/topics/">Topics</a></li></ul></nav>' : '';
        $class = 'published' === $variant ? ' class="contact"' : '';
        $style = 'published' === $variant ? '<style>.contact{border:2px dashed #116}</style>' : '';
        $chrome = $withForm ? '<div class="actions"><button type="button" id="like-' . $slug . '">Like</button></div><aside><form name="contact-form"' . $class . '><label>Email <input name="email" type="email"></label>' . $nav . '<button type="submit">Send</button></form></aside>' : '';
        $files[$path . '.html'] = '<!doctype html><html><head><title>' . $title . '</title>' . $style . '<script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body><main><article>'
            . ($proven ? '<h1>' . $title . '</h1>' : '') . '<time datetime="' . $date . '">' . $date . '</time>' . $body
            . $chrome . '<ul class="labels"><li>Label ' . $slug . '</li></ul></article></main></body></html>';
        if (null !== $variant) {
            $sidecars[] = box_tree_fixture_sidecar($path . '.html', $files[$path . '.html'], array('copy' => array('box' => array(390, 200, 660, 60))), 'box-tree/' . $slug . '.json', array('desktop' => BOX_TREE_FIXTURE_VIEWPORTS['desktop']));
        }
    }
    if ('navigation' === $variant) $files['topics/index.html'] = '<h1>Topics</h1>';
    if (array() !== $sidecars) {
        $files = array_merge(array_map(static fn(string $path, string $html): array => array('path' => $path, 'kind' => 'html', 'content' => $html), array_keys($files), $files), $sidecars);
    }
    $artifact = array('entrypoint' => 'index.html', 'files' => $files);
    if ('published' === $variant) $artifact['class_namespace'] = 'journal';
    $result = (new ArtifactCompiler())->compile($artifact);
    // Surface the plan validation error if the compiler reported it as a diagnostic.
    $plan = $result->toArray()['source_reports']['wordpress_site_plan'] ?? (new WordPressSitePlan(false))->fromResult($result);
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    if (null !== $variant && (!str_contains($templates['single'], AuthoredPostColumn::MARKER) || !str_contains($templates['single'], '660px'))) {
        throw new RuntimeException($case . ': single must keep the measured post column');
    }
    if ('navigation' === $variant && !str_contains($templates['single'], '<!-- wp:navigation ')) {
        throw new RuntimeException($case . ': single must keep the projected navigation');
    }
    if ('published' === $variant && 'journal-post-content' !== ($plan[ClassPublisher::MAP_KEY]['blocks-engine-frame-content'] ?? null)) {
        throw new RuntimeException($case . ': single must use published classes');
    }
    $posts = array_column($plan['pages'], null, 'source_path');
    foreach (array('2026/alpha', '2025/beta') as $path) {
        $slug = basename($path);
        $post = $posts[$path . '.html'];
        $body = $post['canonical_block_markup'];
        $template = $templates[$post['route_template'] ?? 'single'];
        $assert = static function (bool $condition, string $message) use ($case, $slug): void {
            if (!$condition) throw new RuntimeException($case . '/' . $slug . ': ' . $message);
        };
        $assert('post' === $post['post_type'] && str_contains($body, 'Article for ' . $slug), 'article content remains editable');
        if ($proven) {
            $assert(str_contains($template, '<!-- wp:post-title') && str_contains($template, '<!-- wp:post-date') && 1 === substr_count($template, '<!-- wp:post-content'), 'imported template owns the title, date and body slot');
            $assert(str_contains($template, 'Label ' . $slug) && !str_contains($body, 'Label ') && !str_contains($body, '<h1'), 'route-specific chrome stays outside the article');
            $assert(str_contains($templates['single'], '<!-- wp:post-date'), 'new posts get the same design');
            $assert(!in_array('wordpress_site_plan_post_chrome_order_retained', array_column($plan['diagnostics'], 'code'), true), 'a factored post reports no retained order');
            if ($withForm) {
                $assert(str_contains($template, 'like-' . $slug) && !str_contains($templates['single'], 'like-'), 'only the imported template keeps the route-specific control before the form');
                $assert(!str_contains($body, '<form'), 'the provider form is not part of the editable article');
            }
        } else {
            $assert(str_contains($body, 'Label ' . $slug), 'declined factoring retains the capture');
            $findings = array_filter($plan['diagnostics'], static fn(array $row): bool => ($row['source_path'] ?? null) === $post['source_path'] && 'page' === ($row['unit'] ?? null) && str_starts_with($row['code'], 'wordpress_site_plan_post_chrome_') && !empty($row['reason_code']));
            $assert(array() !== $findings, 'declined factoring reports a page-specific reason');
        }
    }
    if ($withForm) {
        $formTemplates = array('single');
        foreach (array('2026/alpha.html', '2025/beta.html') as $path) $formTemplates[] = $posts[$path]['route_template'];
        $documents = array_column($plan['templates'], 'source_path', 'slug');
        $forms = array();
        foreach (BindingAnchors::anchoredDeclarations($plan, $plan['runtime_records'] ?? array(), $plan['runtime_entity_records'] ?? array()) as $declaration) {
            foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
                if ('form' === $binding['role']) $forms[$binding['source_path']][] = $binding;
            }
        }
        foreach ($formTemplates as $slug) {
            $source = 'wordpress-site-plan/templates/' . $slug . '.html';
            $bindings = $forms[$source] ?? array();
            if (($documents[$slug] ?? null) !== $source || 1 !== count($bindings) || !BindingAnchors::positionMatches($bindings[0]['position'], new BlockMarkupIndex($templates[$slug]), $bindings[0]['search_block_markup'])) {
                throw new RuntimeException('Expected one exact provider form binding in ' . $slug);
            }
        }
    }
}
echo "post chrome single documents: passed\n";
