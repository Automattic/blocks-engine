<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/*
 * A script-free import removes script tags and carries JSON-LD as
 * `metadata.structured_data`. It must decide content as the tagged source does.
 */
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$node = static fn(string $slug, array $fields): array => array('@context' => 'https://schema.org', '@graph' => array(array('@type' => 'WebPage', '@id' => "https://example.test/{$slug}/", 'datePublished' => $fields['page_date'] ?? null), array('mainEntityOfPage' => array('@id' => "https://example.test/{$slug}/")) + $fields));
$pages = array(
    'alpha' => array('Alpha story', $node('alpha', array('@type' => 'BlogPosting', 'headline' => 'Alpha story', 'description' => 'Alpha summary.', 'datePublished' => '2026-03-26T08:30:00+00:00'))),
    'beta' => array('Beta story', $node('beta', array('@type' => 'BlogPosting', 'headline' => 'Beta story', 'datePublished' => '2026-04-08T09:00:00+03:00'))),
    // The article's own headline names the post, not a contradicting H1.
    'gamma' => array('A quoted line', $node('gamma', array('@type' => 'Article', 'headline' => 'Gamma story', 'datePublished' => '2026-05-01T10:00:00+00:00'))),
    'about' => array('About us', array('@context' => 'https://schema.org', '@type' => 'AboutPage', 'name' => 'About us')),
    'news' => array('News', array('@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => 'News')),
);
$files = static function (string $carrier) use ($pages): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Site</title></head><body><main><h1>Site</h1><p>Welcome.</p></main></body></html>'));
    foreach ($pages as $slug => [$heading, $data]) {
        $script = 'metadata' === $carrier ? '' : '<script type="application/ld+json">' . json_encode($data) . '</script>';
        $file = array('path' => "{$slug}/index.html", 'content' => "<!doctype html><html><head><title>{$heading}</title>{$script}</head><body><main><article><h1>{$heading}</h1><p>Body of {$slug}.</p><p>More of {$slug}.</p></article></main></body></html>");
        if ('script' !== $carrier) $file['metadata'] = array('structured_data' => array(array('type' => 'application/ld+json', 'data' => $data)));
        $files[] = $file;
    }
    return array('entrypoint' => 'index.html', 'files' => $files);
};
$decisions = static function (array $artifact, bool $staged): array {
    $compiler = new ArtifactCompiler();
    if ($staged) {
        $shared = $compiler->prepareShared($artifact);
        $result = $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)));
    } else {
        $result = $compiler->compile($artifact);
    }
    $rows = array();
    foreach ($result->toArray()['source_reports']['wordpress_site_plan']['pages'] as $page) {
        $rows[$page['source_path']] = array($page['post_type'], $page['title'], $page['publication_timestamp'] ?? null, $page['metadata']['excerpt'] ?? null, $page['content_decision'] ?? null);
    }
    ksort($rows);
    return $rows;
};
$expected = $decisions($files('script'), false);
foreach (array('alpha' => '2026-03-26T08:30:00Z', 'beta' => '2026-04-08T06:00:00Z', 'gamma' => '2026-05-01T10:00:00Z') as $slug => $date) {
    $assert(array('post', $date) === array($expected["{$slug}/index.html"][0], $expected["{$slug}/index.html"][2]), "{$slug} is a dated post.");
}
$assert('Gamma story' === $expected['gamma/index.html'][1], 'The article headline names the post.');
$assert('page' === $expected['about/index.html'][0] && 'page' === $expected['news/index.html'][0], 'Page types stay pages.');
// `both` is a source that kept its scripts: its metadata repeats them.
foreach (array('metadata', 'both') as $carrier) foreach (array(false, true) as $staged) {
    $actual = $decisions($files($carrier), $staged);
    $assert($expected === $actual, "{$carrier} " . ($staged ? 'staged' : 'one-pass') . ' decides as the scripts do: ' . json_encode($actual));
}
fwrite(STDOUT, "inert-structured-data-content-decisions: ok\n");
