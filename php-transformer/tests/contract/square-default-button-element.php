<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Buttons that render the square default vote that corner: the element owns
// it, rather than the minority rounded chip's radius or nothing at all.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = (new ArtifactCompiler())->compile(require dirname(__DIR__) . '/fixtures/design-system/square-default-buttons.php')->toArray()['source_reports']['wordpress_site_plan'];
$theme = null;
$markup = '';
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
foreach ($plan['pages'] as $page) $markup .= $page['canonical_block_markup'];
$assert(is_array($theme), 'theme.json written');
$button = $theme['styles']['elements']['button'] ?? array();
$assert(in_array($button['border']['radius'] ?? null, array('0', '0px'), true), 'square default is the button element corner: ' . json_encode($button));
preg_match_all('/<!-- wp:button (\{.*?\}) -->(.*?)<!-- \/wp:button -->/s', $markup, $matches, PREG_SET_ORDER);
$assert(count($matches) >= 12, 'every source control is a core/button');
foreach ($matches as $match) {
    $radius = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['style']['border']['radius'] ?? null;
    if (str_contains($match[2], 'Offers')) $assert('24px' === $radius, 'the rounded chip keeps its own corner');
}
echo "square default button element ok\n";
