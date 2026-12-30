<?php
declare(strict_types=1);

// Two near shades of one representative share the name "White Shade". The
// palette label that tells them apart is the colour each one paints, never
// the CSS formula its value derives it with.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$html = '<!doctype html><html><head><style>body{margin:0;background:#fff;color:#111;font-family:sans-serif}</style></head><body><main>
<p>' . str_repeat('Body copy in the main text colour. ', 12) . '</p>
<div style="background-color:#f5f5f5;padding:24px"><p>First panel.</p></div>
<div style="background-color:#f8fafc;padding:24px"><p>Second panel.</p></div>
<div style="background-color:#fdfbf2;padding:24px"><p>Third panel.</p></div>
</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $palette = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['settings']['color']['palette'] ?? array();
}
$names = array_column(array_filter($palette, static fn(array $color): bool => str_contains($color['slug'], '-shade-')), 'name');
sort($names);
$assert(3 === count($names), 'The fixture paints three near shades of base (' . json_encode($palette) . ').');
$assert(array() === preg_grep('/\b(?:var|calc|rgb)\(/i', $names), 'No palette name shows a CSS formula (' . json_encode($names) . ').');
$assert(count($names) === count(array_unique($names)), 'Every shade has its own name (' . json_encode($names) . ').');
$assert(2 === count(preg_grep('/^White Shade \(#(?:F5F5F5|F8FAFC|FDFBF2)\)$/', $names)), 'Repeated shade names are told apart by the colour they paint (' . json_encode($names) . ').');

echo "Near shade preset names passed.\n";
