<?php
declare(strict_types=1);

/** Core's title stylesheet outranks a source `a` rule, so a theme with title blocks leaves it out. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function wp_styles(): object
{
    global $core;
    return $core;
}
function add_action(string $hook, callable $callback, int $priority = 10): void
{
    $callback();
}

$srcAfter = static function (array $files): string|false {
    global $core;
    $core = new class {
        public object $title;
        public function query(string $handle): object|false { return 'wp-block-post-title' === $handle ? $this->title : false; }
    };
    $core->title = (object) array( 'src' => '/wp-includes/blocks/post-title/style.css' );
    $plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray()['source_reports']['wordpress_site_plan'];
    $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '';
    if ( 1 === preg_match("/^add_action\( 'init', [^\n]*wp-block-post-title[^\n]*$/m", $bootstrap, $line) ) {
        eval($line[0]);
    }
    return $core->title->src;
};

$page  = static fn (string $head, string $body): string => '<!doctype html><html><head><title>T</title><style>a{font-weight:600}</style>' . $head . '</head><body><main>' . $body . '</main></body></html>';
$files = array();
$cards = '';
foreach ( array( 'spring' => '2026-03-04', 'summer' => '2026-06-10', 'autumn' => '2026-09-12' ) as $slug => $date ) {
    $title  = ucfirst($slug) . ' work';
    $time   = '<time datetime="' . $date . '">' . $date . '</time>';
    $cards  = '<article class="card"><h2><a href="/blog/' . $slug . '/">' . $title . '</a></h2>' . $time . '<p>About ' . $slug . '.</p></article>' . $cards;
    $files[ "blog/$slug/index.html" ] = $page(
        '<meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . 'T09:00:00Z">',
        '<article><h1>' . $title . '</h1>' . $time . '<p>About ' . $slug . '.</p><p>More.</p></article>'
    );
}
$cases = array(
    'a site with linked post titles' => array( array( 'index.html' => $page('', '<h1>Notes</h1><div>' . $cards . '</div>') ) + $files, false ),
    'a site with no title block'     => array( array( 'index.html' => $page('', '<p>Hello</p>') ), '/wp-includes/blocks/post-title/style.css' ),
);
foreach ( $cases as $name => [$site, $expected] ) {
    $actual = $srcAfter($site);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "FAIL: $name: core title stylesheet is " . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
}
echo "post title link source style passed\n";
