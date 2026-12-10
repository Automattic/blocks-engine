<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compileTitle = static function (string $title, string $heading): string {
    $files = array(
        array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Site</title></head><body><p>Welcome</p></body></html>'),
        array('path' => 'post/index.html', 'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body><article><h1>' . $heading . '</h1></article></body></html>', 'metadata' => array('post_type' => 'post')),
    );
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['pages'], 'title', 'source_path')['post/index.html'];
};

$title = $compileTitle('Real Title', '<p>Intro paragraph</p>');
if ('Real Title' !== $title) throw new RuntimeException('An unrelated body heading must not replace the document title: ' . $title);

$title = $compileTitle('Real Title – Site', 'Real Title');
if ('Real Title' !== $title) throw new RuntimeException('A corroborated heading still names the post: ' . $title);

echo "post title headline: passed\n";
