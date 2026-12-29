<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Include syntax invalid for a source page, legacy bytes, CRLF and script must
// all pass through untouched. Nothing in this file is page source.
$document = "<!doctype html>\r\n<!--#include invalid -->\r\n<script>const sample = 'data:application/octet-stream;base64,AAAA';</script><p>\xE9</p>";
$hash = hash('sha256', $document);
$src = '/embedded-documents/' . $hash . '.html';
$path = 'website' . $src;
$target = 'assets/embedded-documents/' . $hash . '.txt';
$marker = CaptureEvidence::EMBEDDED_DOCUMENT;
$sandbox = 'allow-scripts allow-forms allow-popups allow-downloads';
$frame = static fn(string $url, string $attrs = ''): string => '<iframe ' . $marker . ' src="' . $url . '" ' . $attrs . '></iframe>';
$page = '<!doctype html><html><head><title>Figures</title></head><body><main><h1>Figures</h1>'
    . $frame($src, 'title="Figure A" width="420" height="300" class="figure-a" allow="fullscreen" loading="lazy" sandbox="' . $sandbox . '"')
    . $frame($src, 'title="Figure B" width="320" height="200" sandbox="' . $sandbox . ' ALLOW-SAME-ORIGIN"')
    . $frame('/embedded-documents/' . str_repeat('0', 64) . '.html')
    . $frame('/embedded-documents/../outside.html')
    . $frame('/embedded-documents/%2e%2e/outside.html')
    . '<iframe src="https://player.example.test/frame" width="640" height="360"></iframe></main></body></html>';
$artifact = array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => $path, 'content' => $document),
    array('path' => 'website/index.html', 'content' => $page),
));
$compiler = new ArtifactCompiler();
$result = $compiler->compile($artifact)->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$writes = array_column($plan['writes'], null, 'target_path');
$assert(array('website/index.html') === array_column($plan['pages'], 'source_path'), 'Only the framing page becomes a page.');
$assert('base64' === $writes[$target]['payload']['encoding'] && $document === base64_decode($writes[$target]['payload']['data'], true), 'One opaque write preserves the served bytes.');
$assert(array($target) === array_values(array_filter(array_keys($writes), static fn(string $path): bool => str_starts_with($path, 'assets/embedded-documents/'))), 'Invalid frames do not write assets.');
$assert(!in_array('inline-script', array_column($plan['assets'], 'source'), true), 'The frame document script never enters the page script pipeline.');
$codes = array_count_values(array_column($result['diagnostics'], 'code'));
$assert(1 === ($codes['embedded_document_missing_file'] ?? 0) && 2 === ($codes['embedded_document_invalid_source'] ?? 0), 'Missing and escaping paths are reported.');
$markup = $plan['pages'][0]['canonical_block_markup'];
$assert(!str_contains($markup, $marker) && !str_contains($markup, 'allow-same-origin') && !str_contains($markup, 'outside.html') && 3 === substr_count($markup, '<!-- wp:embed '), 'Only valid frames are embedded, without the marker or same-origin permission.');
$resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://destination.test/theme'));
$uri = 'https://destination.test/theme/' . $target;
$assert(str_contains($resolved['pages'][0]['resolved_block_markup'], '"url":"' . $uri . '"'), 'The asset token resolves to the installed theme URL.');
$served = 'https://destination.test/?blocks-engine-document=' . $hash;
$rendered = IframeEmbedRendererFixture::render($markup, $plan['reference_tokens']);
$assert(2 === substr_count($rendered, 'src="' . $served . '"') && str_contains($rendered, 'title="Figure A" width="420" height="300" allow="fullscreen" loading="lazy"') && str_contains($rendered, 'title="Figure B" width="320" height="200"'), 'The theme renders both occurrences with their own attributes.');
$assert(2 === substr_count($rendered, 'sandbox="' . $sandbox . '"') && str_contains($rendered, 'class="figure-a"') && str_contains($rendered, 'src="https://player.example.test/frame"'), 'The sandbox, class and unrelated external frame survive rendering.');
$assert(str_contains(IframeEmbedRendererFixture::handlerHtml($uri) ?? '', 'src="' . $served . '"'), 'The registered handler previews the served document.');
$assert('text/plain' === array_column($plan['assets'], 'mime_type', 'target_path')[$target], 'The stored file is inert plain text when opened directly.');

