<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$clusterArtifact = static function (): array {
    $artifact = array('entrypoint' => 'index.html', 'files' => array(array('path' => 'index.html', 'content' => '<html><head><title>Home</title></head><body><p>Welcome</p></body></html>')));
    foreach (array('en' => 'Read stories', 'fr' => 'Lire les articles', 'en/audio' => 'Read stories') as $section => $label) {
        foreach (array('first', 'second') as $slug) {
            $title = $section . ' ' . $slug;
            $day = 'first' === $slug ? '1' : '2';
            $article = '<h1>' . $title . '</h1><p><time datetime="2024-03-0' . $day . '">March ' . $day . ', 2024</time></p><p>Unique body for ' . $title . '.</p>';
            if ('en' === $section) {
                $image = 'media/' . $slug . '.png';
                $article = str_replace('<p>Unique body', '<div class="lead-media"><img src="/' . $image . '" alt="' . $title . '"></div><p>Unique body', $article);
                $artifact['files'][] = array('path' => $image, 'content' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
            }
            if ('en/audio' === $section) $article = '<div class="episode-layout"><section class="episode-details">' . $article . '</section></div>';
            $artifact['files'][] = array('path' => $section . '/' . $slug . '.html', 'metadata' => array('post_type' => 'post'), 'content' => '<html><head><title>' . $title . '</title><meta property="article:published_time" content="2024-03-0' . $day . 'T00:00:00Z"></head><body><header><a href="/index.html">' . $label . '</a></header><main><article>' . $article . '</article></main><footer><p>Publication footer</p></footer></body></html>');
        }
    }
    return $artifact;
};
$checkClusters = static function (array $artifact, array $options, array $expect, callable $assert): void {
    $plan = (new ArtifactCompiler())->compile($artifact + $options)->toArray()['source_reports']['wordpress_site_plan'] ?? array();
    $assert(array() !== $plan, 'The neutral cluster fixture must produce a valid site plan.');
    WordPressSitePlan::assertValid($plan);
    $templates = array_column($plan['templates'], null, 'slug');
    $bindings = array();
    $defaultPosts = 0;
    foreach ($plan['pages'] as $post) {
        if ('post' !== $post['post_type']) continue;
        $path = $post['source_path'];
        $slug = $post['route_template'] ?? 'single';
        $markup = $templates[$slug]['canonical_block_markup'];
        if ('single' === $slug) {
            ++$defaultPosts;
            $assert(!isset($post['metadata']['post_meta']['_wp_page_template']), $path . ': canonical cluster posts must not be pinned.');
        } else {
            $assert($slug === ($post['metadata']['post_meta']['_wp_page_template'] ?? null), $path . ': different designs retain their explicit template.');
        }
        $assert(str_contains($markup, '<!-- wp:post-title'), 'Every bound template renders its posts\' headline: ' . $path . ' (' . $slug . ')');
        $assert(str_contains($markup, '<!-- wp:post-date'), 'Every bound template renders its posts\' date: ' . $path . ' (' . $slug . ')');
        $assert(!str_contains($post['canonical_block_markup'], '<h1'), $path . ': lifted headlines no longer remain in post content.');
        $episode = str_starts_with($path, 'en/audio/');
        $assert($episode === str_contains($markup, 'episode-layout'), $path . ': each layout retains only its own article wrappers.');
        if ('en' === dirname($path)) $assert('assets/media/' . basename($path, '.html') . '.png' === ($post['metadata']['featured_image']['target_path'] ?? null), $path . ': the lead-image group resolves its own featured asset.');
        $bindings[$path] = $slug;
    }
    $assert($expect['posts'] === count($bindings), 'All six posts survive.');
    $assert($expect['defaultPosts'] === $defaultPosts, 'One complete design cluster owns single, even with multiple shell and article designs.');
    $assert($expect['templates'] === count(array_unique($bindings)), 'Two shell clusters and the distinct article layout render through three templates.');
};

// Singleton layouts compare the same peers. Keep the memo warm across the
// rows so a redundant identity pass or a stale cache key both fail here.
$header = '<!-- wp:paragraph --><p>Site header</p><!-- /wp:paragraph -->';
$post = static fn(string $title): array => array(
    'title' => $title,
    'canonical_block_markup' => $header . '<!-- wp:heading --><h2>' . $title . '</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Body of ' . $title . '</p><!-- /wp:paragraph -->',
);
$peers = array(3 => $post('First'), 7 => $post('Second'), 9 => $post('Third'));
$retitled = $peers;
$retitled[7]['title'] = 'Renamed';
$edited = $peers;
$edited[9]['canonical_block_markup'] .= '<!-- wp:paragraph --><p>Postscript</p><!-- /wp:paragraph -->';
$calls = 0;
$identity = static function (string $markup) use (&$calls): string {
    ++$calls;
    return hash('xxh128', $markup);
};
$chrome = new PostChrome(new ListingQueryLoops('https://example.test', $identity), $identity, static function (array $finding): void {});
$shared = new ReflectionMethod(PostChrome::class, 'sharedIdentities');
$baseline = null;
$checkIdentities = static function (array $input, array $options, array $expect, callable $assert) use ($chrome, $shared, &$calls, &$baseline): void {
    $previousCalls = $calls;
    for ($i = 1; $i <= $options['layouts']; ++$i) {
        $actual = $shared->invoke($chrome, $input);
        if ($expect['reuse']) {
            $assert($baseline === $actual, 'Layout ' . $i . ' yields the same shared identities.');
        }
        foreach ($expect['membership'] ?? array() as $markup => $isShared) {
            $assert($isShared === isset($actual[hash('xxh128', $markup)]), 'Unexpected shared identity for ' . $markup);
        }
        if (null === $baseline) $baseline = $actual;
    }
    $assert($expect['reuse'] ? $previousCalls === $calls : $calls > $previousCalls, $expect['reuse'] ? 'Repeated layouts must not normalize the same evidence again.' : 'Changed evidence must be normalized.');
};

$cases = array(
    'distinct shell and article template clusters' => array($clusterArtifact(), array(), array('posts' => 6, 'defaultPosts' => 2, 'templates' => 3), $checkClusters),
    'initial shared chrome evidence' => array($peers, array('layouts' => 1), array('reuse' => false, 'membership' => array($header => true, '<!-- wp:paragraph --><p>Body of First</p><!-- /wp:paragraph -->' => false)), $checkIdentities),
    'repeated layouts with identical peers' => array($peers, array('layouts' => 20), array('reuse' => true), $checkIdentities),
    'a changed peer title invalidates the cache' => array($retitled, array('layouts' => 1), array('reuse' => false), $checkIdentities),
    'changed peer markup invalidates the cache' => array($edited, array('layouts' => 1), array('reuse' => false), $checkIdentities),
);
foreach ($cases as $case => [$input, $options, $expect, $check]) {
    $check($input, $options, $expect, static fn(bool $condition, string $message) => $assert($condition, $case . ': ' . $message));
}
echo "post chrome template contracts: passed\n";
