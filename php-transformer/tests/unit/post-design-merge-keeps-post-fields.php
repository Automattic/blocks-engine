<?php
declare(strict_types=1);

/**
 * Merging post layouts never moves the title, date or featured image that most
 * posts render from their shared template into each post's content.
 *
 * Seen when one post of a layout wrote its wrapper differently, and when two
 * layouts differed only in a literal author name above the date.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;

$assert = static function (bool $condition, string $message): void {
    if ($condition) return;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};
$template = static fn(string $author, string $wrapper): string => '<!-- wp:group {"className":"' . $wrapper . '"} --><div class="wp-block-group ' . $wrapper . '"><!-- wp:post-title {"level":1} /--><!-- wp:paragraph --><p>By ' . $author . '</p><!-- /wp:paragraph --><!-- wp:post-date /--><!-- wp:post-featured-image /--><!-- wp:post-content /--></div><!-- /wp:group --><!-- wp:paragraph --><p>Call the office.</p><!-- /wp:paragraph -->';
/** @param array<int,string> $templates */
$layout = static function (array $templates): array {
    $members = $pages = array();
    foreach ($templates as $index => $markup) {
        $members[$index] = array('route' => array('path' => '/post-' . $index . '/'));
        $pages[$index] = $members[$index] + array('canonical_block_markup' => '<!-- wp:paragraph --><p>Body ' . $index . '</p><!-- /wp:paragraph -->');
    }
    return array('members' => $members, 'factored' => array('pages' => $pages, 'single' => reset($templates), 'post_templates' => $templates), 'scope' => '', 'identity' => (string) array_key_first($templates), 'merge_only' => false);
};
$merge = static fn(array $layouts): array => (new ReflectionMethod(PostChrome::class, 'mergeSectionDesigns'))->invoke(null, $layouts, array());
$check = static function (array $merged, array $sizes, string $case) use ($assert): void {
    $actual = array_map(static fn(array $layout): int => count($layout['members']), $merged);
    $assert($sizes === $actual, $case . ': layouts of ' . json_encode($actual));
    $assert(count($merged) === count(array_unique(array_column($merged, 'identity'))), $case . ': each layout names its own template');
    foreach ($merged as $layout) {
        $assert(array_keys($layout['members']) === array_keys($layout['factored']['pages']), $case . ': each layout keeps its own pages');
        foreach (array('title', 'date', 'featured-image') as $field) $assert(str_contains($layout['factored']['single'], '<!-- wp:post-' . $field), $case . ': the template renders the ' . $field);
        foreach ($layout['factored']['pages'] as $index => $page) $assert(!str_contains($page['canonical_block_markup'], '<!-- wp:post-') && str_contains($page['canonical_block_markup'], 'Body ' . $index), $case . ': post ' . $index . ' keeps only its body');
    }
};

$ada = $template('Ada', 'page');
$check($merge(array($layout(array(1 => $ada, 2 => $ada, 3 => $ada, 4 => $template('Ada', 'page wide'))))), array(3, 1), 'one post with another wrapper');
$grace = $template('Grace', 'page');
$check($merge(array($layout(array(1 => $ada, 2 => $ada, 3 => $ada)), $layout(array(5 => $grace, 6 => $grace)))), array(3, 2), 'two authors');
$check($merge(array($layout(array(1 => $ada, 2 => $ada, 3 => $ada)), $layout(array(5 => $grace, 6 => $grace, 7 => $template('Grace', 'page wide'))))), array(3, 2, 1), 'two authors and another wrapper');
// No majority: two wrappers in equal parts, each with several image widths.
$wide = static fn(string $markup, int $width): string => str_replace('post-featured-image /', 'post-featured-image {"width":"' . $width . 'px"} /', $markup);
$shell = $template('Ada', 'page wide');
$check($merge(array($layout(array(1 => $wide($ada, 800), 2 => $wide($ada, 800), 3 => $wide($ada, 894), 4 => $wide($ada, 894), 5 => $wide($shell, 800), 6 => $wide($shell, 800), 7 => $wide($shell, 894), 8 => $wide($shell, 894))))), array(2, 2, 2, 2), 'two wrappers with two image widths');
// Differences outside the post fields still share one template per wrapper.
$note = static fn(string $markup, string $text): string => str_replace('<!-- wp:post-content /-->', '<!-- wp:post-content /--><!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->', $markup);
$check($merge(array($layout(array(1 => $note($ada, 'Visit us.'), 2 => $note($ada, 'Visit us.'), 3 => $note($ada, 'Write to us.'), 4 => $note($ada, 'Write to us.'), 5 => $note($shell, 'Visit us.'), 6 => $note($shell, 'Visit us.'), 7 => $note($shell, 'Write to us.'), 8 => $note($shell, 'Write to us.'))))), array(4, 4), 'two wrappers with two notes');

echo "post-design-merge-keeps-post-fields: ok\n";
