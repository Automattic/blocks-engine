<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$bundle = static function (string $directory): array {
    $files = array();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        $files[substr($path, strlen($directory) + 1)] = file_get_contents($path);
    }
    ksort($files);
    return array('entrypoint' => 'index.html', 'files' => array_map(static fn (string $path, string $content): array => compact('path', 'content'), array_keys($files), array_values($files)));
};
$plan = static fn ($result): array => $result->toWordPressSitePlanView()['wordpress_site_plan'] ?? array();
$entry = static function (array $plan): string {
    foreach ($plan['pages'] ?? array() as $page) if ('index.html' === $page['source_path']) return $page['canonical_block_markup'];
    return '';
};
$runtime = new Runtime();
$roundTrip = static function (string $markup) use ($runtime, $assert): void {
    $blocks = $runtime->parseBlocks($markup);
    $assert($markup === $runtime->serializeBlocks($blocks), 'The parser preserves the serialized block tree and literal pieces.');
    $assert($blocks === $runtime->parseBlocks($runtime->serializeBlocks($blocks)), 'Parse–serialize–parse preserves the tree.');
    $index = new BlockMarkupIndex($markup);
    foreach ($index->ranges() as $range) {
        $parent = $index->parent($range);
        if (null !== $parent && '<!-- wp:heading' === substr($markup, $range['offset'], 15)
            && '<!-- wp:html -->' === substr($markup, $parent['offset'], 16)) return;
    }
    throw new RuntimeException('The index can find an editable heading inside the HTML layout.');
};

$fixtures = dirname(__DIR__, 3) . '/fixtures';
$compiler = new ArtifactCompiler(layout: 'html');
$native = new ArtifactCompiler();
$corpus = array();
foreach (array('10-nonprofit', '12-portfolio') as $design) {
    $artifact = $bundle($fixtures . '/websites/' . $design);
    $artifact['files'] = array_values(array_filter($artifact['files'], static fn (array $file): bool => 'fixture.json' !== $file['path']));
    $corpus[] = $native->compile($artifact)->toArray()['serialized_blocks'];
}
$assert('8d64624242c70bdcab6f571168a5cdfecae7bcbfe9fcdc95c987612501ac5cb7' === hash('sha256', serialize($corpus)), 'Native mode keeps the corpus fixture markup byte for byte.');

foreach (array('chatgpt-06' => '<main class="wrap">', 'claude-04' => '<div class="hero-copy">') as $design => $layout) {
    $artifact = $bundle($fixtures . '/generated-sites/' . $design);
    // The staged transport hashes JSON payloads; inline binary assets must be encoded.
    foreach ($artifact['files'] as &$file) {
        if (!mb_check_encoding($file['content'], 'UTF-8')) {
            $file['content'] = base64_encode($file['content']);
            $file['encoding'] = 'base64';
        }
    }
    unset($file);
    $whole = $plan($compiler->compile($artifact));
    $shared = $compiler->prepareShared($artifact);
    $pages = $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared));
    $assert($whole === $plan($compiler->compose($shared, $pages)), $design . ': whole and staged plans match.');
    $markup = $entry($whole);
    $assert(str_contains($markup, $layout) && str_contains($markup, '<section class="hero"'), $design . ': preserves the authored layout and classes.');
    $assert(str_contains($markup, '<!-- wp:paragraph') && str_contains($markup, '{{wordpress-site-plan:asset:'), $design . ': editable text and localized images.');
    $roundTrip($markup);
}

