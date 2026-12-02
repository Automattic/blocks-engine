<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellExtraction;

// Responsive header variants are extracted in place first, which shortens the
// page. A footer authored as two byte-identical copies is removed later by its
// recorded offsets, so those offsets must follow the shortened page.
$group = static fn(string $tag, string $class, string $inner): string => '<!-- wp:group {"tagName":"' . $tag . '","className":"' . $class . '"} --><' . $tag . ' class="wp-block-group ' . $class . '">' . $inner . '</' . $tag . '><!-- /wp:group -->';
$paragraph = static fn(string $text): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$header = static fn(string $class, string $label): string => $group('header', $class, $paragraph($label));
$footer = $group('footer', 'site-footer', $paragraph('Footer copy'));
$pages = array();
foreach (array('index.html' => 'Welcome', 'contact/index.html' => 'Write to us') as $path => $body) {
    $markup = $group('div', 'page-frame', $header('wide-header', 'Wide menu') . $header('narrow-header', 'Narrow menu') . $group('main', 'page-main', $paragraph($body)) . $footer . $footer);
    $first = strpos($markup, $footer);
    $second = strpos($markup, $footer, $first + 1);
    $pages[] = array(
        'source_path' => $path,
        'post_type' => 'page',
        'canonical_block_markup' => $markup,
        'shell_candidates' => array(array(
            'area' => 'footer',
            'markup' => $footer,
            'template_part_markup' => $footer,
            // A source artifact supplies the shared identity, so removal cannot
            // re-find the copies by identity and relies on their offsets.
            'identity_markup' => 'source-artifact-footer',
            'source_path' => $path,
            'source_hash' => hash('sha256', $footer),
            'nested_shell' => true,
            'device_document_bundle' => false,
            'offset' => $first,
            'length' => strlen($footer),
            'additional_ranges' => array(array('offset' => $second, 'length' => strlen($footer), 'markup' => $footer)),
        )),
    );
}

$shells = new ShellExtraction(new RouteLinks('', '', array(), array(), null, array(), array()));
$inline = $shells->inlineSharedShells($pages, array(), array());
if (2 !== count($inline['parts'])) throw new RuntimeException('Both responsive header variants must be extracted in place.');
foreach ($inline['pages'] as $page) {
    $candidate = $page['shell_candidates'][0];
    $ranges = array_merge(array($candidate), $candidate['additional_ranges']);
    foreach ($ranges as $range) {
        if ($footer !== substr($page['canonical_block_markup'], $range['offset'], $range['length'])) throw new RuntimeException("Footer candidate offsets must follow header extraction on {$page['source_path']}.");
    }
}

$shared = $shells->sharedShells($inline['pages']);
foreach ($shared['pages'] as $page) {
    if (str_contains($page['canonical_block_markup'], 'Footer copy')) throw new RuntimeException("Footer copies must leave {$page['source_path']}.");
}
if (array('footer') !== array_column($shared['parts'], 'area')) throw new RuntimeException('The footer must become one shared part.');
echo "Shell candidate offsets after inline extraction: passed\n";
