<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// A news page lists posts through a query loop whose post template renders
// only the title, date and excerpt. core/post-excerpt prints the excerpt
// through wp_trim_words(), which strips every tag, so the listing carries no
// class from the posts' content: only the classes its own markup spells
// beside what WordPress renders. Its copy of a shared framework sheet then
// leaves out the arms for classes only other routes carry, like every other
// route's copy does. A query loop rendering core/post-content still carries
// the posts' classes, so its copy keeps them (loop signature e0097a4a7dd7:
// the news route of a Tailwind import loaded 16 KB of other routes' rules).
$css = '.lead{font-size:20px}.card-title{font-weight:700}.pull-note{border-left:4px solid #c9a24d}';
for ($i = 0; $i < 90; ++$i) $css .= '.about-only-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}';
$document = static fn(string $source, string $type, string $markup): array => array(
    'source_path' => $source,
    'post_type' => $type,
    'slug' => basename(dirname($source)),
    'route' => array('path' => '/' . dirname($source) . '/'),
    'reconciliation_identity' => $type . ':' . $source,
    'canonical_block_markup' => $markup,
    'document_metadata' => array('root_attributes' => array()),
);
$about = '<!-- wp:paragraph {"className":"lead"} --><p class="lead">About</p><!-- /wp:paragraph -->';
for ($i = 0; $i < 90; ++$i) $about .= '<!-- wp:paragraph {"className":"about-only-' . $i . '"} --><p class="about-only-' . $i . '">Row</p><!-- /wp:paragraph -->';
$listing = static fn(string $inner): string => '<!-- wp:paragraph {"className":"lead"} --><p class="lead">News</p><!-- /wp:paragraph -->'
    . '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","inherit":false}} --><div class="wp-block-query">'
    . '<!-- wp:post-template --><!-- wp:post-title {"className":"card-title"} /-->' . $inner . '<!-- /wp:post-template -->'
    . '</div><!-- /wp:query -->';
$documents = array(
    'about/index.html' => $document('about/index.html', 'page', $about),
    'news/index.html' => $document('news/index.html', 'page', $listing('<!-- wp:post-date /--><!-- wp:post-excerpt {"excerptLength":27} /-->')),
    'journal/index.html' => $document('journal/index.html', 'page', $listing('<!-- wp:post-content /-->')),
    'news/first/index.html' => $document('news/first/index.html', 'post', '<!-- wp:quote {"className":"pull-note"} --><blockquote class="wp-block-quote pull-note"><p>Hi</p></blockquote><!-- /wp:quote -->'),
);
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents)),
));
$shared = '<!-- wp:template-part {"slug":"header"} /-->';
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), $shared);
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$copy = static function (string $source) use ($deliveries, $byTarget): ?string {
    $target = $deliveries[$source] ?? null;
    return is_string($target) && isset($byTarget[$target]) ? (string) $byTarget[$target]['content'] : null;
};

$news = $copy('news/index.html');
$assert(null !== $news, 'The excerpt listing is delivered its own copy of the sheet, not the whole shared sheet');
$assert(!str_contains($news, 'about-only-'), 'The excerpt listing copy leaves out rules for classes only another page carries: ' . substr($news, 0, 200));
$assert(!str_contains($news, '.pull-note'), 'The excerpt listing copy leaves out rules for classes only the posts\' content carries');
$assert(str_contains($news, '.lead{') && str_contains($news, '.card-title{'), 'The excerpt listing copy keeps the rules for its own markup, post template included');
$assert(strlen($news) < strlen($css) / 4, 'The excerpt listing copy is a fraction of the shared sheet: ' . strlen($news) . ' of ' . strlen($css) . ' bytes');

// A listing that renders the posts' content can carry any post's classes: it
// keeps every authored arm.
$journal = $copy('journal/index.html');
$assert(null === $journal || (str_contains($journal, '.pull-note{') && str_contains($journal, '.about-only-7{')), 'A post-content listing keeps the arms of every document it may render');

echo "Route query-excerpt stylesheet delivery passed\n";
