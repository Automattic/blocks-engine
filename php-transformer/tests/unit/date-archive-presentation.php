<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use PHPUnit\Framework\Assert;

$header = '<header><nav><a href="/">Field Journal</a></nav></header>';
$footer = '<footer><p>Field Journal footer</p></footer>';
$wrap = static fn(string $main): string => '<div class="site-frame">' . $header . '<main>' . $main . '</main>' . $footer . '</div>';
$files = array('index.html' => $wrap('<h1>Home</h1>'));
$cards = '';
foreach (array('two' => '2026-12-02', 'one' => '2026-12-01') as $slug => $date) {
    $title = 'Field report ' . $slug;
    $dateMarkup = ' datetime="' . $date . 'T12:00:00Z">' . $date . '</time>';
    $time = '<time' . $dateMarkup;
    $cards .= '<article class="card"><h2><a href="/posts/' . $slug . '/">' . $title . '</a></h2>' . $time . '</article>';
    $files['posts/' . $slug . '/index.html'] = $wrap('<article itemscope itemtype="https://schema.org/BlogPosting"><h1 itemprop="headline">' . $title . '</h1><time itemprop="datePublished"' . $dateMarkup . '<p>Full report ' . $slug . '.</p><a href="/tag/field-notes/">Field Notes</a></article>');
}
$files['tag/field-notes/index.html'] = $wrap('<h1>Field Notes</h1><section>' . $cards . '</section>');
$files['2026/12/index.html'] = $wrap('<h1>December dispatches</h1><section>' . $cards . '</section>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

Assert::assertArrayHasKey('presentation_markup', $plan['date_archives'][0]['archive']);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$dateSlug = 'date-2026-12';
Assert::assertArrayHasKey($dateSlug, $templates);
Assert::assertSame($templates[$dateSlug], $plan['date_archives'][0]['archive']['presentation_markup']);
Assert::assertContains('templates/' . $dateSlug . '.html', array_column($plan['writes'], 'target_path'));
$templates['archive'] = ThemeTemplates::rendered($plan)['archive'];
Assert::assertStringContainsString('December dispatches', $templates[$dateSlug]);
Assert::assertStringContainsString('"inherit":true', $templates[$dateSlug]);
$parts = array_column($plan['template_parts'], null, 'area');
foreach (array('header', 'footer') as $area) {
    Assert::assertSame('inline_shared_shell', $parts[$area]['placement']['kind']);
    Assert::assertContains('2026/12/index.html', $parts[$area]['placement']['source_paths']);
    $reference = '"slug":"' . $parts[$area]['slug'] . '"';
    foreach (array('tag-field-notes', $dateSlug, 'index', 'archive') as $slug) {
        Assert::assertStringContainsString($reference, $templates[$slug], "$slug references the shared $area");
    }
}
