<?php
declare(strict_types=1);

// Tag archives that print no term label, and whose controls carry each
// document's own engine marker, still prove one design. A tag created after
// the import must render with it, not with the index template.

// @blocks-engine-test own-process
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n"));
        exit(1);
    }
};
$origin = 'https://example-bakery.test';
$compile = static function (array $asides, array $options = array(), array $footers = array(), array $cardAttributes = array(), array $archiveImages = array(), bool $responsive = false) use ($origin): array {
    $header = '<header><nav><a href="/">Home</a><a href="/rye.html">Rye</a></nav></header>';
    $footer = '<footer><p>Baked daily</p></footer>';
    $files = array(array('path' => 'website/index.html', 'content' => $header . '<main><h1>Example bakery</h1></main>' . $footer));
    if ($archiveImages) {
        foreach (array('bread', 'bread-large') as $image) {
            $files[] = array('path' => 'website/media/' . $image . '.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="200"><rect width="320" height="200" fill="wheat"/></svg>');
        }
    }
    $posts = $terms = $cards = array();
    foreach (array(2 => 'Rye', 1 => 'Oat') as $day => $title) {
        $path = '/' . strtolower($title) . '.html';
        $time = '<time datetime="2026-05-0' . $day . 'T12:00:00Z">2026-05-0' . $day . '</time>';
        $posts[] = array('path' => $path, 'kind' => 'post', 'permalink' => $origin . $path, 'published' => '2026-05-0' . $day . 'T12:00:00Z', 'title' => $title, 'terms' => array_keys($asides));
        $first = $title . ' rests overnight.';
        $body = $archiveImages ? '<p>' . $first . '</p><p>Slice once cooled and serve warm.</p>' : '<p>Notes on a loaf.</p>';
        $excerpt = $first . ' Slice once cooled…';
        $snippet = $archiveImages ? '<p>' . $excerpt . '</p>' : '';
        $head = $archiveImages ? '<head><meta name="description" content="' . $excerpt . '"></head>' : '';
        $files[] = array('path' => 'website' . $path, 'content' => $head . $header . '<main><article><h1>' . $title . '</h1>' . $time . $body . '</article></main>' . $footer);
        $cards[] = '<article><h2><a href="' . $path . '">' . $title . '</a></h2>' . $time . $snippet . '</article>';
    }
    foreach ($asides as $name => $aside) {
        $route = '/labels/' . strtolower($name);
        // Each capture's own sheet styles the control, so each marks it differently.
        $style = '<style>.frame{width:980px;margin:0 auto}button.share{padding:3px;color:#123456}main > button.share:hover{outline-offset:' . strlen($name) . 'px}</style>';
        $listing = str_replace('<article>', '<article' . ($cardAttributes[$name] ?? '') . '>', implode('', $cards));
        $listing = $responsive
            ? '<section class="narrow-feed" ' . CaptureEvidence::DEVICE_ONLY . '="mobile">' . $listing . '</section>'
                . '<section class="wide-feed" ' . CaptureEvidence::DEVICE_HIDE . '="mobile">' . $listing . '</section>'
            : '<section>' . $listing . '</section>';
        $files[] = array('path' => 'website' . $route . '/index.html', 'content' => '<html><head><title>' . $name . '</title>' . $style . '</head><body>' . $header . '<main class="frame"><p>Fresh from the oven.</p>' . ($archiveImages[$name] ?? '') . $listing . '<button type="button" class="share">Share</button>' . $aside . '</main>' . ($footers[$name] ?? $footer) . '</body></html>');
        $terms[] = array('path' => $route . '/index.html', 'kind' => 'term-archive', 'sourceUrl' => $origin . $route, 'name' => $name);
    }
    $index = json_encode(array('schema' => 'capture/content-index/v1', 'posts' => $posts, 'terms' => $terms), JSON_THROW_ON_ERROR);
    return (new ArtifactCompiler())->compile($options + array('entrypoint' => 'website/index.html', 'files' => withContentIndex($files, $index)))->toWordPressSitePlanView()['wordpress_site_plan'];
};

$asides = array('Rustic' => '', 'Wholemeal' => '', 'Festive' => '<aside><p>Order early</p></aside>');
$plan = $compile($asides);
$templates = array_column($plan['templates'], null, 'slug');
$tags = array_values(array_filter(array_keys($templates), static fn(string $slug): bool => str_starts_with($slug, 'tag')));
$assert(array('tag', 'tag-wholemeal', 'tag-festive') === $tags, 'unlabelled archives of one design provide the template of a new tag, and every other archive keeps its own', $tags);
$markup = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(str_contains($markup['tag'], '"inherit":true') && str_contains($markup['tag'], 'class="wp-block-group frame"') && !str_contains($markup['tag'], 'Order early'), 'the tag template is the shared captured listing', $markup['tag']);
$assert(EngineMarker::all($markup['tag']) !== EngineMarker::all($markup['tag-wholemeal']), 'the captures carry different control markers, which their own stylesheets name');
$assert(array('rustic') === array_column($templates['tag']['shared_tag_archives'], 'slug'), 'only the capture whose markup is emitted folds into the tag template', $templates['tag']['shared_tag_archives']);
WordPressSitePlan::assertValid($plan);

