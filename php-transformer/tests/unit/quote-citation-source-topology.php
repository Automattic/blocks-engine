<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

foreach (array('footer', 'cite') as $tag) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<main><blockquote><p>A quotation</p><' . $tag . ' class="credit"><strong class="person">Ada</strong></' . $tag . '></blockquote></main><style>.credit{font-style:normal}.person{color:red}</style>'),
    ))->toArray();
    $markup = $result['serialized_blocks'];
    $document = new DOMDocument();
    $document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING);
    // A styled footer stays a paragraph of its own: Core's cite is italic and
    // no rule for the footer reaches it (blocks-engine#10546).
    $citation = (new DOMXPath($document))->query('footer' === $tag ? '//blockquote/p[2]' : '//cite')->item(0);
    if (!$citation instanceof DOMElement || 'Ada' !== trim($citation->textContent)) {
        throw new RuntimeException('Public compiler must retain citation text');
    }
    $person = $citation->firstElementChild;
    if (!$person instanceof DOMElement || 'strong' !== $person->tagName) {
        throw new RuntimeException('Citation content must remain direct children of the attribution, without a synthetic source-class wrapper');
    }
    if (!str_contains((string) $document->saveHTML($person), 'person')) {
        throw new RuntimeException('Citation descendants must retain their source style identity');
    }
}
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<main><blockquote><p>A quotation</p><footer class="credit"><span>—</span><div><p>Ada</p><p>Director</p></div></footer></blockquote></main><style>.credit{display:flex;gap:16px;margin-top:40px}</style>'),
))->toArray();
$document = new DOMDocument();
$document->loadHTML($result['serialized_blocks'], LIBXML_NOERROR | LIBXML_NOWARNING);
$footer = (new DOMXPath($document))->query('//div[contains(concat(" ", @class, " "), " credit ")]')->item(0);
if (!$footer instanceof DOMElement || 2 !== $footer->childElementCount || $document->getElementsByTagName('cite')->length) {
    throw new RuntimeException('Structured citation must retain its layout group instead of becoming RichText or a site footer');
}
// A footer that lays out a rule beside the name needs separate block children.
foreach (array('flex', 'inline-flex', 'grid', 'inline-grid') as $display) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<main><blockquote><p>A quotation</p><footer class="credit"><span class="rule"></span><span>Ada</span></footer></blockquote></main><style>.credit{display:' . $display . ';align-items:center;gap:8px;font-size:14px;line-height:20px;font-weight:600}.rule{width:16px;height:2px;background:#c90}</style>'),
    ))->toArray();
    $document = new DOMDocument();
    $document->loadHTML($result['serialized_blocks'], LIBXML_NOERROR | LIBXML_NOWARNING);
    $footer = (new DOMXPath($document))->query('//blockquote/div[contains(concat(" ", @class, " "), " credit ")]')->item(0);
    if (!$footer instanceof DOMElement || 2 !== $footer->childElementCount || $document->getElementsByTagName('cite')->length) {
        throw new RuntimeException("$display attribution must remain a layout group inside the quote, not a bare cite");
    }
    $style = $footer->getAttribute('style');
    if (!str_contains($style, 'font-size:14px') || !str_contains($style, 'font-weight:600') || !str_contains($style, 'line-height:20px')) {
        throw new RuntimeException("$display attribution must retain its typography");
    }
    $rule = $footer->firstElementChild;
    $name = $footer->lastElementChild;
    if (!$rule instanceof DOMElement || !str_contains(' ' . $rule->getAttribute('class') . ' ', ' rule ')
        || !str_contains($rule->getAttribute('style'), 'width:16px') || !str_contains($rule->getAttribute('style'), 'height:2px')
        || !$name instanceof DOMElement || 'Ada' !== trim($name->textContent)) {
        throw new RuntimeException("$display attribution must keep the sized rule and name in separate children");
    }
}
echo "Citation source topology passed\n";
