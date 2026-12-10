<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compileTitle = static function (string $head, string $heading): string {
    $files = array(
        array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Site</title></head><body><p>Welcome</p></body></html>'),
        array('path' => 'post/index.html', 'content' => '<!doctype html><html><head>' . $head . '</head><body><article><h1>' . $heading . '</h1></article></body></html>', 'metadata' => array('post_type' => 'post')),
    );
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['pages'], 'title', 'source_path')['post/index.html'];
};
$article = static fn(string $headline): string => '<script type="application/ld+json">' . json_encode(array('@type' => 'BlogPosting', 'mainEntityOfPage' => array('@id' => '/post/'), 'headline' => $headline)) . '</script>';

foreach ( array(
    // A body H1 that contradicts the page's own article headline is content.
    array('<title>Real Title</title>' . $article('Real Title'), '<p>Intro paragraph</p>', 'Real Title'),
    // A visible H1 still names the post over a different SEO title.
    array('<title>SEO Title | Site</title>', 'Visible Headline', 'Visible Headline'),
    array('<title>SEO Title | Site</title>' . $article('Visible Headline'), 'Visible Headline', 'Visible Headline'),
) as [$head, $heading, $expected] ) {
    $title = $compileTitle($head, $heading);
    if ($expected !== $title) throw new RuntimeException("Expected post title {$expected}, got {$title}.");
}
