<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Buttons share no corner, padding or paint: square cards on one route, pills
// on another, text-less tiles on a third. Every button with text states the
// root typeface through a `font` shorthand with a fluid `clamp()` size; the
// tiles state none and inherit it. That typeface is the one property every
// rendered button shares, so the theme's button element keeps it, yielding
// it to inheritance as links do, rather than leaving buttons unstyled.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('fluid-font-root-family-button-element: ' . $message);
};
$css = 'body{font-family:Georgia,serif;font-size:16px;color:#222}'
    . '.card{border:0;padding:20px 48px 20px 24px;font:900 clamp(16px,1.6vw,22px)/1.08 Georgia,serif;letter-spacing:-.04em}'
    . '.red{background:#a60808;color:#fff}.blue{background:#030ba6;color:#fff}.violet{background:#898dd9;color:#fff}'
    . '.pill{border:0;border-radius:999px;padding:8px 14px;background:#f2d5d5;color:#222;font:800 clamp(10px,1vw,13px)/1 Georgia,serif}'
    . '.tile{border:0;border-radius:2px;width:60px;height:30px;background:#030ba6}';
$routes = array(
    'index.html' => array('Home', '<button class="card red" type="button">Housing</button> <button class="card blue" type="button">Services</button> <button class="card violet" type="button">News</button>'),
    'about.html' => array('About', '<button class="pill" type="button">Team</button> <button class="pill" type="button">History</button> <button class="pill" type="button">Values</button>'),
    'play.html' => array('Play', str_repeat('<button class="tile" type="button" aria-label="Tile"></button> ', 6) . '<button class="card red" type="button">Back</button>'),
);
$files = array();
foreach ($routes as $route => [$title, $buttons]) {
    $files[$route] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body>'
        . '<nav><a href="index.html">Home</a> <a href="about.html">About</a> <a href="play.html">Play</a></nav>'
        . '<main><h1>' . $title . '</h1><p>Short introduction.</p><section>' . $buttons . '</section></main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$theme = null;
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$assert(is_array($theme), 'theme.json written');
$button = $theme['styles']['elements']['button'] ?? array();
$assert('inherit' === ($button['typography']['fontFamily'] ?? null), 'the shared root typeface is the button element family: ' . json_encode($button));
$assert(!isset($button['border']['radius']) && !isset($button['spacing']['padding']) && !isset($button['color']), 'no corner, padding or paint is shared, so none is projected: ' . json_encode($button));
echo "fluid font root family button element ok\n";
