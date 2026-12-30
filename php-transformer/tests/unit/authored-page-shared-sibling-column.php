<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Site builders give every text box its own width. Two captured pages share
// page.html: one sets all its body text in a 55% box, the other adds a wider
// 60% box above a 55% one. Each page's widest paragraph differs, so neither
// alone is the column, but both pages carry the 55% box. A page authored
// after the import renders its body in the column every sibling shares, not
// in the one box only a single page carries.
$style = '<style>p,h1{margin:0}.text{width:55%;margin-left:3.125%}.wide{width:60%;margin-left:3.125%}@media (max-width:1023px){.text,.wide{width:90%;margin-left:5%}}</style>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/accessibility/">Accessibility</a><a href="/privacy/">Privacy</a></nav></header><main>' . $body . '</main><footer><p>Footer</p></footer></body></html>';
$box = static fn(string $class, string $text): string => '<div class="' . $class . '"><p>' . $text . '</p></div>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', $box('text', 'Lamps designed and made in our studio.')),
    'accessibility/index.html' => $page('Accessibility', '<h1>Accessibility</h1>' . $box('wide', 'We have adapted this site to be usable by as many visitors as possible.') . $box('text', 'If you find an issue on this site, please contact us.')),
    'privacy/index.html' => $page('Privacy', '<h1>Privacy</h1>' . $box('text', 'How we collect and use the information you share with us.') . $box('text', 'How long we keep that information and why.')),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// The shared 55% box: 45px from the left and 792px wide at 1440px (603px
// right), not the 864px box (531px right) only one page carries.
foreach (array('margin-left:clamp(19.5px,', ',45px)', 'margin-right:clamp(19.5px,', ',603px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
// Most pages hold only a photo beside a sidebar that says the same on all of
// them. New pages take the main column, which the pages with text of their own use.
$photoStyle = '<style>.container{width:990px;margin:0 auto}.row{overflow:hidden}.main{float:left;width:720px;padding:0 20px;box-sizing:border-box}.side{float:left;width:230px;padding:0 20px;box-sizing:border-box;margin-left:40px}</style>';
$row = static fn(string $main): string => $photoStyle . '<div class="container"><div class="row"><div class="main">' . $main . '</div><div class="side"><p>What a lovely harbour, we will be back.</p></div></div></div>';
$files = array('index.html' => $page('Home', $row('<p>Welcome to the harbour, with boats and lights.</p>')));
foreach (array('one', 'two') as $slug) $files[$slug . '/index.html'] = $page($slug, $row('<p>Story ' . $slug . ' of the harbour, told at length by the people who live there.</p>'));
foreach (array('three', 'four', 'five') as $slug) $files[$slug . '/index.html'] = $page($slug, $row('<img src="/' . $slug . '.jpg" alt="Boat">'));
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$authored = $templates['authored-page'] ?? $fail('new pages beside photo pages need their own template');
if (!str_contains($authored, ',245px)') || !str_contains($authored, ',515px)')) $fail('new pages take the sidebar\'s width, not the main column\'s');
echo "authored-page-shared-sibling-column: passed\n";
