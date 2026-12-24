<?php
declare(strict_types=1);

// A track carousel whose capture measured the slides per view at several
// widths shows that many at each of them, instead of the built-in two and one.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};

/** @return array{0: array<string, mixed>, 1: string, 2: string, 3: string} Attributes, markup, projected CSS and view script. */
$transform = static function (?string $views): array {
    $slides = '';
    for ($index = 1; $index <= 6; ++$index) {
        $slides .= '<div class="card" aria-hidden="' . ($index <= 3 ? 'false' : 'true') . '"><a href="/story-' . $index . '"><img src="/story-' . $index . '.png" alt="Story ' . $index . '"></a><p>Story ' . $index . '</p></div>';
    }
    $result = (new HtmlTransformer())->transform(
        '<style>.window{overflow:hidden}.track{display:flex}.card{flex:0 0 33.3333%}</style>'
        . '<div class="carousel" role="region" aria-label="Stories"><button class="carousel-prev" aria-label="Previous">Prev</button>'
        . '<div class="window"><div class="track"' . (null === $views ? '' : ' ' . CaptureEvidence::CAROUSEL_VIEWS . '="' . htmlspecialchars($views, ENT_QUOTES) . '"') . '>' . $slides . '</div></div>'
        . '<button class="carousel-next" aria-label="Next">Next</button></div>'
    )->toArray();
    $found = array();
    $visit = static function (array $blocks) use (&$visit, &$found): void {
        foreach ($blocks as $block) {
            if (str_ends_with((string) ($block['blockName'] ?? ''), '/authored-carousel')) $found[] = $block;
            $visit($block['innerBlocks'] ?? array());
        }
    };
    $visit($result['blocks']);
    $css = '';
    foreach ($result['assets'] as $asset) if ('css' === ($asset['kind'] ?? '')) $css .= $asset['content'];
    $script = implode('', array_column($result['source_reports']['generated_blocks'] ?? array(), 'view_js'));
    return array($found[0]['attrs'] ?? array(), $result['serialized_blocks'], $css, $script);
};

$views = array(
    array('width' => 1000, 'framesPerView' => 3, 'start' => 0),
    array('width' => 700, 'framesPerView' => 2, 'start' => 1),
    array('width' => 1, 'framesPerView' => 1, 'start' => 1),
);
[$attributes, $markup, $css, $script] = $transform(json_encode($views, JSON_THROW_ON_ERROR));
$class = 'blocks-engine-authored-carousel--views-1000x3-700x2-1x1';
$assert('track' === ($attributes['presentation'] ?? null) && 6 === ($attributes['slideCount'] ?? null), 'the slides move as one track');
$assert(3 === ($attributes['itemsPerView'] ?? null) && 0 === ($attributes['initialSlide'] ?? null), 'the widest view is the block\'s own slide count');
$assert($views === ($attributes['capturedViews'] ?? null), 'every captured view is kept with its first slide');
$assert(str_contains($markup, 'data-carousel-views="') && str_contains($markup, $class), 'the saved markup carries the views and their class');
$assert(!str_contains($markup, CaptureEvidence::CAROUSEL_VIEWS), 'capture evidence does not reach the saved markup');
$flat = (string) preg_replace('/\s+/', '', $css);
foreach (array(
    '@media(min-width:1000px){' => 'calc((100%-2*var(--blocks-engine-carousel-gap))/3)',
    '@media(min-width:700px)and(max-width:999px){' => 'calc((100%-1*var(--blocks-engine-carousel-gap))/2)',
    '@media(max-width:699px){' => '100%',
) as $media => $columns) {
    $assert(1 === preg_match('~' . preg_quote($media, '~') . '[^{}]*' . preg_quote($class, '~') . '[^{}]*\{grid-auto-columns:' . preg_quote($columns, '~') . '~', $flat), 'the track is sized for ' . $media);
}
$assert(str_contains($script, 'restingIndex') && str_contains($script, "setProperty( 'translate', 'none', 'important' )"), 'the view script opens the track on the captured slide, in place of the static shift');

// Slide classes that differ between the widths are named per view.
$stated = $views;
$stated[0]['states'] = array('at-wide-is-raised', 'at-wide-is-near');
$stated[1]['states'] = array();
$stated[2]['states'] = array('two names', 7, '"><b>');
[$attributes] = $transform(json_encode($stated, JSON_THROW_ON_ERROR));
$expected = $views;
$expected[0]['states'] = $stated[0]['states'];
$assert($expected === ($attributes['capturedViews'] ?? null), 'the class names each view has in effect are kept, and nothing that is not a class name');

foreach (array(null, 'not json', '[{"width":1000,"framesPerView":0,"start":0}]', '[{"width":1000,"framesPerView":3,"start":9}]') as $ignored) {
    [$attributes, $markup] = $transform($ignored);
    $assert(3 === ($attributes['itemsPerView'] ?? null) && !isset($attributes['capturedViews']) && !str_contains($markup, '--views-'), 'without usable views the exposed slides still count: ' . var_export($ignored, true));
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Captured track views passed\n";