$landing = <<<'HTML'
<!doctype html><html><head><title>Harbor Studio</title><link rel="stylesheet" href="site.css"></head><body>
<header class="site-header"><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>
<main class="page"><section class="hero"><div class="skewed" style="transform:skew(-4deg)"><h1 class="title">Harbor Studio</h1><p class="intro">Make something by the water.</p><svg viewBox="0 0 20 20"><path d="M0 0 L20 20"/></svg></div></section>
<section class="cards"><article class="card"><h2>Workshops</h2><p>Bring a friend.</p><a class="cta" href="about.html">Learn more</a><img class="photo" src="studio.svg" alt="The studio"></article><blockquote class="quote"><p>We loved it.</p></blockquote></section>
<section class="contact" onclick="bad()"><h2>Write to us</h2><form method="get" action="/"><label>Email <input type="email" name="email"></label><button>Send</button></form><a href="javascript:bad()">Unsafe link</a><span class="device-copy" data-blocks-engine-capture-device-hide="mobile">Desk copy</span><!-- wp:fake /--></section></main>
<footer class="site-footer"><p>Harbor Studio</p></footer></body></html>
HTML;
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $landing),
    array('path' => 'about.html', 'content' => '<!doctype html><title>About</title><main><h1>About</h1></main>'),
    array('path' => 'site.css', 'content' => '.hero>.skewed{display:grid}.cards>.card{color:#123456}'),
    array('path' => 'studio.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><rect width="100" height="100"/></svg>'),
));
$result = $compiler->compile($artifact);
$whole = $plan($result);
$markup = $entry($whole);
$assert(str_contains($markup, '<div class="skewed" style="transform:skew(-4deg)">') && str_contains($markup, '<svg ') && str_contains($markup, '<article class="card">') && str_contains($markup, '<blockquote class="wp-block-quote quote">'), 'Preserves the grid, drawing, cards and quote.');
$assert(str_contains($markup, '<h1 class="wp-block-heading title">') && str_contains($markup, '<p class="intro">'), 'Native text keeps the source tags and classes.');
$assert(str_contains($markup, '<a class="cta" href="/about">') && str_contains($markup, '<img class="photo" src="{{wordpress-site-plan:asset:'), 'Preserved links and bare images are localized in place.');
$assert(str_contains($markup, 'class="device-copy blocks-engine-device-hide-mobile"'), 'Raw layout carries the engine’s per-device class on the source element.');
$assert(!str_contains($markup, 'javascript:') && !str_contains($markup, 'onclick=') && !str_contains($markup, 'wp:fake'), 'Preserved markup follows the existing sanitization policy.');
$assert(str_contains($markup, '<!-- wp:custom/authored-native-form') && in_array('footer', array_column($whole['template_parts'], 'area'), true) && str_contains(implode('', array_column($whole['template_parts'], 'canonical_block_markup')), '<!-- wp:navigation'), 'Native form and extracted native chrome.');
$editability = $result->toArray()['source_reports']['editability_report']['metrics'];
$assert(0 < ($editability['html_layout_block_count'] ?? 0), 'The report distinguishes authored layout from fallback HTML.');
$assert(0 < $editability['html_layout_editable_text_characters'] && 1 === $editability['html_layout_picture_count'] && 0 === $editability['html_layout_editable_picture_count'], 'The report sees both editable text and raw pictures.');
$assert(str_contains(implode('', array_column($whole['assets'], 'content')), '.hero>.skewed{display:grid}'), 'A stylesheet rule matching raw layout survives trimming.');
$roundTrip($markup);

$shared = $compiler->prepareShared($artifact);
$worker = new ArtifactCompiler(layout: 'html');
$pages = $worker->compilePreparedPages($shared, $worker->preparePages($artifact, $shared));
$assert('html' === $shared['compiler_options']['layout'] && 'html' === reset($pages)['compiler_options']['layout'], 'Layout is recorded in staged receipts.');
$assert($whole === $plan($compiler->compose($shared, $pages)), 'Whole and staged compilation produce an identical plan.');
try {
    $native->compose($shared, $pages);
    throw new RuntimeException('A native compiler must not accept HTML layout receipts.');
} catch (InvalidArgumentException $exception) {
    $assert(str_contains($exception->getMessage(), 'incompatible compiler options'), 'Mixed layout receipts are rejected at compose.');
}
$assert($whole['plan_identity'] !== $plan($native->compile($artifact))['plan_identity'], 'Layout participates in plan identity.');
echo "HTML layout contract passed\n";
