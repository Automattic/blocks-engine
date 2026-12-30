<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Two pages set their body text in one column and show their title; the terms
// state it only on wide screens (their phone layout does not resolve), the
// notice at every width. Three listing pages repeat a narrower column, but it
// belongs to the cards of their posts, each linking its title to its post. A page authored after the import joins
// the pages with body text of their own: it renders in their column, with its
// title, though most captured pages show none.
$style = '<style>p,h1{margin:0}.text{width:600px;margin-left:400px}.card{width:400px;margin-left:740px}@media (max-width:1023px){.text{width:300px;margin-left:20px}.card{width:280px;margin-left:18px}.wide{display:flex}}</style>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/terms/">Terms</a><a href="/notice/">Notice</a><a href="/news/">News</a></nav></header><main>' . $body . '</main><footer><p>Footer</p></footer></body></html>';
$card = static fn(string $slug, string $text): string => '<div><div class="card"><a href="/' . $slug . '/"><div>About a ' . $slug . '</div></a><p>' . $text . '</p></div></div>';
$listing = static fn(string $title): string => $page($title, '<div>' . $card('chair', 'How we choose the wood for a chair in ' . $title . '.') . $card('lamp', 'Why a lamp needs a heavy foot in ' . $title . '.') . '</div>');
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', '<h1>Studio</h1>'),
    'terms/index.html' => $page('Terms', '<h1>Terms</h1><div class="wide"><div class="text"><p>The terms that apply to every order.</p></div></div>'),
    'notice/index.html' => $page('Notice', '<h1>Notice</h1><div class="text"><p>How we keep this site usable for all visitors.</p></div>'),
    'news/index.html' => $listing('News'),
    'wood/index.html' => $listing('Wood'),
    'light/index.html' => $listing('Light'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// 400px from the left and 600px wide at 1440px; 20px from the left at 390px.
foreach (array('margin-left:clamp(20px,', ',400px)', '<!-- wp:post-title') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
echo "authored-page-listing-card-column: passed\n";