// The shared template stays valid once its listing class has its published name.
$plan = $compile($asides, array('class_namespace' => 'example-bakery'));
$assert(!in_array('wordpress_site_plan_class_publish_skipped', array_column($plan['diagnostics'], 'code'), true) && isset($plan['published_class_names']), 'a plan with a shared tag template publishes its class names');
$assert(in_array('tag', array_column($plan['templates'], 'slug'), true), 'the published plan keeps the tag template');
WordPressSitePlan::assertValid($plan);

// Archives whose designs differ prove no design for another tag.
$plan = $compile(array('Rustic' => '<aside><p>Baked at dawn</p></aside>', 'Festive' => '<aside><p>Order early</p></aside>'));
$slugs = array_column($plan['templates'], 'slug');
$assert(!in_array('tag', $slugs, true) && in_array('tag-rustic', $slugs, true) && in_array('tag-festive', $slugs, true), 'distinct designs share nothing', $slugs);
WordPressSitePlan::assertValid($plan);

// A capture whose footer differs lists its posts in the same design. A new tag
// gets that design with the footer the rest of the site has.
$plan = $compile(array('Rustic' => '', 'Wholemeal' => ''), array(), array('Rustic' => '<footer><p>Baked daily</p><p>Closed on Monday</p></footer>'));
$templates = array_column($plan['templates'], null, 'slug');
$assert(isset($templates['tag'], $templates['tag-rustic']) && !isset($templates['tag-wholemeal']), 'archives that differ only in the site footer provide the template of a new tag', array_keys($templates));
$assert(array('wholemeal') === array_column($templates['tag']['shared_tag_archives'], 'slug') && str_contains($templates['tag']['canonical_block_markup'], '"slug":"footer"'), 'a new tag has the footer of the site', $templates['tag']['canonical_block_markup']);
WordPressSitePlan::assertValid($plan);

// The same listing design can carry extra device observations on one route.
// These must not prevent a fallback or overwrite the observed archive's card.
$device = ' ' . CaptureEvidence::DEVICE_INLINE . '="' . htmlspecialchars('{"tablet":"max-width: 36rem"}', ENT_QUOTES) . '"';
$plan = $compile(array('Rustic' => '', 'Wholemeal' => ''), array(), array(), array('Wholemeal' => $device));
$templates = array_column($plan['templates'], null, 'slug');
$assert(isset($templates['tag'], $templates['tag-wholemeal']) && str_contains($templates['tag-wholemeal']['canonical_block_markup'], CaptureEvidence::DEVICE_INLINE), 'device observations in a listing card do not block a tag fallback or disappear from the route override', array_keys($templates));
WordPressSitePlan::assertValid($plan);

// Captures can select different density candidates for the same image in
// the archive frame, outside the listing card.
$image = static fn(string $src): string => '<a href="/rye.html"><img src="/media/' . $src . '.svg" srcset="/media/bread.svg 1x, /media/bread-large.svg 2x" width="320" height="200" alt="A loaf on a board"></a>';
$plan = $compile(array('Rustic' => '', 'Wholemeal' => ''), array(), array(), array(), array('Rustic' => $image('bread'), 'Wholemeal' => $image('bread-large')));
$templates = array_column($plan['templates'], null, 'slug');
$assert(isset($templates['tag'], $templates['tag-wholemeal']), 'different sampled density candidates for the same archive image still prove a tag fallback', array_keys($templates));
$tokens = array_column($plan['reference_tokens'], 'token', 'source_path');
$excerpt = '~<!-- wp:post-excerpt \{[^\n]*"excerptLength":([1-9][0-9]*)[^\n]* /-->~';
$rendered = ThemeTemplates::rendered($plan);
$assert(1 === preg_match($excerpt, $rendered['tag-wholemeal'], $captured), 'the archive card has a captured excerpt length');
$assert(1 === preg_match($excerpt, $rendered['tag'], $fallback) && $captured[1] === $fallback[1], 'matching a representative must not strip its captured card excerpt length');
foreach (array('tag' => 'bread', 'tag-wholemeal' => 'bread-large') as $slug => $selected) {
    $token = $tokens['website/media/' . $selected . '.svg'];
    $assert(str_contains($templates[$slug]['canonical_block_markup'], 'src="{{wordpress-site-plan:asset:' . $token . '}}"'), 'comparison does not rewrite either selected image');
}
WordPressSitePlan::assertValid($plan);

// New tags must inherit both device layouts of the common archive design.
$plan = $compile($asides, responsive: true);
$markup = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(2 === substr_count($markup['tag-wholemeal'] ?? '', '"inherit":true'), 'the captured archive retains two live queries');
$fallback = $markup['tag'] ?? '';
$assert(2 === substr_count($fallback, '"inherit":true') && str_contains($fallback, 'narrow-feed') && str_contains($fallback, 'wide-feed'), 'new tags get the shared responsive layout with both live queries');
WordPressSitePlan::assertValid($plan);

fwrite(STDOUT, "unlabelled tag archive template: passed\n");
