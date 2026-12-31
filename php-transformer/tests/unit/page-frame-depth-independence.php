<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The boxes pages share around their content are saved alike on every page:
// one page's depth or wrapper ratio must not fold them into a layout shell.
// Budgets still fold a page's own wrappers, and a page without peers has no
// shared frame, so its outer wrappers still fold.
$nest = static function (string $class, int $levels, string $inner, string $beside = ''): string {
    for ($i = $levels; $i > 0; --$i) $inner = '<div class="shade ' . $class . '-' . $i . '">' . $beside . $inner . '</div>';
    return $inner;
};
// Levels that each hold a paragraph of their own: no run of them can fold.
$deep = static fn (int $levels): string => $nest('level', $levels, '<p>Leaf</p>', '<p>Copy</p>');
$frame = static fn (string $content): string => '<div class="frame shade"><div class="edge shade"><p>Top</p>' . $content . '</div></div>';
// Chrome that differs between pages too: a current menu item, related posts.
$post = static fn (string $current, int $related, string $content): string => '<div class="site shade"><div class="wrap">'
    . '<header class="top shade"><p class="' . $current . '">Menu</p></header>'
    . '<div class="area shade"><main class="main shade">' . $content . '</main></div>'
    . '<aside class="side shade">' . str_repeat('<p>Related</p>', $related) . '</aside></div></div>';
// Empty painted boxes hold no content, so they raise the wrapper ratio.
$visual = $nest('art', 7, '<div style="background:red;min-height:20px"></div>');
// The content's branch alone is over the wrapper ratio, the page with its bar is not.
$bar = static fn (string $content): string => '<div class="site shade"><div class="bar shade">' . str_repeat('<p>Copy</p>', 12) . '</div><div class="body shade">' . $content . '</div></div>';

$cases = array(
    'one page is a level over the budget that folding its frame would meet' => array(
        'pages' => array($frame($deep(17)), $frame($deep(18)), $frame($deep(19))),
        'shells' => array(0, 0, 0),
        'depths' => array(20, 21, 22),
    ),
    'a frame around varying chrome' => array(
        'pages' => array($post('a', 1, $deep(2)), $post('b', 3, $deep(16)), $post('c', 2, $deep(17))),
        'shells' => array(0, 0, 0),
        'depths' => array(7, 21, 22),
    ),
    'a frame of containers above a region, against the local budget' => array(
        'pages' => array(
            '<div class="app shade"><div class="view shade"><main class="page shade">' . $deep(1) . '</main></div></div>',
            '<div class="app shade"><div class="view shade"><main class="page shade">' . $deep(5) . '</main></div></div>',
        ),
        'shells' => array(0, 0),
        'depths' => array(5, 9),
    ),
    'one short page is over the wrapper ratio' => array(
        'pages' => array($frame($deep(3)), $frame($visual)),
        'shells' => array(0, 0),
        'depths' => array(6, 10),
    ),
    'own wrappers that fold for the wrapper ratio' => array(
        'pages' => array($frame($deep(3)), $frame($nest('own', 3, '<p>Copy</p>' . $visual))),
        'shells' => array(0, 1),
        'depths' => array(6, 11),
        'native' => array('frame', 'edge'),
    ),
    'own wrappers on a page within the wrapper ratio' => array(
        'pages' => array($bar($deep(3)), $bar($nest('own', 3, '<p>Copy</p>' . $visual))),
        'shells' => array(0, 0),
        'depths' => array(6, 13),
    ),
    'own content that folds into the depth budget' => array(
        'pages' => array($frame($deep(2)), $frame($nest('own', 6, $deep(14)))),
        'shells' => array(0, 1),
        'depths' => array(5, 18),
        'native' => array('frame', 'edge'),
    ),
    'folding own wrappers cannot meet the budget with the frame still present' => array(
        'pages' => array($frame($deep(2)), $frame($nest('own', 2, $deep(18)))),
        'shells' => array(0, 0),
        'depths' => array(5, 23),
        'native' => array('frame', 'edge'),
    ),
    'own wrappers within the budget once the frame is not counted' => array(
        'pages' => array($frame($deep(2)), $frame($nest('own', 4, $deep(14)))),
        'shells' => array(0, 0),
        'depths' => array(5, 21),
        'native' => array('frame', 'edge'),
    ),
    'own wrappers that exactly meet the budget below the frame' => array(
        'pages' => array($frame($deep(2)), $frame($nest('own', 5, $deep(14)))),
        'shells' => array(0, 0),
        'depths' => array(5, 22),
        'native' => array('frame', 'edge'),
    ),
    'boxes with different attributes are no shared frame' => array(
        'pages' => array($frame($deep(2)), str_replace('frame shade', 'other shade', $frame($deep(18)))),
        'shells' => array(0, 1),
        'depths' => array(5, 20),
    ),
    'a page compiled alone at the budget' => array('pages' => array($frame($deep(17))), 'shells' => array(0), 'depths' => array(20)),
    'a page compiled alone a level over it' => array('pages' => array($frame($deep(18))), 'shells' => array(1), 'depths' => array(20)),
    'a page compiled alone beyond its reach' => array('pages' => array($frame($deep(19))), 'shells' => array(0), 'depths' => array(22)),
);

