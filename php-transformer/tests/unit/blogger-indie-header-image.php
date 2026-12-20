<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/blogger-indie-header-image.html');
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $html),
))->toArray();
$markup = $result['serialized_blocks'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));

if (!preg_match('/<!-- wp:custom\/responsive-media (\{.*?\}) \/-->/s', $markup, $match)) {
    throw new RuntimeException('Expected a responsive-media block for the linked header image.');
}
$content = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['content'];
if (!str_contains($content, 'class="header-image-wrapper"') || !str_contains($content, 'w800.svg 800w') || !str_contains($css, 'max-width:100%')) {
    throw new RuntimeException('The responsive block must retain the link, candidate descriptors and theme width cap.');
}
if (!preg_match('/<img[^>]+class="([^"]+)"/', $content, $class) || !str_contains($css, ':where(img.' . $class[1] . ',')) {
    throw new RuntimeException('The image must carry a low-specificity rule preserving source sizing after attachment binding.');
}

$chrome = HeadlessChrome::find();
// Report each frame's image width once every frame is laid out at its own
// width. On a loaded host a frame can pick its srcset candidate and report
// load before its viewport has a size, so poll in real time until every
// image has a box, then measure. Chrome dumps the DOM at --timeout.
$measureWidths = <<<'HTML'
<script>
window.onload = () => {
    const frames = Array.from(document.querySelectorAll('iframe'));
    const images = frames.map(frame => frame.contentDocument.querySelector('img'));
    const report = () => {
        const pre = document.createElement('pre');
        pre.id = 'widths';
        pre.textContent = JSON.stringify(images.map(image => image.getBoundingClientRect().width));
        document.body.append(pre);
    };
    const settled = () => frames.every((frame, i) => frame.contentWindow.innerWidth === frame.clientWidth
        && images[i].complete && images[i].naturalWidth > 0 && images[i].getBoundingClientRect().width > 0);
    const poll = attempt => settled() || attempt >= 500 ? report() : setTimeout(() => poll(attempt + 1), 20);
    poll(0);
};
</script>
HTML;
if ('' !== $chrome) {
    // Core's content filter can add these HTML dimensions to a bound image.
    $bound = str_replace('<img ', '<img width="224" height="224" ', $content);
    $imported = '<!doctype html><style>' . $css . '</style>' . str_replace($match[0], $bound, $markup);
    $dir = tempnam(HeadlessChrome::tempDirectory(), 'indie-');
    unlink($dir);
    mkdir($dir);
    try {
        file_put_contents($dir . '/source.html', $html);
        file_put_contents($dir . '/imported.html', $imported);
        // Blogger's original and larger renditions all decode to 224×224;
        // only the 120w rendition is actually a different size.
        foreach (array('s224' => 224, 'w120' => 120, 'w240' => 224, 'w480' => 224, 'w640' => 224, 'w800' => 224) as $name => $size) {
            file_put_contents($dir . '/' . $name . '.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '"></svg>');
        }
        $page = '<!doctype html>';
        foreach (array(390, 768, 1440) as $width) {
            foreach (array('source', 'imported') as $side) {
                $page .= '<iframe src="' . $side . '.html" width="' . $width . '" height="500"></iframe>';
            }
        }
        $page .= $measureWidths;
        file_put_contents($dir . '/measure.html', $page);
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --force-device-scale-factor=2 --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
        if (!preg_match('/<pre id="widths">(.*?)<\/pre>/', $output, $measurement)) {
            throw new RuntimeException('Missing browser measurements.');
        }
        $widths = json_decode($measurement[1], true, 512, JSON_THROW_ON_ERROR);
        foreach (array(109, 109, 215, 215, 403, 403) as $index => $expected) {
            if (abs($widths[$index] - $expected) > 2) {
                throw new RuntimeException('Source/imported image widths differ from the issue: ' . $measurement[1]);
            }
        }
    } finally {
        foreach (glob($dir . '/*') ?: array() as $path) {
            unlink($path);
        }
        rmdir($dir);
    }
}

// Static Site Importer keeps same-resource descriptors: every candidate names
// the imported `src`, so the descriptor only sets its density. That is one
// image, native core/image, whose captured width is restated for the editor.
$sameHtml = (string) file_get_contents(dirname(__DIR__) . '/fixtures/blogger-indie-header-image-same-resource.html');
// The DLA capture's observations of this header (website/index.json, n62).
$observed = array('desktop' => array(1440, 403.203125), 'tablet' => array(768, 215.046875), 'mobile' => array(402, 112.5625));
$viewports = array();
$observations = array();
foreach ($observed as $name => [$viewport, $size]) {
    $viewports[$name] = array('width' => $viewport, 'height' => 900);
    $observations[$name] = array(
        'border_box' => array('x' => 16, 'y' => 72, 'width' => $size, 'height' => $size),
        'used_styles' => array('display' => 'inline', 'width' => round($size, 3) . 'px', 'max-width' => '100%'),
    );
}
$tree = array(
    'schema' => 'blocks-engine/box-tree/v2',
    'viewports' => $viewports,
    'source_path' => 'index.html',
    'source_hash' => hash('sha256', $sameHtml),
    'nodes' => array('n1' => array('children' => array(), 'viewports' => $observations)),
);
$compileSame = static function (array $files): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    return array(
        $result['serialized_blocks'],
        implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content')),
    );
};
foreach (array('without capture' => array(), 'with capture' => array('box-tree/index.json' => json_encode($tree, JSON_THROW_ON_ERROR))) as $label => $sidecar) {
    [$sameMarkup, $sameCss] = $compileSame(array('index.html' => $sameHtml) + $sidecar);
    if (str_contains($sameMarkup, 'wp:custom/responsive-media') || str_contains($sameMarkup, 'wp:html')) {
        throw new RuntimeException('A same-resource srcset must not lower to raw responsive media (' . $label . ').');
    }
    if (!preg_match('/<!-- wp:image (\{.*?\}) -->(.*?)<!-- \/wp:image -->/s', $sameMarkup, $image)) {
        throw new RuntimeException('Expected a native core/image for the same-resource header image (' . $label . ').');
    }
    $sameAttrs = json_decode($image[1], true, 512, JSON_THROW_ON_ERROR);
    if (!str_contains($image[2], 'href="/index.html"') || !str_contains($image[2], 'src="/media/388028.png"') || str_contains($image[2], 'srcset=')) {
        throw new RuntimeException('The native image must keep its link and src (' . $label . '): ' . $image[2]);
    }
    if (!str_contains((string) ($sameAttrs['metadata']['blocksEngineImageSelection']['srcset'] ?? ''), '/media/388028.png 800w')) {
        throw new RuntimeException('The authored density selection must replay on the front end (' . $label . ').');
    }
    $sizeClass = 'blocks-engine-responsive-image-source-size';
    if (!in_array($sizeClass, explode(' ', (string) ($sameAttrs['className'] ?? '')), true)
        || !str_contains($sameCss, 'figure.' . $sizeClass . ' > a > img){width:auto;height:auto}')) {
        throw new RuntimeException('The native image must carry the source-size class and CSS (' . $label . ').');
    }
}
if (!preg_match('/(be-inline-geometry-[a-f0-9]{16})/', (string) $sameAttrs['className'], $carrier)
    || !preg_match('/:root figure\.' . $carrier[1] . ' img\{width:(\d+(?:\.\d+)?)vw\}/', $sameCss, $share)
    || abs((float) $share[1] - 28.0) > 0.01) {
    throw new RuntimeException('The captured responsive widths must size the native image: ' . $sameCss);
}

