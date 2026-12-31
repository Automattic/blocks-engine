<?php
declare(strict_types=1);

// A form's provider builds its choice blocks after the site plan and saves each
// caption's colour on them. Past DesignSystem::PRIMARY_COLORS that colour keeps
// a palette slot over colours only stylesheets paint, as any block's colour
// does: without a preset every choice stores the same literal.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetUses;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Large areas only stylesheets paint, each in more places than the form has choices.
$painted = array('#c0392b', '#27ae60', '#8e44ad', '#f39c12', '#16a085', '#2c3e50', '#d35400', '#7f8c8d', '#e84393', '#00a8ff', '#6b4226', '#3c40c6', '#808e9b');
$css = 'body{margin:0;background:#f8f1e7;color:#111;font-family:sans-serif;font-size:16px}.choice{color:#5c6b12}';
$copy = '<p>' . str_repeat('Body copy in the main text colour. ', 200) . '</p>';
foreach ($painted as $i => $color) {
    $css .= '.zone-' . $i . ' em{color:' . $color . '}';
    $copy .= '<div class="zone-' . $i . '">' . str_repeat('<p>Plain words, then <em>' . str_repeat('painted copy ', 60 - $i) . '</em>.</p>', 6) . '</div>';
}
$form = '<form action="/send" method="post"><label for="name">Name</label><input id="name" name="name" type="text"><fieldset><legend>Day</legend>';
foreach (array('Mon', 'Tue', 'Wed') as $day) $form .= '<label class="choice"><input type="radio" name="day" value="' . $day . '">' . $day . '</label>';
$form .= '</fieldset><button type="submit">Send</button></form>';

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $copy . $form . '</main></body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
$declarations = $plan['runtime_declarations'];
$forms = array_values(array_filter($declarations, static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(1 === count($forms) && isset($forms[0]['payload']['entities'][0]), 'The form is handed to a provider.');
$colors = PresetUses::formCaptionColors($declarations, array());
$palette = array_column($plan['theme']['design_system']['palette'], 'color', 'slug');
$assert(DesignSystem::PRIMARY_COLORS === count($palette), 'The palette stays bounded (' . count($palette) . ').');
$assert(in_array('#5c6b12', $palette, true), 'The colour of the choices keeps a slot (' . json_encode($palette) . ').');
$assert('#f8f1e7' === ($palette['base'] ?? null) && '#111111' === ($palette['contrast'] ?? null), 'Role colours stay (' . json_encode($palette) . ').');

// A form collection too large to stay inline names its forms by record.
$manifest = RuntimeEntityManifest::fromEntities('generic/forms/v1', $forms[0]['payload']['entities']);
ksort($manifest['payload']);
$assert(array() !== $colors && $colors === PresetUses::formCaptionColors(array(array('payload' => $manifest['payload']) + $forms[0]), $manifest['records']), 'Forms kept as records count the same.');

echo "Form caption palette colour passed.\n";
