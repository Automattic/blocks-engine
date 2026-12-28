<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A listing whose posts live in another folder becomes a loop only when it and
// its numbered captures, if any, show every post exactly once.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$card = static fn(int $n): string => '<article><h2><a href="/notes/post-' . $n . '/">Entry ' . $n . '</a></h2><p>A short summary.</p></article>';
$pager = '<ul class="pager"><li><a href="/journal/page/2/">2</a></li><li><a href="/journal/page/3/">3</a></li></ul>';
foreach (array(
    'paged listing' => array(array(6, 5), array(array(4, 3), array(2, 1)), true),
    'source order' => array(array(3, 6), array(array(5, 1), array(4, 2)), true),
    'one page' => array(array(6, 5, 4, 3, 2, 1), array(), true),
    'no captures' => array(array(6, 5), array(), false),
    'repeated post' => array(array(6, 5), array(array(5, 3), array(2, 1)), false),
) as $name => [$listed, $captures, $loop]) {
    $files = array(
        'index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>',
        'journal/index.html' => '<main><h1>Journal</h1><section>' . implode('', array_map($card, $listed)) . '</section>' . (6 === count($listed) ? '' : $pager) . '</main>',
    );
    for ($n = 1; $n <= 6; ++$n) {
        $files['notes/post-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta property="article:published_time" content="2026-01-0' . $n . 'T00:00:00Z"></head><body><main><h1>Entry ' . $n . '</h1><p>Independent article content ' . $n . '.</p></main></body></html>';
    }
    foreach ($captures as $index => $capture) {
        $files['journal/page/' . ($index + 2) . '/index.html'] = '<main><h1>Journal</h1><section>' . implode('', array_map($card, $capture)) . '</section>' . $pager . '</main>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $pages = array_column($plan['pages'], null, 'source_path');
    $markup = $pages['journal/index.html']['canonical_block_markup'];
    $assert(count(array_filter($pages, static fn(array $page): bool => 'post' === $page['post_type'])) === 6, $name . ': all posts imported');
    $assert(str_contains($markup, 'wp:query ') === $loop, $name . ': listing loop');
    if ($loop) {
        $assert(str_contains($markup, '"inherit":false') && str_contains($markup, '"perPage":' . count($listed)), $name . ': page-owned query of the listed count');
        // A single page needs a pager once a seventh post is published.
        $assert(str_contains($markup, array() === $captures ? 'wp:query-pagination-next' : 'wp:query-pagination-numbers'), $name . ': native pagination');
        $assert(!preg_match('~href=["\'][^"\']*/journal/page/[23]/?~', $markup), $name . ': no folded route links');
        $assert(1 === substr_count($markup, 'wp:post-title'), $name . ': one card template');
    } else {
        $assert(str_contains($markup, '/notes/post-' . $listed[0]) && str_contains($markup, '/notes/post-' . $listed[1]), $name . ': cards kept as captured');
    }
}
fwrite(STDOUT, "listing-sibling-folder-pagination: passed\n");
