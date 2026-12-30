<?php
declare(strict_types=1);

// A listing card that is one link around its fields (<a class="card" href>)
// loses its link when it becomes a Query Loop row: the overlay read-more
// carries each post's permalink instead. The unlinked wrapper is then a plain
// classed <div>, so the post template saves it as a core Group, not as the
// generated layout-shell block the <a> needed at page level (#8257).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$failures = array();
foreach (array(
    'text card' => array('card', false),
    'grid card with image' => array('group grid gap-6 md:grid-cols-[280px_1fr]', true),
) as $variant => [$class, $image]) {
    $files = array('index.html' => '<main><h1>Home</h1><a href="/news/">News</a></main>');
    $cards = '';
    foreach (array('alpha' => 'Alpha', 'beta' => 'Beta') as $slug => $title) {
        $img = $image ? '<img src="/media/' . $slug . '.png" alt="' . $title . '" width="800" height="600">' : '';
        $cards .= '<a class="' . $class . '" href="/news/' . $slug . '/">' . $img . '<div><time>1 October 2026</time><h2>' . $title . '</h2><p>' . $title . ' summary.</p></div></a>';
        $files['news/' . $slug . '/index.html'] = '<main><article>' . $img . '<time>1 October 2026</time><h1>' . $title . '</h1><p>' . $title . ' summary.</p><p>' . $title . ' full story.</p></article></main>';
        $files['media/' . $slug . '.png'] = $png;
    }
    $files['news/index.html'] = '<style>.grid{display:grid}.gap-6{gap:1.5rem}</style><main><h1>News</h1><div>' . $cards . '</div></main>';
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $markup = (string) (array_column($plan['pages'], null, 'source_path')['news/index.html']['canonical_block_markup'] ?? '');
    preg_match('/<!-- wp:post-template[^>]*-->(.*)<!-- \/wp:post-template -->/s', $markup, $template);
    $row = $template[1] ?? '';
    $quotedClass = preg_quote(htmlspecialchars($class, ENT_QUOTES, 'UTF-8'), '/');
    $checks = array(
        'query loop' => '' !== $row,
        'no generated block in the row' => 0 === preg_match('/<!-- wp:(?!core\/)[a-z0-9-]+\/[a-z0-9-]+/', $row),
        'card is a core group' => 1 === preg_match('/^<!-- wp:group \{"className":"' . preg_quote($class, '/') . ' blocks-engine-listing-card"\} --><div class="wp-block-group ' . $quotedClass . ' blocks-engine-listing-card">/', $row),
        'overlay link is the card\'s last child' => str_ends_with($row, '<!-- wp:read-more {"className":"blocks-engine-listing-overlay","content":"<span aria-hidden=\"true\"></span>"} /--></div><!-- /wp:group -->'),
        'no static card link' => !str_contains($row, 'href="/news/'),
    );
    if ($image) $checks['featured image'] = str_contains($row, '<!-- wp:post-featured-image');
    foreach ($checks as $check => $passed) if (!$passed) $failures[] = $variant . ': ' . $check;
}
foreach ($failures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . "\n");
if (array() !== $failures) exit(1);
echo "listing-linked-card-core-group: passed\n";
