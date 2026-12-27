<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};

$cases = array(
    'issue reproduction' => '<main><button aria-label="Open options"><div style="display: none"><span>Open options</span></div><div class="icon"><span class="glyph"></span></div></button></main>',
    'span icon' => '<main><button aria-label="Open options"><div class="label" style="display: none"><span>Open options</span></div><span class="icon"><span class="glyph"></span></span></button></main>',
    'inline' => '<main><button aria-label="Open options"><div class="label" style="display: none"><span>Open options</span></div><div class="icon"><span class="glyph"></span></div></button></main>',
    'author rule' => '<style>.launcher .label{display:none}.launcher .icon{background:blue}</style><main><button class="launcher" aria-label="Open options"><div class="label"><span>Open options</span></div><div class="icon"><span class="glyph"></span></div></button></main>',
);
foreach ($cases as $name => $html) {
    $result = (new HtmlTransformer())->transform($html, array())->toArray();
    $markup = $result['serialized_blocks'];
    $assert(str_contains($markup, '<!-- wp:button '), "$name: remains an editable core/button block");
    $assert(!str_contains($markup, 'wp:custom/authored-button'), "$name: does not use an authored-button block");
    $document = new DOMDocument();
    $document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $button = $xpath->query('//button')->item(0);
    $assert($button instanceof DOMElement, "$name: one native button survives");
    if (!$button instanceof DOMElement) continue;
    $assert('Open options' === $button->getAttribute('aria-label') || 'Open options' === $button->getAttribute('title'), "$name: accessible name survives");
    if ('span icon' === $name) {
        $assert(1 === $xpath->query('./span[contains(concat(" ",normalize-space(@class)," ")," icon ")]', $button)->length, "$name: trunk-supported icon box survives");
    }
    $hidden = $xpath->query('./span[1]', $button)->item(0);
    $assert($hidden instanceof DOMElement && 'Open options' === trim($hidden->textContent), "$name: label stays in its original descendant box");
    if (!$hidden instanceof DOMElement) continue;
    if ('issue reproduction' !== $name) $assert(str_contains($hidden->getAttribute('class'), 'label'), "$name: hidden label class survives");
    $assert(1 === preg_match('/(?:^|;)\s*display\s*:\s*none\b/i', $hidden->getAttribute('style')), "$name: label remains display:none");
    if ('author rule' !== $name) {
        $assert('display: none' === $hidden->getAttribute('style'), 'inline: hidden label stays display:none');
    } else {
        $css = implode("\n", array_column($result['assets'], 'content'));
        $assert(str_contains($css, '.launcher .label{display:none}'), 'author rule: hiding selector still targets the retained descendant');
        $assert(str_contains($hidden->getAttribute('class'), 'label'), 'author rule: selector target remains on the retained label');
    }
    // The only label text remains inside the hidden box, not flattened next
    // to the artwork or duplicated as visible button text.
    $button->removeChild($hidden);
    $assert('' === trim($button->textContent), "$name: visible label text is empty");
}

// A link keeps its hidden label out of sight too, and takes its name from the
// source label. One that a wider screen or hover shows gets no inline value,
// which would keep it hidden there.
$links = array(
    'hidden link label' => array('', true),
    'link label shown when wide' => array('@media(min-width:700px){.bar .cap{display:block}}', false),
    'link label shown on hover' => array('.bar a:hover .cap{display:block}', false),
);
foreach ($links as $name => [$rule, $inline]) {
    $html = '<style>.go{display:inline-block;padding:10px;background:blue}.bar .cap{display:none}' . $rule . '</style><main class="bar"><a class="go" href="/chat" aria-label="Chat"><div class="icon"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h9v9z"/></svg></div><div class="cap">Chat</div></a><p>Text</p></main>';
    $markup = (new HtmlTransformer())->transform($html, array())->toArray()['serialized_blocks'];
    $assert(1 === preg_match('/<span class="cap"( style="display:none")?>Chat<\/span><\/a>/', $markup, $label), "$name: label stays in its own box");
    $assert($inline === isset($label[1]), "$name: inline value only on a label nothing shows");
    if ($inline) $assert(str_contains($markup, 'title="Chat"'), "$name: accessible name survives");
}

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Hidden button labels passed\n";