$depth = static function (string $markup): int {
    $level = $deepest = 0;
    preg_match_all('~<!-- (/?)wp:.*?(/?) -->~s', $markup, $comments, PREG_SET_ORDER);
    foreach ($comments as [, $closes, $void]) {
        if ('' !== $closes) { --$level; continue; }
        $deepest = max($deepest, $level + 1);
        if ('' === $void) ++$level;
    }
    return $deepest;
};
// A capture numbers every element, each page by its own count.
$number = static function (string $body, int $next): string {
    return (string) preg_replace_callback('/<[a-z]+\b/', static function (array $tag) use (&$next): string {
        return $tag[0] . ' data-blocks-engine-node-id="n' . $next++ . '"';
    }, $body);
};
foreach ($cases as $name => $case) {
    $case['pages'] = array_map($number, $case['pages'], array_map(static fn (int $index): int => 10 * $index + 1, array_keys($case['pages'])));
    $cases[$name . ', in a numbered capture'] = $case;
}
$failures = array();
foreach ($cases as $name => $case) {
    $files = array();
    foreach ($case['pages'] as $index => $body) {
        $files[] = array(
            'path' => 0 === $index ? 'index.html' : 'page-' . $index . '.html',
            'content' => '<!doctype html><html><head><title>Page ' . $index . '</title><style>.shade{padding:1px}.wrap{position:relative}</style></head><body>' . $body . '</body></html>',
        );
    }
    $artifact = array('entrypoint' => 'index.html', 'files' => $files);
    $compiler = new ArtifactCompiler();
    $whole = array_column($compiler->compile($artifact)->toArray()['source_reports']['wordpress_site_plan']['pages'], 'canonical_block_markup', 'source_path');
    // Workers that convert one page at a time must agree with the whole compile.
    $shared = $compiler->prepareShared($artifact);
    $staged = array();
    foreach ($compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)) as $receipt) $staged += array_map(static fn (array $document): string => $document['serialized_blocks'], $receipt['compiled_documents']);
    foreach (array('whole' => $whole, 'staged' => $staged) as $driver => $documents) {
        $saved = array('shells' => array(), 'depths' => array());
        foreach ($files as $index => $file) {
            $markup = $documents[$file['path']];
            $saved['shells'][] = substr_count($markup, '/layout-shell {');
            $saved['depths'][] = $depth($markup);
            foreach ($case['native'] ?? array() as $class) {
                if (!preg_match('/<!-- wp:group \{"className":"' . $class . ' shade/', $markup)) $failures[] = "{$name} ({$driver}): page {$index} must save .{$class} as a native Group.";
            }
        }
        foreach ($saved as $measure => $counts) {
            if ($case[$measure] !== $counts) $failures[] = "{$name} ({$driver}): expected {$measure} " . json_encode($case[$measure]) . ', got ' . json_encode($counts);
        }
    }
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "Page frame depth independence passed\n";
