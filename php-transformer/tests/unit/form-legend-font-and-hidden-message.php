<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// A form provider renders the form from the fallback's readable blocks: the
// legend as a paragraph, and a message that waits behind `hidden`.
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><title>Book</title><style>.err{background:#f66}legend{font:900 34px Georgia,serif}</style></head><body><main>'
        . '<form action="/book" method="post"><fieldset><legend>Who is coming?</legend><label>Name <input name="name" required></label>'
        . '<p class="err" role="alert" hidden>Please add a name.</p></fieldset><button>Send</button></form></main></body></html>'),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$group = array();
foreach ($plan['quality']['fallbacks'] ?? array() as $fallback) {
    $group = $fallback['readable_blocks'][0]['innerBlocks'][0]['form_field'] ?? $group;
}
$css = '';
$functions = '';
foreach ($plan['writes'] as $write) {
    $path = (string) ($write['target_path'] ?? '');
    if (str_ends_with($path, '.css')) $css .= $write['payload']['data'] ?? '';
    if ('functions.php' === $path) $functions = (string) ($write['payload']['data'] ?? '');
}

$assert('Who is coming?' === ($group['label'] ?? null), 'The legend labels its group.');
$classes = preg_split('/\s+/', (string) ($group['label_attributes']['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
$styled = array_filter($classes, static fn (string $class): bool => 1 === preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])[^{}]*\{[^}]*font:900 34px/', $css));
$assert(array() !== $styled, 'The legend\'s own font rule reaches the paragraph it becomes.');
$assert(str_contains($functions, 'blocksEngineRuntimeAttributes'), 'The theme renders the `hidden` attribute of a message inside the form.');

echo "ok\n";
