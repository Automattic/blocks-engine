<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A post's heading that becomes the native title keeps its preset colour, font
// and size as block settings. As classes alone, the editor shows none of them.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$style = '<style>body{font:16px/1.5 Arial,sans-serif;color:#222}h1,h2{font-family:Arial,sans-serif}.headline{color:#246813;font-family:Georgia,serif;font-size:40px}</style>';
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<html><head><title>Journal</title>' . $style . '</head><body><main><h1>Journal home</h1><h2>Latest</h2><p>Welcome to the journal.</p></main></body></html>'),
));
foreach (array('first' => '18', 'second' => '19') as $slug => $day) {
    $artifact['files'][] = array('path' => $slug . '.html', 'metadata' => array('post_type' => 'post'),
        'content' => '<html><head><title>Story ' . $slug . '</title><meta property="article:published_time" content="2023-12-' . $day . 'T00:00:00Z">' . $style . '</head><body><main>'
        . '<article><h2 class="headline">Story ' . $slug . '</h2><div class="copy"><h2>Part of ' . $slug . '</h2><p>Lead.</p><h2>Notes on ' . $slug . '</h2><p>Words for ' . $slug . '.</p><p>More words.</p></div></article></main></body></html>');
}
$plan = (new ArtifactCompiler())->compile($artifact)->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['templates'], $plan['template_parts']), 'canonical_block_markup'));
$assert(1 === preg_match('/<!-- wp:post-title (\{[^>]*"className":"headline[^>]*\}) \/-->/', $markup, $match), 'The heading becomes the native title: ' . $markup);
$title = json_decode($match[1], true);
foreach (array('textColor', 'fontFamily', 'fontSize') as $setting) $assert(is_string($title[$setting] ?? null), "The title keeps its {$setting} as a setting: {$match[1]}");
$assert(!str_contains($title['className'], 'has-'), 'WordPress prints the preset classes, so the title does not repeat them: ' . $match[1]);
fwrite(STDOUT, "post-title-heading-presets: ok\n");
