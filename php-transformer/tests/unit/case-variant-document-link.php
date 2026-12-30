<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A link and the captured document it names can differ only by letter case: the
// source served both spellings, or a case-insensitive filesystem merged them.
$anchors = static function (array $files): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray();
    foreach ($result['source_reports']['wordpress_site_plan']['pages'] as $page) {
        if ('website/index.html' !== $page['source_path']) continue;
        $dom = new DOMDocument();
        @$dom->loadHTML($page['canonical_block_markup']);
        return array_map(static fn(DOMElement $anchor): string => $anchor->getAttribute('href'), iterator_to_array($dom->getElementsByTagName('a'), false));
    }
    throw new RuntimeException('The entry page is missing from the plan.');
};
$home = static fn(string ...$hrefs): string => '<main><h1>Home</h1><p>' . implode(' and ', array_map(static fn(string $href): string => '<a href="' . $href . '">Read</a>', $hrefs)) . '</p></main>';

$links = $anchors(array(
    'website/index.html' => $home('/guide/index-2.html', '/guide/index.html', 'guide/index-2.html?view=1#top', '/GUIDE/', '/Guide/index-2.html', '/guide/missing.html'),
    'website/Guide/index.html' => '<main><h1>Guide</h1></main>',
    'website/Guide/index-2.html' => '<main><h1>Second guide</h1></main>',
));
$expected = array('/guide/index-2', '/guide', '/guide/index-2?view=1#top', '/guide', '/guide/index-2', '/guide/missing.html');
if ($expected !== $links) throw new RuntimeException('Links must reach the one document whose path differs only by case: ' . json_encode($links, JSON_UNESCAPED_SLASHES));
echo "case-variant-document-link: ok\n";
