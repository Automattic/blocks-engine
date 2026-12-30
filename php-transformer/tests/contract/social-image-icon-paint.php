<?php
declare(strict_types=1);

// A one-colour image icon becomes core's own glyph. It keeps the image's colour,
// which the link's text colour never touched. A row beside other content keeps
// the image file's own drawing and size until the owner chooses a preset (the
// drawing stays), or its longer side when the file cannot be drawn as a mask; a
// list takes the nearest preset, with the same drawing.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$link = static fn (string $url, string $name): string => '<a href="' . $url . '" title="' . $name . '"><img src="' . strtolower($name) . '.svg" alt="' . $name . '" data-blocks-engine-capture-glyph-color="#db6c10"></a>';
$links = $link('https://www.instagram.com/example', 'Instagram') . $link('https://twitter.com/example', 'Twitter') . $link('https://www.facebook.com/example', 'Facebook');
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Icons</title><style>a{color:#007bff}a:hover{color:#0056b3}</style></head><body><main>'
    . '<div class="row"><div class="text">Follow us</div><div class="social">' . $links . '</div></div>'
    . '<ul class="social-links"><li>' . str_replace('</a><a', '</a></li><li><a', $links) . '</li></ul></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $html,
    'instagram.svg' => '<?xml version="1.0"?><svg width="20px" height="20px" viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg"><path fill="#DB6C10" d="M0 0h20v20H0z"/></svg>',
    'twitter.svg' => '<?xml version="1.0"?><svg width="12px" height="22px" viewBox="0 0 12 22" xmlns="http://www.w3.org/2000/svg"><path fill="#DB6C10" d="M0 0h12v22H0z"/></svg>',
    'facebook.svg' => '<?xml version="1.0"?><svg width="10px" height="18px" viewBox="0 0 10 18" xmlns="http://www.w3.org/2000/svg"><path fill="#DB6C10" d="M0 0h5v18H0z"/><path fill="#fff" d="M5 0h5v18H5z"/></svg>',
)))->toArray();
if (2 !== substr_count($result['serialized_blocks'], '<!-- wp:social-links') || 1 !== substr_count($result['serialized_blocks'], '"size":"has-normal-icon-size"')) {
    throw new RuntimeException('Both rows must be social icons, the list at the preset nearest 20 and 22px: ' . $result['serialized_blocks']);
}
// Core renders each link on the server; build the same markup and reset here.
$markup = (string) preg_replace_callback('/<!-- wp:social-link (\{.*?\}) \/-->/', static function (array $match): string {
    $attrs = json_decode($match[1], true);
    $anchor = $attrs['metadata']['blocksEngineSocialAnchor']['class'] ?? '';
    return '<li style="color:#db6c10" class="wp-social-link wp-block-social-link ' . $attrs['className'] . '"><a href="#" class="wp-block-social-link-anchor ' . $anchor . '"><svg width="24" height="24"></svg></a></li>';
}, $result['serialized_blocks']);
$markup .= str_replace('class="wp-block-social-links', 'class="wp-block-social-links has-large-icon-size', (string) preg_replace('/.*?(<ul class="wp-block-social-links[^>]*source-row.*?<\/ul>).*/s', '$1', $markup));
$css = '.wp-block-social-links{font-size:24px}.wp-block-social-links.has-large-icon-size{font-size:36px}.wp-block-social-links .wp-social-link svg{width:1em;height:1em}'
    . '.wp-block-social-links .wp-block-social-link.wp-social-link .wp-block-social-link-anchor{color:currentColor}'
    . implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$file = HeadlessChrome::tempDirectory() . '/icons-' . getmypid() . '.html';
file_put_contents($file, '<!doctype html><style>' . $css . '</style>' . $markup
    . '<script>document.body.innerHTML="<pre id=measurement>"+[...document.querySelectorAll("li>a>svg")].map(svg=>getComputedStyle(svg).color+" "+getComputedStyle(svg).width+(getComputedStyle(svg).maskImage.includes("svg+xml")?" own":"")).join(";")+"</pre>"</script>');
$dom = HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
unlink($file);
$expected = implode(';', array_map(static fn (string $size): string => 'rgb(219, 108, 16) ' . $size, array('20px own', '12px own', '18px', '24px own', '24px own', '24px', '36px own', '36px own', '36px')));
if (!str_contains((string) $dom, '<pre id="measurement">' . $expected . '</pre>')) {
    throw new RuntimeException('Every icon must keep the image colour, drawing and size, and a chosen preset must apply: ' . strstr((string) $dom, '<pre'));
}
echo "Social image icon paint passed\n";
