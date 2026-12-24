<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

// The generated functions.php names each stylesheet file once per table and
// each template part list once, however many pages load them (#4550).
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$build = static function (int $count): array {
    $pages = $assets = $parts = array();
    for ($i = 0; $i < $count; ++$i) {
        $markup = '<!-- wp:template-part {"slug":"shared-header"} /-->';
        $pages[] = array('source_path' => "page-$i.html", 'post_type' => 'page', 'route' => array('path' => "/page-$i"), 'reconciliation_identity' => hash('sha256', "page-$i"), 'canonical_block_markup' => $markup, 'metadata' => array(), 'document_metadata' => array());
    }
    for ($sheet = 0; $sheet < 10; ++$sheet) {
        // Page n skips sheet n mod 10, so no two neighbours share a sequence.
        $instances = array();
        foreach ($pages as $i => $page) if ($i % 10 !== $sheet) $instances[] = array('source_path' => $page['source_path'], 'order' => $sheet, 'media' => 3 === $sheet ? 'print' : '');
        $assets[] = array('kind' => 'css', 'source_path' => "style-$sheet.css", 'target_path' => "assets/style-$sheet.css", 'content' => ".s$sheet{color:red}", 'content_hash' => hash('sha256', "style-$sheet"), 'scopes' => array(array('kind' => 'global')), 'stylesheet_instances' => $instances);
    }
    return array($assets, $pages, ThemeBootstrap::functionsPhp($assets, array(), array(), array(), array(), $pages));
};

[$assets, $pages, $bootstrap] = $build(40);
$assert(3 === substr_count($bootstrap, 'assets/style-7.css'), 'A stylesheet path is stored once for page routes, once for the no-route fallback and once for the editor: ' . substr_count($bootstrap, 'assets/style-7.css'));

// The compact tables still give every page its own sheets, in order.
$routes = BootstrapStyles::routes($bootstrap);
$assert(40 === count($routes), 'Every page keeps its own route.');
foreach ($routes as $condition => $styles) {
    $assert(1 === preg_match("/'page-(\\d+)' ===/", $condition, $match), 'A route tests its own page: ' . $condition);
    $i = (int) $match[1];
    $expected = array();
    for ($sheet = 0; $sheet < 10; ++$sheet) if ($i % 10 !== $sheet) $expected[] = array("assets/style-$sheet.css", 3 === $sheet ? 'print' : 'all', array());
    $assert($expected === $styles, "Page $i loads its own sheets in order.");
}

// Growth per page is its scope, condition, handles and file numbers; a page
// costing a path or hash per sheet would be well past this.
[, , $larger] = $build(80);
$perPage = (strlen($larger) - strlen($bootstrap)) / 40;
$assert($perPage < 1100, 'Each added page repeats no stylesheet path or template part list: ' . $perPage . ' bytes');
echo 'stylesheet-table-size: ok (' . $perPage . " bytes per page)\n";
