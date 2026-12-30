<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\StylesheetScopes;

$documents = array();
foreach (array('first', 'second') as $name) {
    $documents[$name] = array('source_path' => $name, 'route' => array('path' => '/' . $name));
}
$sheet = static fn(string $page, string $css): array => array(
    'source' => 'engine-support',
    'kind' => 'css',
    'compilation' => array('scope' => 'page', 'id' => $page),
    'content' => $css,
);
$red = '.button{color:red}';
$blue = '.button{color:blue}';
$assets = StylesheetScopes::assign(array($sheet('first', $red . $blue . $red), $sheet('second', $blue)), $documents);
if (array_column($assets, 'content') !== array($red, $blue, $red) || count(array_unique(array_column($assets, 'target_path'))) !== 3) {
    throw new RuntimeException('Both copies around the shared override need distinct targets in cascade order.');
}
