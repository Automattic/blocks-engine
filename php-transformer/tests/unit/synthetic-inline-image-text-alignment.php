<?php
declare(strict_types=1);

/** Inline image alignment belongs to its existing group, not its transparent figure. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
foreach (array('center', 'right', 'left') as $alignment) {
    foreach (array(false, true) as $linked) {
        $image = '<img src="a.jpg" width="207" height="320">';
        $content = $linked ? '<a href="a.jpg" style="margin-left:1em;margin-right:1em">' . $image . '</a>' : $image;
        $result = (new HtmlTransformer())->transform(
            '<div class="separator" style="clear:both;text-align:' . $alignment . '">' . $content . '</div>',
            array()
        )->toArray();
        $group = $result['blocks'][0] ?? array();
        $imageBlock = $group['innerBlocks'][0] ?? array();
        $css = '';
        foreach ($result['assets'] ?? array() as $asset) {
            if ('css' === ($asset['kind'] ?? '')) {
                $css .= $asset['content'] ?? '';
            }
        }
        $carriesAlignment = false;
        foreach (explode(' ', $group['attrs']['className'] ?? '') as $className) {
            if ('' !== $className && 1 === preg_match('/\.' . preg_quote($className, '/') . '\{(?:[^}]*;)?text-align:' . $alignment . '(?: !important)?(?:;[^}]*)?\}/', $css)) {
                $carriesAlignment = true;
            }
        }
        $checks = array(
            'existing group carries alignment in its CSS' => 'core/group' === ($group['blockName'] ?? '') && $carriesAlignment,
            'native image retains its transparent figure' => 'core/image' === ($imageBlock['blockName'] ?? '')
                && str_contains($imageBlock['attrs']['className'] ?? '', 'blocks-engine-synthetic-image-figure-inline'),
            'image does not acquire unsupported text alignment' => !isset($imageBlock['attrs']['style']['typography']['textAlign'])
                && !isset($imageBlock['attrs']['align']),
            'dimensions survive' => '207px' === ($imageBlock['attrs']['width'] ?? '') && '320px' === ($imageBlock['attrs']['height'] ?? ''),
            'link survives' => $linked === ('custom' === ($imageBlock['attrs']['linkDestination'] ?? '')),
        );
        foreach ($checks as $message => $ok) {
            if (!$ok) {
                ++$failures;
                fwrite(STDERR, 'FAIL: ' . $alignment . ($linked ? ' linked: ' : ' bare: ') . $message . PHP_EOL);
            }
        }
    }
}

// An image-only paragraph becomes the image block, so the figure takes over
// the alignment the paragraph states on its line.
foreach (array('<img src="a.jpg" alt="">', '<a href="a.jpg"><img src="a.jpg" alt=""></a>') as $content) {
    $result = (new HtmlTransformer())->transform('<p style="text-align:center">' . $content . '</p>')->toArray();
    $css = implode('', array_column($result['assets'] ?? array(), 'content'));
    $aligned = array_filter(
        explode(' ', $result['blocks'][0]['attrs']['className'] ?? ''),
        static fn (string $class): bool => 1 === preg_match('/\.' . preg_quote($class, '/') . '\{text-align:center\}/', $css)
    );
    if ('core/image' !== ($result['blocks'][0]['blockName'] ?? '') || array() === $aligned) {
        ++$failures;
        fwrite(STDERR, 'FAIL: image block keeps its paragraph alignment: ' . $content . PHP_EOL);
    }
}

// A paragraph that states no font or margin adds none to the figure, nor does
// one whose image floats off the line.
foreach (array(
    '<p style="color:red"><img src="a.jpg" alt=""></p>',
    '<p style="font-size:30px;margin:0 0 1.5em"><img src="a.jpg" alt="" align="left"></p>',
    '<p style="font-size:30px;margin:0 0 1.5em"><img src="a.jpg" alt="" style="float:right"></p>',
    '<p style="font-size:30px;margin:0 0 1.5em"><img class="f" src="a.jpg" alt=""></p>',
    '<p style="font-size:30px;margin:0 0 1.5em"><a class="f" href="b.html"><img src="a.jpg" alt=""></a></p>',
) as $html) {
    $result = (new HtmlTransformer())->transform('<style>p{font-size:20px;margin:0 0 9px}.f{float:right}</style>' . $html)->toArray();
    $css = implode('', array_column($result['assets'] ?? array(), 'content'));
    if (1 === preg_match('/\.be-inline-geometry-\w+\{[^}]*(?:font-size:30px|margin[^:}]*:[^;}]*1\.5em)/', $css)) {
        ++$failures;
        fwrite(STDERR, 'FAIL: image block takes type from its paragraph: ' . $html . PHP_EOL);
    }
}

// A wrapper that folds into its only image passes its alignment on too, however it states the alignment.
foreach (array(
    '<div style="text-align:center"><img src="a.jpg" alt=""></div>' => 'center',
    '<div style="text-align:right"><a href="b.html"><img src="a.jpg" alt=""></a></div>' => 'right',
    '<style>.c{text-align:center}</style><div class="c"><div><img src="a.jpg" alt=""></div></div>' => 'center',
    '<center><img src="a.jpg" alt=""></center>' => 'center',
    '<div align="right"><img src="a.jpg" alt=""></div>' => 'right',
    '<div><img src="a.jpg" alt=""></div>' => '',
) as $html => $alignment) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $css = implode('', array_column($result['assets'] ?? array(), 'content'));
    $classes = explode(' ', $result['blocks'][0]['attrs']['className'] ?? '');
    $aligned = array_filter($classes, static fn (string $class): bool => 1 === preg_match('/\.' . preg_quote($class, '/') . '\{text-align:' . $alignment . '\b/', $css));
    $boxless = array_filter($classes, static fn (string $class): bool => 1 === preg_match('/^blocks-engine-synthetic-image-figure-(?:inline|strut)$/', $class));
    if ('core/image' !== ($result['blocks'][0]['blockName'] ?? '') || ('' === $alignment ? array() === $boxless : (array() === $aligned || array() !== $boxless))) {
        ++$failures;
        fwrite(STDERR, 'FAIL: image keeps the line its wrapper aligned: ' . $html . PHP_EOL);
    }
}

// The figure spans that line, so a size the image states inline stays on the
// image. A size from author rules sizes the figure, which is then placed.
foreach (array(
    '<p style="text-align:center"><img src="a.jpg" alt="" style="width:100px"></p>' => '/\.%s\{width:auto!important/',
    '<div style="text-align:center"><img src="a.jpg" alt="" style="width:50%"></div>' => '/\.%s\{width:auto!important/',
    '<style>.w{width:60%}</style><div style="text-align:center"><img class="w" src="a.jpg" alt=""></div>' => '/figure\.%s\{margin-left:auto;margin-right:auto\}/',
) as $html => $rule) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $css = implode('', array_column($result['assets'] ?? array(), 'content'));
    $placed = array_filter(explode(' ', $result['blocks'][0]['attrs']['className'] ?? ''), static fn (string $class): bool => 1 === preg_match(sprintf($rule, preg_quote($class, '/')), $css));
    if (array() === $placed) {
        ++$failures;
        fwrite(STDERR, 'FAIL: sized image keeps its place on the line: ' . $html . PHP_EOL);
    }
}

// An unlinked image inherits its alignment from the box-less figure. A link
// between them does not pass it on, so the image states it.
$result = (new HtmlTransformer())->transform('<div><a href="b.html"><img src="a.jpg" alt="" style="vertical-align:middle"></a></div>')->toArray();
$css = implode('', array_column($result['assets'] ?? array(), 'content'));
if (1 !== preg_match('/ > a > img[^{}]*\{[^}]*vertical-align:middle/', $css)) {
    ++$failures;
    fwrite(STDERR, 'FAIL: linked image keeps its vertical alignment' . PHP_EOL);
}

// The image's own paint stays on the image: the figure can be wider, or have no box.
foreach (array('<p>%s</p>', '<div>%s</div>', '<a href="b.html">%s</a>') as $frame) {
    $result = (new HtmlTransformer())->transform(sprintf($frame, '<img src="a.jpg" alt="" style="background-color:white;padding:8px">'))->toArray();
    $css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    preg_match_all('/([^{}]+)\{[^{}]*(?:background-color:white|padding[^:;}]*:8px)[^{}]*\}/', $css, $rules);
    if (array() === $rules[1] || array() !== preg_grep('/> img\s*$/', $rules[1], PREG_GREP_INVERT)) {
        ++$failures;
        fwrite(STDERR, 'FAIL: image keeps its own background and padding: ' . $frame . PHP_EOL);
    }
}

if (0 < $failures) {
    exit(1);
}
echo "synthetic inline image text alignment passed\n";
