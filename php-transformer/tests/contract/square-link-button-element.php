<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A link that paints a box but states no corner renders square, and its
// core/button restates that corner. It votes for the button element like a
// square native button does, so the shared base rule styles new buttons.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('square-link-button-element: ' . $message);
};
$compile = static function (string $link): array {
    $files = (require dirname(__DIR__) . '/fixtures/design-system/square-link-buttons.php')($link);
    $plan = (new ArtifactCompiler())->compile($files)->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    }
    return array($theme['styles']['elements']['button'] ?? array(), implode('', array_column($plan['pages'], 'canonical_block_markup')));
};

[$button, $markup] = $compile('padding:12px 22px;background:#16324f;color:#f3ede2');
$assert(5 === preg_match_all('/<!-- wp:button /', $markup), 'every source control is a core/button');
$assert('0px' === ($button['border']['radius'] ?? null), 'the square default is the element corner: ' . json_encode($button));
$assert(isset($button['spacing']['padding']), 'the shared padding is the element padding: ' . json_encode($button));
$assert(isset($button['color']['background'], $button['color']['text']), 'the base paint is the element paint: ' . json_encode($button));
$assert(2 === substr_count($markup, '"radius":"4px"'), 'the rounded controls keep their own corner');

[$outlined] = $compile('padding:12px 22px;border:2px solid #16324f;color:#16324f');
$assert('0px' === ($outlined['border']['radius'] ?? null), 'an outlined link shows its corner too: ' . json_encode($outlined));

[$rounded] = $compile('padding:12px 22px;background:#16324f;color:#f3ede2;border-radius:9px');
$assert('9px' === ($rounded['border']['radius'] ?? null), 'an authored corner still votes itself: ' . json_encode($rounded));

[$logical] = $compile('padding:12px 22px;background:#16324f;color:#f3ede2;border-start-start-radius:9px');
$assert('0px' !== ($logical['border']['radius'] ?? null), 'a link with one authored corner is not square: ' . json_encode($logical));
echo "square link button element ok\n";