// The theme serves exactly the declared documents, always sandboxed.
$serve = static function (mixed $requested) use ($markup, $plan): array {
    IframeEmbedRendererFixture::load($markup, $plan['reference_tokens']);
    IframeEmbedRendererFixture::$headers = array();
    $_GET = array('blocks-engine-document' => $requested);
    ob_start();
    foreach (IframeEmbedRendererFixture::$actions as $action) $action();
    unset($_GET['blocks-engine-document']);
    return array((string) ob_get_clean(), IframeEmbedRendererFixture::$headers);
};
[$body, $headers] = $serve($hash);
$assert($hash === $body && in_array('Content-Security-Policy: sandbox ' . $sandbox, $headers, true) && in_array('Content-Type: text/html', $headers, true), 'A declared document is served under the sandbox policy.');
foreach (array(str_repeat('0', 64), '../../functions.php', array($hash)) as $other) $assert(array('', array()) === $serve($other), 'Nothing else is served.');

// Site builders wrap their frames in a custom element.
$hosted = $compiler->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => $path, 'content' => $document),
    array('path' => 'website/index.html', 'content' => '<!doctype html><html><head><title>Hosted</title></head><body><main><h1>Hosted</h1><div class="cell"><site-iframe class="host" data-src=""><iframe ' . $marker . ' class="inner" title="Hosted figure" width="100%" height="100%" data-src="" src="' . $src . '" sandbox="' . $sandbox . '"></iframe></site-iframe></div></main></body></html>'),
)))->toArray();
$hostedPlan = $hosted['source_reports']['wordpress_site_plan'];
$hostedMarkup = $hostedPlan['pages'][0]['canonical_block_markup'];
$assert(!in_array('html_iframe_surface_capability_gap', array_column($hosted['fallbacks'] ?? array(), 'diagnostic_code'), true), 'A captured frame in a custom element is not a capability gap.');
$hostedHtml = IframeEmbedRendererFixture::render($hostedMarkup, $hostedPlan['reference_tokens']);
$assert(1 === substr_count($hostedHtml, 'src="' . $served . '"') && str_contains($hostedHtml, 'title="Hosted figure"') && str_contains($hostedHtml, 'sandbox="' . $sandbox . '"') && str_contains($hostedMarkup, 'host'), 'The frame keeps its host element and its sandbox.');

// Portable payloads stay closed throughout staged compilation.
$reference = array('schema' => 'blocks-engine/payload-reference/v1', 'id' => 'embedded', 'sha256' => $hash, 'bytes' => strlen($document));
$artifact['files'][0] = array('path' => $path, 'payload_reference' => $reference);
$reader = new class implements PayloadReader {
    public int $reads = 0;
    public function read(array $reference): string
    {
        ++$this->reads;
        return '';
    }
};
$shared = $compiler->prepareShared($artifact, $reader);
$pages = $compiler->preparePages($artifact, $shared, $reader);
$receipts = $compiler->compilePreparedPages($shared, $pages, $reader);
$staged = $compiler->compose($shared, array_values($receipts), $reader)->toArray();
$stagedPlan = $staged['source_reports']['wordpress_site_plan'];
$stagedWrite = array_column($stagedPlan['writes'], null, 'target_path')[$target];
$assert(0 === $reader->reads && array('encoding' => 'reference', 'reference' => $reference) == $stagedWrite['payload'], 'Staged compilation never opens the framed document and carries its write reference.');
$assert(array('website/index.html') === array_keys($pages) && $markup === $stagedPlan['pages'][0]['canonical_block_markup'], 'Staging gives the same frame markup, with no page plan for its file.');

echo "Captured embedded document: passed\n";
