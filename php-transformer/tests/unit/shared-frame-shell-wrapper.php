<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Two routes end their cover with the same footer under route-owned classes,
// so shell extraction shares the footer's copy and leaves each route's footer
// wrapper in its frame. The generic templates all take one route's frame:
// they repeat that wrapper byte for byte, and it is stored once in a part
// they each reference, while the other route's template keeps its own.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$style = '<style>body{margin:0}.home{padding:20px}.about{padding:20px}.about-end{border-top:2px solid #000}'
    . '.one-cover,.two-cover{min-height:100vh;display:flex;flex-direction:column}.one-cover{background:#fff}.two-cover{background:#f2d5d5}'
    . '.one-top,.two-top{display:flex;justify-content:space-between}.one-back{color:#d98282}.two-back{color:#030ba6}'
    . '.one-bottom,.two-bottom{display:flex;justify-content:space-between;border-top:1px solid #ccc;padding-top:15px;font-weight:700}</style>';
$doc = static fn(string $title, string $body): string => '<!DOCTYPE html><html><head><title>' . $title . '</title>' . $style . '</head><body>' . $body . '</body></html>';
$route = static fn(string $prefix, string $title): string => '<main class="' . $prefix . '-cover"><header class="' . $prefix . '-top"><a class="' . $prefix . '-back" href="/">Back</a><span>City</span></header>'
    . '<section><h1>' . $title . '</h1><p>About ' . $title . '.</p></section>'
    . '<footer class="' . $prefix . '-bottom"><span>Brand Co</span><span>The future is shared</span></footer></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $doc('Home', '<main class="home"><h1>Home</h1><nav><a href="/one/">One</a><a href="/two/">Two</a><a href="/about/">About</a></nav></main>'),
    'about/index.html' => $doc('About', '<main class="about"><h1>About us</h1><p>Who we are.</p><footer class="about-end"><p>Make room.</p></footer></main>'),
    'one/index.html' => $doc('Services', $route('one', 'Services')),
    'two/index.html' => $doc('Housing', $route('two', 'Housing')),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], null, 'slug');
$writes = array_column($plan['writes'], 'payload', 'target_path');
$shell = array_keys(array_filter($parts, static fn(array $part): bool => 'footer' === ($part['area'] ?? null) && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)));
if (1 !== count($shell)) $fail('the fixture should share one inline footer part, found ' . count($shell));
$shellReference = '"slug":"' . $shell[0] . '"';
$generic = array_filter(array('index', 'page', 'single', '404'), static fn(string $slug): bool => isset($templates[$slug]));
if (count($generic) < 3) $fail('the fixture should render several generic templates');
$footer = static fn(string $markup, string $class): bool => 1 === preg_match('~<footer class="[^"]*\\b' . $class . '\\b~', $markup);

// The wrapper is stored once, around the footer part reference.
$holders = array_keys(array_filter($parts, static fn(array $part): bool => $footer((string) $part['canonical_block_markup'], 'one-bottom')));
if (1 !== count($holders)) $fail('the repeated footer wrapper should be stored in exactly one part, found ' . count($holders));
$slug = $holders[0];
$part = $parts[$slug];
if (!str_contains($part['canonical_block_markup'], $shellReference)) $fail('the shared wrapper keeps the footer part reference inside it');
if ('shared_template_content' !== ($part['placement']['kind'] ?? null) || true !== ($part['placement']['unwrap_frontend'] ?? null)) $fail('the shared wrapper renders without its transport wrapper');
if (($writes['parts/' . $slug . '.html']['data'] ?? null) !== $part['canonical_block_markup']) $fail("the {$slug} part must be written to the theme");

// Each generic template references it once instead of inlining it.
$reference = '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
foreach ($generic as $template) {
    $markup = $templates[$template];
    if ($footer($markup, 'one-bottom')) $fail("{$template} must not inline the repeated footer wrapper");
    if (1 !== substr_count($markup, $reference)) $fail("{$template} must reference {$slug} once");
    if (str_contains($markup, $shellReference)) $fail("{$template} renders the footer part through {$slug} only");
}

// The other route keeps its own wrapper around the same footer part.
$two = $templates['page-two'] ?? $fail('the second route keeps its own template');
if (!$footer($two, 'two-bottom') || 1 !== substr_count($two, $shellReference) || str_contains($two, $reference)) $fail('page-two keeps its own footer wrapper around the footer part');
echo "shared-frame-shell-wrapper: passed\n";
