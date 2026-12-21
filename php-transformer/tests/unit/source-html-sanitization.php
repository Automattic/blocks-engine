<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$transformer = new HtmlTransformer();
$inline = '<strong onclick="marker()">Keep</strong><script>marker()</script>';
$delimited = '<!-- wp:example/dynamic /--><!-- wp:html --><p onclick="marker()">Keep</p><!-- /wp:html -->';
$cases = array(
    'paragraph' => '<p>' . $inline . '</p>',
    'heading' => '<h2>' . $inline . '</h2>',
    'list item' => '<ul><li>' . $inline . '</li></ul>',
    'table cell' => '<table><tr><td>' . $inline . '</td></tr></table>',
    'preformatted' => '<pre>' . $inline . '</pre>',
    'address' => '<address>' . $inline . '</address>',
    'shortcode text' => '[demo &lt;em&gt;Keep&lt;/em&gt; &amp;]',
    'layout shell' => '<a href="/next" onclick="marker()" data-wp-on--click="marker"><div><p>Keep</p></div></a>',
    'button' => '<button class="action" onclick="marker()" formaction="javascript:marker()">Keep</button>',
    'wrapped button' => '<div><a href="/next"><button type="submit" onclick="marker()">Keep</button></a></div>',
    'navigation close' => '<nav aria-label="Site"><a href="/one">One</a><a href="/two">Two</a><svg data-blocks-engine-capture-dialog-close="panel" onclick="marker()" aria-label="Keep"><a xlink:href="javascript:marker()"><path d="M0 0h1"/></a><script>marker()</script></svg></nav>',
    'fallback URL and srcdoc' => '<object data="data:text/html,marker"></object><iframe src="java&#9;script:marker()" srcdoc="&lt;p&gt;marker&lt;/p&gt;"></iframe><p>Keep</p>',
    'fallback comment' => '<iframe title="<!-- wp:example/dynamic /-->"></iframe><p>Keep</p>',
    'fallback attribute separator' => '<object/onclick="marker()"></object><p>Keep</p>',
    'fallback with nested comments' => '<object><!-- note <script>marker()</script> --></object><p>Keep</p>',
    'delimited input' => $delimited,
);
$outputs = array_map(static fn (string $html): string => $transformer->transform($html)->serializedBlocks, $cases);
$outputs['artifact page'] = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $delimited),
))->serializedBlocks;

foreach ( $outputs as $name => $markup ) {
    if ( ! str_contains($markup, 'Keep') || preg_match('/<script\b|<em>|\bonclick\b|data-wp-on|srcdoc=|javascript:|data:text\/html|<!--\s+wp:example\/dynamic/i', $markup) ) {
        fwrite(STDERR, "Unsafe or missing content in {$name}: {$markup}\n");
        exit(1);
    }
}

$citation = '<div class="press-rule" aria-hidden="true"></div><span>Keep</span>';
$quote = (new BlockFactory())->create('core/quote', array('citation' => $citation));
if ( ! str_contains($quote['innerHTML'], '<cite>' . $citation . '</cite>') ) {
    fwrite(STDERR, "Quote citation lost an inert CSS subject: {$quote['innerHTML']}\n");
    exit(1);
}

$marquee = '<marquee scrollamount="4" behavior="scroll" direction="left">Keep</marquee>';
$paragraph = (new BlockFactory())->create('core/paragraph', array('content' => $marquee));
if ( ! str_contains($paragraph['innerHTML'], $marquee) ) {
    fwrite(STDERR, "Legacy marquee markup changed: {$paragraph['innerHTML']}\n");
    exit(1);
}

echo "Source HTML sanitization passed\n";
