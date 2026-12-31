<?php
declare(strict_types=1);

// A dropdown the source keeps open on the pages of its own section, through a
// class it writes there, opens on those pages after import (#10474).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$styles = static function (string $css, array $own = array('dropdown active open', ''), array $below = array('dropdown open', 'active')): string {
    $page = static fn (string $item, string $six, string $title): string => '<!doctype html><html><head><title>' . $title . '</title><style>.nav{display:flex;list-style:none}.dropdown{position:relative}.panel{display:none;position:absolute}.dropdown:hover .panel{display:block}' . $css . '</style></head><body><header><nav><ul class="nav"><li><a href="/index.html">One</a></li><li class="' . $item . '"><a href="/five.html">Five</a><ul class="panel"><li class="' . $six . '"><a href="/six.html">Six</a></li></ul></li></ul></nav></header><main><h1>' . $title . '</h1></main></body></html>';
    $files = array();
    foreach (array('index' => array('dropdown', ''), 'five' => $own, 'six' => $below, 'seven' => array('dropdown', '')) as $name => [$item, $six]) {
        $files[] = array('path' => $name . '.html', 'kind' => 'html', 'content' => $page($item, $six, ucfirst($name)));
    }
    return (string) json_encode((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray(), JSON_UNESCAPED_SLASHES);
};
$open = '/section-open-[a-f0-9]+\.current-menu-item>\.wp-block-navigation__submenu-container\{visibility:visible/';
$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};

$kept = $styles('.dropdown.open .panel{display:block}.dropdown.open{background:#c40}');
$check(1 === preg_match($open, $kept), 'the panel shows on the pages of its section');
$check(1 === preg_match('/section-open-[a-f0-9]+\.current-menu-item\{background:[^}]*#c40/', $kept), 'the item keeps the colour it has there');
$check(0 === preg_match($open, $styles('.dropdown.open{background:#c40}')), 'a class that only paints the item opens nothing');

// The parent's own page can keep its panel closed; the pages below it open it.
$below = $styles('.dropdown.open .panel{display:block}', array('dropdown p2" aria-current="page', ''), array('dropdown p2 open', 'p2" aria-current="page'));
$check(0 === preg_match($open, $below), "the parent's own page keeps the panel closed");
$check(1 === preg_match('/section-open-below-[a-f0-9]+\.current-menu-item:has\(>\.wp-block-navigation__submenu-container \[aria-current=[^\]]*\]\)>\.wp-block-navigation__submenu-container\{visibility:visible/', $below), 'the panel shows on the pages it names');
$check(1 === preg_match('/panel-box-[a-f0-9]+:is\([^{]*section-open-\W+\.current-menu-item:where\(:not\(\[class\*=\W+blocks-engine-navigation-section-open-below-\W+\),:has\(>\.wp-block-navigation__submenu-container \[aria-current=/', $below), "closed on its parent's own page, it has no box there");

if ($failures) exit(1);
echo "Navigation section dropdown open passed\n";
