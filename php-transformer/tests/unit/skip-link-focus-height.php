<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$html = <<<'HTML'
<!doctype html>
<html><head><link rel="stylesheet" href="site.css"></head><body>
<a class="skip-navigation" href="#main" tabindex="0">Skip to main content</a>
<div class="page"><main id="main"><p>Main content</p></main></div>
</body></html>
HTML;
$css = <<<'CSS'
.skip-navigation{background-color:#fff;box-sizing:border-box;color:#000;display:block;height:0;left:0;line-height:50px;overflow:hidden;padding-top:0;position:fixed;text-align:center;top:0;-webkit-transition:box-shadow .3s,height .3s,padding-top .3s;transition:box-shadow .3s,height .3s,padding-top .3s;width:100%;z-index:900}
.skip-navigation:focus{box-shadow:0 4px 5px 0 rgba(0,0,0,.14),0 1px 10px 0 rgba(0,0,0,.12),0 2px 4px -1px rgba(0,0,0,.2);height:50px}
CSS;

$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 'site.css', 'kind' => 'css', 'content' => $css),
    ),
))->toArray();

$document = new DOMDocument();
$document->loadHTML('<!doctype html><html><body>' . ($result['serialized_blocks'] ?? '') . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
$link = (new DOMXPath($document))->query('//a[@href="#main"]')->item(0);
if ('success' !== ($result['status'] ?? '') || ! $link instanceof DOMElement) {
    fwrite(STDERR, "FAIL: The full document must compile with its skip link intact.\n");
    exit(1);
}

$frontendCss = implode("\n", array_column(array_filter(
    $result['assets'] ?? array(),
    static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? 'both')
), 'content'));
$cascade = new StaticCssCascade($document, $frontendCss);
$resting = $cascade->resolve($link, array('height', 'overflow'), array());
if (array('height' => '0', 'overflow' => 'hidden') !== $resting) {
    fwrite(STDERR, 'FAIL: The resting skip link must stay collapsed in the author + engine support cascade. Got ' . json_encode($resting) . "\n" . $frontendCss . "\n");
    exit(1);
}

// Model :focus with an attribute of equal specificity on the skip link.
$link->setAttribute('data-test-focused', '');
$focused = new StaticCssCascade($document, str_replace(':focus{', '[data-test-focused]{', $frontendCss));
if ('50px' !== ($focused->resolve($link, array('height'), array())['height'] ?? '')) {
    fwrite(STDERR, "FAIL: The projected :focus rule must reveal the skip link at 50px.\n" . $frontendCss . "\n");
    exit(1);
}
