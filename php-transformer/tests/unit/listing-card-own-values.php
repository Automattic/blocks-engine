<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingExcerptProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Each post in a listing's loop shows its own card text (#9864): the author's
// name is a dynamic block when the cards name their posts' proven authors and
// is bound per post otherwise, posts shown only on /page/2/ get their values
// from that capture, and a short cut of the body is the post's excerpt.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
$body = static fn(int $n): string => 'Opening words of article ' . $n . ' that tell a reader what this piece covers and why it matters to them.';
$cut = static fn(int $n): string => 'Opening words of article ' . $n . ' that tell a reader what…';
$label = static fn(int $n): string => 'Volume ' . $n . ' and more…';
$two = array(1 => 'Bo Diaz', 'Ann Lee', 'Ann Lee', 'Bo Diaz', 'Ann Lee');
$one = array_fill(1, 5, 'Ann Lee');
$plain = static fn(string $name): string => 'By: ' . $name;
$linked = static fn(string $name): string => 'By: <a rel="author" href="/people/' . strtolower(strtok($name, ' ')) . '/">' . $name . '</a>';
$rows = array(
    // Authors on the cards, authors the posts declare, byline, card text, posts on the first page, author block, excerpt.
    'two authors' => array($two, $two, $plain, $cut, 3, true, true),
    'one author' => array($one, $one, $plain, $cut, 3, true, true),
    'linked names' => array($two, $two, $linked, $cut, 3, true, true),
    'a lone card on the last page' => array($two, $two, $plain, $label, 4, true, false),
    'names of no known author' => array($two, array(), $plain, $label, 3, false, false),
    'names other than the known authors' => array($two, array_reverse(array_combine(range(5, 1), $two), true), $plain, $label, 3, false, false),
    'an unknown name only on page 2' => array(array(1 => 'Bo Diaz', 'Bo Diaz', 'Ann Lee', 'Ann Lee', 'Ann Lee'), array(), $plain, $label, 3, false, false),
);
foreach ($rows as $name => [$printed, $declared, $byline, $text, $perPage, $authorBlock, $excerpt]) {
    $card = static fn(int $n): string => '<article class="entry"><a href="/news/post-' . $n . '/"><img src="/img/' . $n . '.png" alt=""></a><h2><a href="/news/post-' . $n . '/">Post ' . $n . '</a></h2><div class="meta"><span class="author">' . $byline($printed[$n]) . '</span> | <span class="date">March ' . $n . ', 2026</span></div><p class="summary">' . $text($n) . '</p></article>';
    $list = static fn(array $numbers): string => '<main><h1>News</h1><section>' . implode('', array_map($card, $numbers)) . '</section><ul class="pager"><li><a href="/news/">1</a></li><li><a href="/news/page/2/">2</a></li></ul></main>';
    $files = array(
        'index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>',
        'news/index.html' => $list(range(5, 6 - $perPage)),
        'news/page/2/index.html' => $list(range(5 - $perPage, 1)),
    );
    for ($n = 1; $n <= 5; ++$n) {
        $author = $declared[$n] ?? null;
        $files['img/' . $n . '.png'] = $png . $n;
        $files['news/post-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article">' . (null === $author ? '' : '<meta name="author" content="' . $author . '">') . '<meta property="article:published_time" content="2026-03-0' . $n . 'T00:00:00Z"></head><body><main><h1>Post ' . $n . '</h1>' . (null === $author ? '' : '<div class="meta"><span class="author">' . $byline($author) . '</span> | <span class="date">March ' . $n . ', 2026</span></div>') . '<p>' . $body($n) . '</p><p>Closing paragraph ' . $n . '.</p></main></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $assert(count(array_unique($declared)) === count($plan['author_entities']), $name . ': known authors');
    $pages = array_column($plan['pages'], null, 'source_path');
    $markup = $pages['news/index.html']['canonical_block_markup'];
    $assert(str_contains($markup, 'wp:query ') && 1 === substr_count($markup, 'wp:post-title') && 1 === substr_count($markup, 'wp:post-date'), $name . ': listing loop with one card template');
    $assert($authorBlock === str_contains($markup, 'wp:post-author-name'), $name . ': author block only for proven authors');
    if ($authorBlock) {
        $assert(!preg_match('/Ann Lee|Bo Diaz/', $markup), $name . ': no literal author name');
        $assert(1 === preg_match('~By:\x{A0}</mark></p><!-- /wp:paragraph --><!-- wp:post-author-name [^>]*/--><!-- wp:paragraph [^>]*--><p[^>]*>\x{A0}\|\x{A0}</p><!-- /wp:paragraph --><!-- wp:post-date ~u', $markup), $name . ': prefix and separator kept around the name');
    }
    preg_match_all('/"key":"(blocks_engine_listing_labels_[0-9a-f]+)"/', $markup, $keys);
    $assert(count($keys[1]) === ($authorBlock ? 0 : 1) + ($excerpt ? 0 : 1), $name . ': bound card texts');
    $assert($excerpt === str_contains($markup, 'wp:post-excerpt'), $name . ': excerpt block only for a cut of the body');
    for ($n = 1; $n <= 5; ++$n) {
        $metadata = $pages['news/post-' . $n . '/index.html']['metadata'];
        $values = array_map(static fn(string $key): ?string => isset($metadata['post_meta'][$key]) ? trim(strip_tags($metadata['post_meta'][$key])) : null, $keys[1]);
        $expected = array_merge($authorBlock ? array() : array('By: ' . $printed[$n] . " |\u{A0}"), $excerpt ? array() : array($text($n)));
        $assert($expected === $values, $name . ': post ' . $n . ' has its own card values: ' . json_encode($values));
        $assert(($excerpt ? $cut($n) : null) === ($metadata['excerpt'] ?? null) && ($excerpt ? $cut($n) : null) === ($metadata['post_meta'][ListingExcerptProjection::META_KEY] ?? null), $name . ': post ' . $n . ' excerpt');
        $assert(isset($metadata['featured_image']), $name . ': post ' . $n . ' has its own card image');
    }
}
fwrite(STDOUT, "listing-card-own-values: passed\n");
