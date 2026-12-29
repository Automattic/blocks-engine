<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$prepare = static function (int $routes, bool $observations): void {
    $files = array();
    for ($route = 0; $route < $routes; ++$route) {
        $headers = '';
        foreach (array('desktop', 'mobile') as $variant) {
            $items = '';
            for ($item = 0; $item < $routes; ++$item) {
                $current = $route === $item ? ' class="active" aria-current="page"' : '';
                $items .= '<a href="/page-' . $item . '.html"' . $current . '>Page ' . $item . '</a>';
            }
            $evidence = $observations ? ' data-blocks-engine-capture-width-class-' . $route . '="' . (100 + $route) . '"' : '';
            $headers .= '<header id="' . $variant . '"' . $evidence . '><nav>' . $items . '</nav></header>';
        }
        $files[] = array('path' => 'page-' . $route . '.html', 'content' => '<html><head><style>nav{display:flex}</style></head><body>' . $headers . '<main><h1>Route ' . $route . '</h1></main></body></html>');
    }
    $compiler = new ArtifactCompiler();
    $plan = $compiler->prepareShared(array('entrypoint' => 'page-0.html', 'files' => $files));
    $pages = (new ReflectionProperty($compiler, 'pages'))->getValue($compiler);
    $count = (new ReflectionProperty($pages, 'sharedShellCompilationCount'))->getValue($pages);
    if (2 !== $count) throw new RuntimeException('Expected one shell compile per variant, got ' . $count);
    $shells = $plan['shared_reduction']['inline_shell_compilation']['artifacts'];
    if (2 !== count($shells)) throw new RuntimeException('Expected two shared header variants.');
    foreach ($shells as $shell) {
        if ($routes !== count($shell['source_paths'])) throw new RuntimeException('Every route must share each variant.');
    }
};
foreach (array(4, 6) as $routes) {
    $prepare($routes, false);
    $prepare($routes, true);
}

// Three pages load the header's rule on its own; the fourth holds it in a longer style.
$shared = static function (string $fourth): array {
    $files = array();
    foreach (array('one', 'two', 'three', 'four') as $name) {
        $style = '<style data-kind="panel">' . ('four' === $name ? $fourth : '#bar { --bar-height: 40px; }') . '</style>';
        $files[] = array('path' => $name . '.html', 'content' => '<html><head>' . $style . '</head><body><header id="bar"><p>Pottery studio</p></header><main><h1>' . $name . '</h1></main></body></html>');
    }
    $plan = (new ArtifactCompiler())->prepareShared(array('entrypoint' => 'one.html', 'files' => $files));
    return array_merge(...array_column($plan['shared_reduction']['inline_shell_compilation']['artifacts'], 'source_paths'));
};
foreach (array(
    ".item { color: red; }\n#bar { --bar-height: 40px; }" => true,
    "#bar { --bar-height: 40px; }\n.item { color: red; }" => true,
    '.item { color: red; }' => false,
    '#bar { --bar-height: 50px; }' => false,
    '@media print { #bar { --bar-height: 40px; } }' => false,
    '.menu #bar { --bar-height: 40px; }' => false,
) as $fourth => $joins) {
    if ($joins !== in_array('four.html', $shared($fourth), true)) throw new RuntimeException(($joins ? 'Must share' : 'Must not share') . ' the header: ' . $fourth);
}
echo "Shared shell shapes contract passed.\n";
