<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellExtraction;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;

// Each route holds a phone header and a desktop header with the same menu. An
// article's own first header row is its desktop copy, while the header compiled
// from the source at position one is the phone copy.
$header = static fn(string $id, string $class): string => '<!-- wp:group {"tagName":"header","anchor":"' . $id . '","className":"' . $class . '"} --><header class="wp-block-group ' . $class . '" id="' . $id . '"><!-- wp:paragraph --><p>Home</p><!-- /wp:paragraph --></header><!-- /wp:group -->';
$document = static fn(string $device, string $inner): string => '<!-- wp:group {"className":"data-blocks-engine-capture-' . $device . '-document"} --><div class="wp-block-group data-blocks-engine-capture-' . $device . '-document">' . $inner . '</div><!-- /wp:group -->';
$phone = $header('site-header--data-blocks-engine-capture-mobile', 'phone-header');
$desktop = $header('site-header', 'desktop-header');
$row = static fn(string $path, string $page, string $markup, array $context): array => array('area' => 'header', 'markup' => $markup, 'identity_markup' => ChromeIdentity::markup($markup), 'template_part_markup' => $markup, 'source_path' => $path, 'offset' => (int) strpos($page, $markup), 'length' => strlen($markup), 'ancestor_context' => $context);
$article = $document('desktop', $desktop);
$desktopClass = 'data-blocks-engine-capture-desktop-document';
$pages = array(
    array('source_path' => 'index.html', 'canonical_block_markup' => $phone, 'shell_candidates' => array($row('index.html', $phone, $phone, array()))),
    array('source_path' => 'article.html', 'canonical_block_markup' => $article, 'shell_candidates' => array($row('article.html', $article, $desktop, array('classes' => array($desktopClass))))),
    // Its header differs from the other article's, so the rows have two identities.
    array('source_path' => 'other.html', 'canonical_block_markup' => str_replace('desktop-header', 'other-header', $article), 'shell_candidates' => array()),
);
$artifact = array('area' => 'header', 'source_path' => 'header.html', 'canonical_block_markup' => $phone, 'placement' => array('variant' => 1, 'equal_source_identity' => true, 'source_paths' => array('index.html', 'article.html')));
$result = (new ShellExtraction(new RouteLinks('', '', array(), array(), null, array(), array())))->withSourceSharedShellIdentity($pages, array($artifact));
[$phoneIdentity, $desktopIdentity] = array($result[0]['shell_candidates'][0]['identity_markup'], $result[1]['shell_candidates'][0]['identity_markup']);
if ($phoneIdentity === $desktopIdentity) throw new RuntimeException('A desktop header must not take the identity of the phone header compiled at the same position.');
if (!str_contains($desktopIdentity, 'desktop-header')) throw new RuntimeException('The desktop header keeps its own identity: ' . $desktopIdentity);
