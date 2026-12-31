<?php
declare(strict_types=1);

// A title or paragraph whose links have their own colour owns that colour as its
// link colour control, so a new link colour in the editor reaches the link. The
// page rests and hovers as the source does until then.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$css = 'a{color:#007bff}a:hover{color:#0056b3}.card .title a{color:#393c3e}.lead a{color:#9f5920}.lead a:hover{color:#112233}.badge{color:#5a0f5a}.body a{color:#00aa00}';
$body = '<div class="card"><h2 class="title"><a href="/a">Card title</a></h2></div>'
    . '<p class="lead">Read <a href="/b">more</a> here.</p><p>Get <a class="badge" href="/e">the badge</a> today.</p>'
    . '<div class="body"><p>See <a href="/c">this</a> page.</p><h3>Plain</h3></div><p>A <a href="/d">plain link</a> stays.</p>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Links</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>',
)))->toArray();
$blocks = $result['serialized_blocks'];
$fail = static function (string $message) use (&$blocks): never { throw new RuntimeException($message . "\n" . $blocks); };
$control = static function (string $text) use (&$blocks): array {
    preg_match('/<!-- wp:(?:heading|paragraph)(?: (\{(?:(?!-->).)*\}))? -->(?:(?!<!--).)*' . preg_quote($text, '/') . '/s', $blocks, $match);
    return json_decode($match[1] ?? '{}', true)['style']['elements']['link'] ?? array();
};
$title = $control('Card title');
if (array('color' => array('text' => '#393c3e'), ':hover' => array('color' => array('text' => '#393c3e'))) != $title) $fail('The title must own its link colour, on hover too: ' . json_encode($title));
if (array('color' => array('text' => '#9f5920')) != $control('Read ')) $fail('The paragraph must own its link colour.');
if (array() !== $control('See ')) $fail('A colour set through the container is not the paragraph\'s.');
if (array() !== $control('Get ')) $fail('A colour set on the link\'s own class stays the link\'s.');
if (array() !== $control('A ')) $fail('The colour of all links belongs to the theme.');

// What core's elements support prints for the title, ahead of the theme's own CSS.
$sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$page = static fn (string $link): string => '<!doctype html><style>.probe a:where(:not(.wp-element-button)){color:' . $link . '}</style><style>' . $sheet . '</style>'
    . preg_replace(array('/<!--.*?-->/s', '/(<h2 class=")/'), array('', '$1probe '), $blocks)
    . '<script>document.body.innerHTML="<pre id=measurement>"+getComputedStyle(document.querySelector("h2 a")).color+"</pre>"</script>';
