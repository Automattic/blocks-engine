<?php
declare(strict_types=1);

// French WordPress abbreviates décembre as `Déc`. A post date whose source
// writes the abbreviated month in lower case prints it that way.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingReadMoreProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
};
$attrs = static function (string $date) use ($assert): array {
    $block = PostBlocks::date('<!-- wp:paragraph {"className":"meta"} --><p class="meta">' . $date . '</p><!-- /wp:paragraph -->');
    $assert(1 === preg_match('/^<!-- wp:post-date (\{.*\}) \/-->$/', $block, $match), "{$date} becomes a post date: {$block}");
    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
};
foreach (array(
    '4 déc. 2025' => true, '12 mai 2025' => false, '4 Déc. 2025' => false, 'Dec 4, 2025' => false,
    // WordPress writes a full French month in lower case itself, and \d\e holds no month.
    '4 décembre 2025' => false, '12 de julio de 2024' => false, '12 de jul. de 2024' => true, '2025-12-04' => false,
) as $date => $marked) {
    $actual = $attrs($date);
    if ('12 mai 2025' === $date) $marked = str_contains($actual['format'], 'M');
    $assert($marked === isset($actual['metadata']['blocksEngineLowercaseDate']), "{$date}: " . json_encode($actual, JSON_UNESCAPED_UNICODE));
}

$filters = array();
function add_filter(string $hook, callable $callback): void { $GLOBALS['filters'][$hook][] = $callback; }
eval(ListingReadMoreProjection::bootstrap(false, false, true));
$assert(array('render_block_core/post-date') === array_keys($filters) && 1 === count($filters['render_block_core/post-date']), 'the date filter needs no link carrier');
$render = $filters['render_block_core/post-date'][0];
$plain = '<p class="Meta wp-block-post-date"><span class="By"><time datetime="2025-12-04T00:00:00+00:00">4 Déc. 2025</time></span></p>';
$marked = array('attrs' => $attrs('4 déc. 2025'));
$assert(str_replace('Déc', 'déc', $plain) === $render($plain, $marked), 'only the printed date is lowered: ' . $render($plain, $marked));
$assert($plain === $render($plain, array('attrs' => array('format' => 'j M. Y'))), 'an unmarked date keeps the case WordPress prints');
fwrite(STDOUT, "post date lowercase month tests: passed\n");
