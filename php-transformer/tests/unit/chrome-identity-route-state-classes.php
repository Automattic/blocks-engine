<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// A header's submenu panel can stay a list of groups (not a Navigation
// block), as when it holds device-only copies of its items. The responsive
// capture names a class seen only in the small-viewport document by an
// alias of its hash, so each route carries aliases for its own disclosed
// panel and current item. An alias of a route-state class is route state:
// a disclosure or current-state class, or a class in the same chrome that
// names a current state (here on the item's desktop copy).
$alias = static fn(string $class): string => CaptureEvidence::RESPONSIVE_CLASS_PREFIX . substr(hash('sha256', $class), 0, 12);
$header = static function (string $panel, string $mobile, string $desktop = ''): string {
    $li = static fn(string $class, string $label): string => '<!-- wp:group {"tagName":"li","className":"' . $class . '"} --><li class="wp-block-group ' . $class . '"><!-- wp:paragraph --><p><a href="/' . strtolower($label) . '">' . $label . '</a></p><!-- /wp:paragraph --></li><!-- /wp:group -->';
    return '<!-- wp:group {"className":"site-top"} --><div class="wp-block-group site-top">'
        . '<!-- wp:group {"className":"' . $panel . '"} --><div class="wp-block-group ' . $panel . '">'
        . '<!-- wp:group {"tagName":"ul","className":"menu"} --><ul class="wp-block-group menu">'
        . $li(trim('menu-item ' . CaptureEvidence::DESKTOP_ONLY_CLASS . ' ' . $desktop), 'Beta') . $li(trim('menu-item ' . CaptureEvidence::MOBILE_ONLY_CLASS . ' ' . $mobile), 'Beta')
        . '</ul><!-- /wp:group --></div><!-- /wp:group --></div><!-- /wp:group -->';
};

$assert(ChromeIdentity::markup($header('menu-wrap', '')) === ChromeIdentity::markup($header('menu-wrap ' . $alias('open'), $alias('current'))), 'Aliases of disclosure and current-state classes are not chrome identity.');
$assert(ChromeIdentity::markup($header('menu-wrap', '', 'nav-current')) === ChromeIdentity::markup($header('menu-wrap', $alias('nav-current'), 'nav-current')), 'An alias of a current-state class the chrome carries is not chrome identity.');

// An alias of any other class is sampled evidence and still tells two headers apart.
$assert(ChromeIdentity::markup($header('menu-wrap', '')) !== ChromeIdentity::markup($header('menu-wrap', $alias('menu-item-featured'))), 'Aliases of authored classes remain chrome identity.');

echo "chrome identity route state classes: ok\n";