foreach (array('#393c3e' => 'rgb(57, 60, 62)', '#0b1c10' => 'rgb(11, 28, 16)') as $link => $expected) {
    $file = HeadlessChrome::tempDirectory() . '/links-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, $page($link));
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    if (!str_contains($dom, '>' . $expected . '</pre>')) $fail("The title link must show the control's colour $link: " . strstr($dom, '<pre'));
}
// Links of one section with different colours, set through its id and their own
// class: no block owns them, but a block given a link colour still shows it.
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Links</title><style>a{color:#007bff}#blog a{color:#393c3e}#blog ul li a.current{color:#9f5920}#blog .buy{color:#fff;background:#123456;padding:9px}</style></head><body><main>'
        . '<div id="blog"><h2><a href="/a">All posts</a></h2><ul><li><a class="current" href="/b">Ageing</a></li><li><a href="/c">Care</a></li></ul><p>Read <a href="/d">more</a> here.</p><a class="buy" href="/e">Buy</a></div></main></body></html>',
)))->toArray();
$sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$markup = preg_replace('/<!--.*?-->/s', '', $result['serialized_blocks']);
$links = array('/a', '/b', '/c', '/d');
foreach (array('rgb(57, 60, 62) rgb(159, 89, 32) rgb(57, 60, 62) rgb(57, 60, 62)' => $markup, implode(' ', array_fill(0, 4, 'rgb(11, 28, 16)')) => str_replace('<div id="blog" class="', '<div id="blog" class="probe has-link-color ', $markup)) as $expected => $content) {
    $file = HeadlessChrome::tempDirectory() . '/links-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, '<!doctype html><style>.probe a:where(:not(.wp-element-button)){color:#0b1c10}</style><style>' . $sheet . '</style>' . $content
        . '<script>document.body.innerHTML="<pre id=measurement>"+' . json_encode($links) . '.map(h=>getComputedStyle(document.querySelector(`a[href="${h}"]`)).color).join(" ")+"</pre>"</script>');
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    if (!str_contains($dom, '>' . $expected . '</pre>')) throw new RuntimeException("The section's links must show $expected: " . strstr($dom, '<pre'));
}
// One class on a wrapper and on the link inside it: the wrapper keeps the colour,
// the paragraph made from the link owns the link's, on hover too.
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Brand</title><style>a{color:#007bff}a:hover,a:focus{color:#000}.head .title{color:#5a0f5a;font-size:40px}</style></head><body>'
        . '<header class="head"><div class="title"><a class="title title-link" href="/">Brand</a></div><p>Tag line</p></header><main><p>Text</p></main></body></html>',
)))->toArray();
$blocks = $result['serialized_blocks'];
$owned = array('color' => array('text' => '#5a0f5a'));
if ($owned + array(':hover' => $owned) != $control('Brand')) $fail('The paragraph must own the colour of the link it is made from, on hover too: ' . json_encode($control('Brand')));
$sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$markup = preg_replace(array('/<!--.*?-->/s', '/(<p class=")(?=[^>]*><a class="title)/'), array('', '$1probe '), $blocks);
foreach (array('#5a0f5a' => 'rgb(90, 15, 90)', '#0b1c10' => 'rgb(11, 28, 16)') as $link => $expected) {
    $file = HeadlessChrome::tempDirectory() . '/links-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, '<!doctype html><style>.probe a:where(:not(.wp-element-button)){color:' . $link . '}</style><style>' . $sheet . '</style>' . $markup
        . '<script>document.body.innerHTML="<pre id=measurement>"+["div.title",".probe a"].map(s=>getComputedStyle(document.querySelector(s)).color).join(" ")+"</pre>"</script>');
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    if (!str_contains($dom, '>rgb(90, 15, 90) ' . $expected . '</pre>')) $fail("The wrapper must keep its colour and the link show $link: " . strstr($dom, '<pre'));
}
// A loose link's semantic span keeps its own box and interaction styles.
// A resting rule on that span should yield to a link colour set on its
// synthetic paragraph, but an explicitly coloured run should keep its colour.
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Workshop</title><style>'
        . '.roster{--ink:97,51,102}.roster .label{display:block;color:rgb(var(--ink))}.roster .label:hover{color:#178249}'
        . '</style></head><body><main><div class="roster"><div><a href="/guide"><span class="label" title="Coordinator">Mara</span></a></div>'
        . '<div><a href="/hours"><span class="label" title="Reception" style="color:#a74f23">Tess</span></a></div></div></main></body></html>',
)))->toArray();
$sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$markup = preg_replace('/<!--.*?-->/s', '', $result['serialized_blocks']);
$file = HeadlessChrome::tempDirectory() . '/links-' . bin2hex(random_bytes(6)) . '.html';
try {
    file_put_contents($file, '<!doctype html><style>.probe a:where(:not(.wp-element-button)){color:#0b1c10}</style><style>' . $sheet . '</style>' . $markup
        . '<script>const runs=[...document.querySelectorAll("p.blocks-engine-synthetic-paragraph>a>span.label[title]")];'
        . 'const colors=()=>runs.map(run=>getComputedStyle(run).color).join(" "); const before=colors();'
        . 'for(const run of runs){const block=run.closest("p");block.classList.add("probe","has-text-color","has-link-color");block.style.color="#0b1c10";}'
        . 'document.body.innerHTML="<pre id=measurement>"+before+" / "+colors()+"</pre>";</script>');
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
} finally {
    unlink($file);
}
if (!str_contains($dom, '>rgb(97, 51, 102) rgb(167, 79, 35) / rgb(11, 28, 16) rgb(167, 79, 35)</pre>')) {
    throw new RuntimeException('An edited loose link must recolour its stylesheet-painted label, without changing the authored inline colour: ' . strstr($dom, '<pre'));
}
echo "Text link colour control passed\n";
