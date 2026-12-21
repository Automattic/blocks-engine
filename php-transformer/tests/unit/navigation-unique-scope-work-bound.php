<?php
/**
 * A menu toggle owns the navigation that is the only menu of one of its
 * ancestor scopes. The uniqueness check runs for every toggle, every ancestor
 * scope and every navigation; comparing each menu of a scope with every other
 * one made it quadratic in the scope's menus. A captured mega-menu drawer
 * holds hundreds of sibling link lists, and that check dominated a captured
 * page's compile (minutes for one page).
 *
 * The contract: one containment check per scope element at most, and the
 * verdict is unchanged (one outermost menu is unique, two are not).
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$menu = static fn (int $index): string => '<nav><ul>'
    . '<li><a href="/' . $index . '-a">Menu ' . $index . ' A</a></li>'
    . '<li><a href="/' . $index . '-b">Menu ' . $index . ' B</a></li>'
    . '<li><a href="/' . $index . '-c">Menu ' . $index . ' C</a></li>'
    . '</ul></nav>';

$compilation = new HtmlCompilation();
$compilation->transform('<!doctype html><html><body>' . $menu(0) . '</body></html>');
$suppressor = (new ReflectionProperty(HtmlCompilation::class, 'navigationToggleSuppressor'))->getValue($compilation);
$assert($suppressor instanceof NavigationToggleSuppressor, 'The compilation exposes its navigation toggle suppressor.');
$unique = new ReflectionMethod(NavigationToggleSuppressor::class, 'isUniqueNavigationInScope');

$scopeOf = static function (string $markup): array {
    $document = new DOMDocument();
    $document->loadHTML('<!doctype html><html><body><div id="scope">' . $markup . '</div></body></html>', LIBXML_NOERROR);
    $scope = $document->getElementById('scope');
    return array($scope, $scope->getElementsByTagName('*')->length, $document->getElementsByTagName('nav'));
};

// A drawer of 200 sibling menus: no menu is the unique one of the drawer.
[$scope, $elements, $navigations] = $scopeOf(implode('', array_map($menu, range(1, 200))));
$suppressor->navigationScopeContainmentChecks = 0;
$assert(false === $unique->invoke($suppressor, $scope, $navigations->item(0)), 'Sibling menus are not unique in their drawer.');
$checks = $suppressor->navigationScopeContainmentChecks;
$assert($checks <= $elements, sprintf('Sibling menus take at most one containment check per scope element (%d elements, got %d).', $elements, $checks));

// One menu holding 200 nested submenus is the unique menu of its scope, for
// itself and for any of its submenus.
$nested = '<nav><ul>' . implode('', array_map(static fn (int $index): string => '<li><a href="/' . $index . '">Item ' . $index . '</a>' . $menu($index) . '</li>', range(1, 200))) . '</ul></nav>';
[$scope, $elements, $navigations] = $scopeOf('<p>Intro</p>' . $nested . '<p>Outro</p>');
$suppressor->navigationScopeContainmentChecks = 0;
$assert(true === $unique->invoke($suppressor, $scope, $navigations->item(0)), 'The outermost menu is unique in its scope.');
$assert(true === $unique->invoke($suppressor, $scope, $navigations->item(150)), 'A submenu belongs to the unique outermost menu.');
$checks = $suppressor->navigationScopeContainmentChecks;
$assert($checks <= 2 * $elements, sprintf('Nested menus take at most one containment check per scope element (%d elements, two calls, got %d).', $elements, $checks));

// A scope without a menu has no unique navigation.
[$scope, , ] = $scopeOf('<p>Copy</p><p>More copy</p>');
$assert(false === $unique->invoke($suppressor, $scope, $navigations->item(0)), 'A scope without a menu has no unique navigation.');

echo "navigation-unique-scope-work-bound: {$assertions} assertions passed\n";
