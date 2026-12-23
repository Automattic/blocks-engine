<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

// Compaction groups an authored text class with the generated subject that
// stands for it inside the shared header. Only the generated arm is chrome:
// the authored arm must stay before the page's own later, equal-weight rule.
$role    = 'blocks-engine-role-semantic';
$subject = 'blocks-engine-subject-class-0123456789ab';
$header  = '.' . $subject . ':where(.' . $role . '.blocks-engine-subject)';
$css     = ':is(.copy:not(:where(.' . $role . ')),' . $header . '){white-space:normal}.single-line{white-space:nowrap}';
$assets  = array(array('kind' => 'css', 'content' => $css, 'source_path' => 'style.css', 'path' => 'style.css', 'target_path' => 'assets/style.css'));
$parts   = array(array(
    'slug' => 'header',
    'placement' => array('kind' => 'shared_shell'),
    'canonical_block_markup' => '<!-- wp:paragraph {"className":"' . $role . ' blocks-engine-subject ' . $subject . '"} --><p class="' . $role . ' blocks-engine-subject ' . $subject . '">Menu</p><!-- /wp:paragraph -->',
));
$pages   = array(array(
    'source_path' => 'index.html',
    'canonical_block_markup' => '<!-- wp:paragraph {"className":"copy single-line"} --><p class="copy single-line">Body</p><!-- /wp:paragraph -->',
));
$projected = SharedChromeStylesheets::project($assets, $parts, $pages);
$shared    = $route = '';
foreach ($projected as $asset) {
    if (str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome')) $shared .= $asset['content'];
    else $route .= $asset['content'];
}
if (!str_contains($shared, $subject)) throw new RuntimeException('The shared header keeps its generated arm: ' . $shared);
if (str_contains($shared, '.copy')) throw new RuntimeException('Page text must not be restyled by the later shared stylesheet: ' . $shared);
if (!str_contains($route, '.copy') || strpos($route, '.copy') > strpos($route, '.single-line')) throw new RuntimeException('The page arm keeps its source position: ' . $route);
if (str_contains($route, $subject . ':where')) throw new RuntimeException('The chrome arm is not delivered twice: ' . $route);

// A list whose arms all belong to the header stays one grouped rule.
$other = 'blocks-engine-subject-class-ba9876543210';
$assets[0]['content'] = ':is(.' . $subject . ',.' . $other . '){white-space:normal}';
$parts[0]['canonical_block_markup'] .= '<!-- wp:paragraph {"className":"' . $other . '"} --><p class="' . $other . '">More</p><!-- /wp:paragraph -->';
$whole = implode('', array_column(SharedChromeStylesheets::project($assets, $parts, $pages), 'content'));
if (1 !== substr_count($whole, 'white-space:normal') || !str_contains($whole, ':is(.' . $subject)) throw new RuntimeException('An all-chrome list stays grouped: ' . $whole);
echo "Shared chrome grouped route arm passed\n";
