<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Filled buttons of many colours share one corner. A text-like button whose
// user-agent chrome the engine restores, and a form action published as its
// own native control, never render through the button element, so they do
// not veto that shared corner. No colour is shared, so none is projected.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = (new ArtifactCompiler())->compile(require dirname(__DIR__) . '/fixtures/design-system/mixed-paint-rounded-buttons.php')->toArray()['source_reports']['wordpress_site_plan'];
$theme = null;
$css = $markup = '';
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    elseif (str_ends_with($write['target_path'], '.css') && is_string($write['payload']['data'] ?? null)) $css .= $write['payload']['data'];
}
foreach ($plan['pages'] as $page) $markup .= $page['canonical_block_markup'];
$assert(is_array($theme), 'theme.json written');
$assert(str_contains($css, '>.wp-block-button__link:not([style*="radius"]){border-radius:revert!important}'), 'the text-like button keeps its user-agent corner');
$assert(substr_count($markup, '"blocksEngineControlLabel":true') >= 3, 'each form action publishes as its native control');
$button = $theme['styles']['elements']['button'] ?? array();
$assert('12px' === ($button['border']['radius'] ?? null), 'the shared corner is the button element radius: ' . json_encode($button));
$assert(!isset($button['color']), 'no colour is shared, so none is projected: ' . json_encode($button));
echo "mixed paint rounded button element ok\n";
