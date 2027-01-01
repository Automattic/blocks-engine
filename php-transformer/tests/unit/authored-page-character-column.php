<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Two landing pages share an inset, font-relative introduction. The raw
// uploaded files have no box tree from which to get its pixel width.
foreach (array('40ch', '480px') as $cap) {
    $css = 'body,h1,p{margin:0}body{font-family:monospace}.intro{padding:0 clamp(16px,4vw,64px)}.intro p{font-size:20px;max-width:' . $cap . '}';
    $document = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $document('Home', '<h1>Home</h1>'),
        'visits.html' => $document('Visits', '<section class="intro"><h1>Visits</h1><p>Reserve your place on a guided tour of the greenhouse.</p></section>'),
        'classes.html' => $document('Classes', '<section class="intro"><h1>Classes</h1><p>Learn to raise seedlings and care for indoor plants.</p></section>'),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $authored = $templates['authored-page'] ?? '';
    $expected = '40ch' === $cap
        ? array('margin-left:clamp(16px,', ',57.6px)', ' - 40ch))', 'font-size:20px', 'wp:post-title', 'wp:post-content')
        : array('margin-left:clamp(16px,', ',57.6px)', ',902.4px)', 'wp:post-title', 'wp:post-content');
    foreach ($expected as $needle) {
        if (!str_contains($authored, $needle)) throw new RuntimeException("{$cap}: expected {$needle} in {$authored}");
    }
    if ('480px' === $cap && str_contains($authored, 'font-size:20px')) throw new RuntimeException('A pixel column does not need font-relative sizing.');
}

echo "authored-page-character-column: passed\n";
