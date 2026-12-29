<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// `body{background:white}` that restates the Global Styles background yields
// its colour to it. The shorthand also resets the image an earlier rule paints,
// which one route may load from a stylesheet of its own: that reset stays.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$files = array('base' => 'base.css', 'crew' => 'crew/crew.css', 'theme' => 'theme.css', 'late' => 'crew/late.css');
/** The shared stylesheet's background declarations on `body`, where three routes load it and the crew route loads `$order`. */
$shared = static function (array $css, array $order = array('base', 'crew', 'theme'), string $class = '', bool $owned = true) use ($assert, $files): array {
    $css += array('base' => 'body{margin:0;color:#223}', 'theme' => 'body{background:white}h1{margin:0}');
    $page = static fn(array $sheets, string $title): string => '<!doctype html><html><head>' . implode('', array_map(static fn(string $sheet): string => '<link rel="stylesheet" href="/' . $files[$sheet] . '">', $sheets)) . '</head><body' . ('' === $class ? '' : ' class="' . $class . '"') . '><main><h1>' . $title . '</h1><p>Body text about ' . $title . '.</p></main></body></html>';
    $sources = array('index.html' => $page(array('base', 'theme'), 'Harbour'), 'boats/index.html' => $page(array('base', 'theme'), 'Boats'), 'crew/index.html' => $page($order, 'Crew'));
    foreach ($css as $sheet => $content) $sources[$files[$sheet]] = $content;
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $sources))->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
    }
    $assert($owned === ('var:preset|color|base' === ($theme['styles']['color']['background'] ?? null)), 'Global Styles own the background colour only where every route renders it: ' . json_encode($theme['styles'] ?? null));
    $delivered = array();
    foreach ($plan['assets'] as $asset) {
        $sheet = array_search(substr((string) ($asset['target_path'] ?? ''), strlen('assets/')), $files, true);
        if (false === $sheet) continue;
        if ('theme' !== $sheet) {
            // Only the restatement changes: a route's own images stay as written.
            $assert(str_contains((string) $asset['content'], 'gradient(') === str_contains($css[$sheet], 'gradient('), "$sheet keeps its images: " . $asset['content']);
            continue;
        }
        (new CssStylesheetTransformer())->visitStyleRules((string) $asset['content'], static function (string $selector, string $body) use (&$delivered): void {
            if (str_contains($selector, ':not(:where(body))')) return;
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) if (str_starts_with($declaration['name'], 'background')) $delivered[$declaration['name']] = $declaration['value'];
        });
    }
    return $delivered;
};
$none = array('background-image' => 'none');
$gradient = 'linear-gradient(#eef,white 65%)';

foreach (array(
    'shorthand' => 'body{background:' . $gradient . '}',
    'longhand' => 'body{background-image:' . $gradient . ';background-repeat:repeat}',
    'variable' => ':root{--sky:' . $gradient . '}body{background:var(--sky)}',
    'universal selector' => '*{background:' . $gradient . '}',
) as $kind => $crew) {
    $kept = $shared(array('crew' => $crew));
    $assert($none === $kept, "Only the reset of an earlier image ($kind) stays: " . json_encode($kept));
}

// Nothing the shorthand resets is set where the stylesheet loads.
foreach (array(
    'no other background' => 'main{padding:1px}',
    'another colour' => 'body{background:#eee}',
    'an image on another element' => 'main,body::before,.card{background:' . $gradient . '}',
    'a print image' => '@media print{body{background:' . $gradient . '}}',
    'placement without an image' => 'body{background-size:20px}',
) as $kind => $crew) {
    $kept = $shared(array('crew' => $crew));
    $assert(array() === $kept, "The whole declaration yields beside $kind: " . json_encode($kept));
}
$kept = $shared(array('late' => 'body{background:' . $gradient . '}'));
$assert(array() === $kept, 'An image in a stylesheet no route loads changes nothing: ' . json_encode($kept));

// A later stylesheet's gradient wins in the source. That route renders another
// background, so Global Styles do not own the colour and the rule stays whole,
// below the gradient.
$kept = $shared(array('crew' => 'body{background:' . $gradient . '}'), array('base', 'theme', 'crew'), owned: false);
$assert(array('background') === array_keys($kept), 'The declaration stays below a later gradient: ' . json_encode($kept));
// An unlayered rule beats a layered one from anywhere.
$kept = $shared(array('crew' => '@layer page{body{background:' . $gradient . '}}'), array('base', 'theme', 'crew'));
$assert($none === $kept, 'The reset of a layered image stays: ' . json_encode($kept));

// A later image that is not placed again would show at the earlier placement.
$kept = $shared(array('crew' => 'body{background:url(knot.png) no-repeat center}', 'late' => 'body{background-image:' . $gradient . '}'), array('base', 'crew', 'theme', 'late'));
$assert('none' === ($kept['background-image'] ?? null) && 'repeat' === ($kept['background-repeat'] ?? null) && '0% 0%' === ($kept['background-position'] ?? null) && !isset($kept['background-color']) && !isset($kept['background']), 'Every longhand is reset before an unplaced image: ' . json_encode($kept));

// `!important` stays on the reset, which then beats a later gradient too.
$kept = $shared(array('crew' => 'body{background:' . $gradient . '}', 'theme' => 'body{background:white !important}'), array('base', 'theme', 'crew'));
$assert(array('background-image' => 'none !important') === $kept, 'An important reset stays important: ' . json_encode($kept));

// A body class restating the colour resets the same image.
$kept = $shared(array('crew' => 'body{background:' . $gradient . '}', 'theme' => '.site{background:white}'), class: 'site');
$assert($none === $kept, 'The reset of a body class stays: ' . json_encode($kept));
$kept = $shared(array('crew' => 'main{padding:1px}', 'theme' => '.site{background:white}'), class: 'site');
$assert(array() === $kept, 'A body class without an image to reset yields: ' . json_encode($kept));

echo "Body background reset survives Global Styles passed\n";