if ('' !== $chrome) {
    // The editor has no srcset and core binds the attachment's dimensions.
    $editor = preg_replace('/<img /', '<img width="224" height="224" ', str_replace('/media/388028.png', 'media.svg', $sameMarkup), 1);
    $dir = tempnam(HeadlessChrome::tempDirectory(), 'indie-same-');
    unlink($dir);
    mkdir($dir);
    try {
        file_put_contents($dir . '/source.html', str_replace('/media/388028.png', 'media.svg', $sameHtml));
        file_put_contents($dir . '/imported.html', '<!doctype html><style>' . $sameCss . '</style>' . $editor);
        file_put_contents($dir . '/media.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="224" height="224"></svg>');
        $page = '<!doctype html>';
        foreach (array(390, 768, 1440) as $width) {
            foreach (array('source', 'imported') as $side) {
                $page .= '<iframe src="' . $side . '.html" width="' . $width . '" height="500"></iframe>';
            }
        }
        $page .= $measureWidths;
        file_put_contents($dir . '/measure.html', $page);
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --force-device-scale-factor=2 --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
        if (!preg_match('/<pre id="widths">(.*?)<\/pre>/', $output, $measurement)) {
            throw new RuntimeException('Missing browser measurements for the same-resource image.');
        }
        $widths = json_decode($measurement[1], true, 512, JSON_THROW_ON_ERROR);
        foreach (array(109, 109, 215, 215, 403, 403) as $index => $expected) {
            if (abs($widths[$index] - $expected) > 2) {
                throw new RuntimeException('Same-resource source/editor image widths differ: ' . $measurement[1]);
            }
        }
    } finally {
        foreach (glob($dir . '/*') ?: array() as $path) {
            unlink($path);
        }
        rmdir($dir);
    }
}
echo "PASS: Blogger Indie header image sizing\n";
