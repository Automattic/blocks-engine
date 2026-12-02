<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// The contact form becomes a runtime form entity the contact page owns: the
// classes of its controls (authored ones, and the carrier classes the engine
// mints for them) are named only by that entity, and it renders only at its
// bindings in the contact page. Every other route's copy of the shared sheet
// must leave the arms requiring those classes out, as it does for classes
// only another route's markup spells (issue #6145, theme_css_weight).
$css = '.lead{font-size:20px;line-height:1.6}.btn{display:inline-flex;padding:8px 16px;border-radius:9999px;background-color:#0f3d2e;color:#fff}';
$fields = '';
for ($i = 0; $i < 60; ++$i) {
    $css .= '.f-' . $i . '{margin-top:' . $i . 'px;letter-spacing:' . ($i / 100) . 'px;border:1px solid #c9a24d}';
    $fields .= ' f-' . $i;
}
$page = static fn(string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><nav><a href="/index.html">Home</a> <a href="/contact/index.html">Contact</a></nav><main>' . $main . '</main></body></html>';
$files = array(
    'index.html' => $page('Home', '<p class="lead">Welcome</p><button class="btn" type="button">Hello</button>'),
    'contact/index.html' => $page('Contact', '<p class="lead">Contact</p><form action="/thanks" method="post"><label for="n">Name</label><input class="' . trim($fields) . '" id="n" name="n" type="text"><button class="btn" type="submit">Send</button></form>'),
    'style.css' => $css,
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$owned = false;
foreach ($plan['runtime_declarations'] as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) {
    $owned = $owned || ('contact/index.html' === ($entity['source_path'] ?? null) && str_contains((string) json_encode($entity), 'f-0'));
}
$assert($owned, 'Fixture projects the contact form as a runtime entity the contact page owns');

$byTarget = array_column($plan['assets'], null, 'target_path');
$loaded = static function (string $source) use ($plan, $byTarget): string {
    $css = '';
    foreach (ThemeBootstrap::documentStylesheets($plan, $source) as $sheet) {
        $asset = $byTarget[$sheet['target_path']] ?? null;
        if (null !== $asset && str_contains((string) ($asset['content'] ?? ''), '.lead')) $css .= $asset['content'];
    }
    return $css;
};
$fieldArm = '/\.f-\d+(?![\w-])/';
$home = $loaded('index.html');
$assert('' !== $home, 'The home route loads the author sheet');
$assert(0 === preg_match($fieldArm, $home), 'The home route loads no arm for classes only the contact form entity names');
$assert(str_contains($home, '.lead') && str_contains($home, '.btn'), 'The home route keeps the arms its own markup matches');
$assert(1 === preg_match($fieldArm, $loaded('contact/index.html')), 'The contact route keeps the arms for its form\'s classes');
echo "Route owned-entity stylesheet delivery passed\n";
