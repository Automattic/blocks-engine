<?php
declare(strict_types=1);

/**
 * Whether a media query holds at a viewport is worked out once per document,
 * however many elements ask. A container query depends on the document's own
 * rules, so its answer follows them.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, 'viewport-condition-answer-reuse: ' . $message . PHP_EOL);
        exit(1);
    }
};

$css = '.card{padding:8px}@media (min-width:700px){.card{padding:16px;margin-top:4px}}@media (min-width:1100px){.card{padding:24px}}@supports (display:grid){.card{color:#223344}}';
$evaluated = array();
foreach ( array( 5, 50 ) as $cards ) {
    $html = '<main>';
    for ( $card = 0; $card < $cards; ++$card ) {
        $html .= "<div class=\"card\"><p>Card {$card}</p></div>";
    }
    SourceCascade::$conditionsEvaluated = 0;
    ( new HtmlTransformer() )->transform($html . '</main>', array( 'static_css' => $css ));
    $evaluated[$cards] = SourceCascade::$conditionsEvaluated;
}
$assert($evaluated[5] > 0 && $evaluated[5] === $evaluated[50], 'more elements should not evaluate the same conditions again: ' . json_encode($evaluated));

$state = new SourceStyleResolutionState();
$cascade = new SourceCascade($state);
$preset = array( '@container style(--preset: wide)' );
$sheet = static fn (string $value): string => ".shell{--preset: narrow}@media (min-width:700px){.shell{--preset: {$value}}}@container style(--preset: wide){.card{padding:0}}";
$state->setFormLayoutCss($sheet('wide'));
$assert($cascade->conditionsApplyAtViewport($preset, 1200) && ! $cascade->conditionsApplyAtViewport($preset, 400), 'a container query should follow the value the viewport sets');
$state->setFormLayoutCss($sheet('narrow'));
$assert(! $cascade->conditionsApplyAtViewport($preset, 1200), 'a container query should be asked again when the rules change');

$tall = array( '@media (min-height:800px)' );
$assert($cascade->conditionsApplyAtViewport($tall, 1200, 900) && ! $cascade->conditionsApplyAtViewport($tall, 1200, 600), 'the viewport height is part of the question');

echo 'viewport-condition-answer-reuse: ok ' . json_encode($evaluated) . PHP_EOL;
