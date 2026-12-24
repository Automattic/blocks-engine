<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<style>.button{display:flex;align-items:center;justify-content:center;padding:10px;background:black;color:white}.icon{display:inline-flex;width:24px;margin-left:10px}.icon svg{width:100%;height:auto}</style><main><a class="button" href="/about"><span class="label">Read More</span><div class="icon"><div class="drawing"><svg viewBox="0 0 20 20" width="20" height="20"><path d="M0 10H20"/></svg></div></div></a></main>'),
))->toArray();
$markup = $result['serialized_blocks'];
$document = new DOMDocument();
@$document->loadHTML($markup);
$xpath = new DOMXPath($document);
if (!str_contains($markup, '<!-- wp:button ') || str_contains($markup, '<!-- wp:html')) {
    throw new RuntimeException('Expected an editable native button');
}
$icon = $xpath->query('//a/span[contains(concat(" ",normalize-space(@class)," ")," icon ")]')->item(0);
if (!$icon || 1 !== $xpath->query('./span[@class="drawing"]/img', $icon)->length) {
    throw new RuntimeException('Decorative icon must retain its nested layout boxes as inline wrappers');
}
if ('Read More' !== trim($document->getElementsByTagName('a')->item(0)->textContent)) {
    throw new RuntimeException('Button label must survive');
}

// A text-bearing label stack (a wordmark row over a tagline) keeps its
// authored boxes too: their classes carry the label's typography and layout.
$stack = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<style>.row{display:flex;align-items:center;gap:12px;padding:4px;border-radius:8px}.stack{display:flex;flex-direction:column}.mark{display:flex;font-size:20px;font-weight:800}.tag{font-size:9px;text-transform:uppercase}</style><header><a href="#home" class="row"><div class="stack"><div class="mark"><span>Brand</span><span class="accent">X</span></div><span class="tag">by Example Studio</span></div></a></header>'),
))->toArray()['serialized_blocks'];
$document = new DOMDocument();
@$document->loadHTML($stack);
$xpath = new DOMXPath($document);
if (!str_contains($stack, '<!-- wp:button ')) {
    throw new RuntimeException('Expected the brand link to become a native button');
}
if (1 !== $xpath->query('//a/span[@class="stack"]/span[@class="mark"][span="Brand"]')->length
    || 1 !== $xpath->query('//a/span[@class="stack"]/span[contains(concat(" ",@class," ")," tag ")]')->length) {
    throw new RuntimeException('Text-bearing label wrappers must keep their classes as inline wrappers: ' . $stack);
}

// A menu trigger lays its caption and caret out in one row box around the whole
// label. Without that box the caret wraps below the caption. A block box around
// text alone still folds, so the control takes the font it set through a variable.
$trigger = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<style>main{--menu-font:normal normal normal 16px/1.4em serif}button{border:0;padding:8px 0;font:normal normal normal 16px/1.5em serif}.content{flex:1}.row{display:flex;align-items:center;width:100%}.caption{display:flex}.short{overflow:hidden;font:var(--menu-font, )}</style><main><button type="button"><span class="content"><div class="row"><div class="caption"><span>Sort by:</span><div>Featured</div></div><svg viewBox="0 0 24 24" width="24" height="24"><path d="M4 8L12 16L20 8Z"/></svg></div></span></button><button type="button"><span class="content"><div class="short"><div>Sort</div></div></span></button></main>'),
))->toArray()['serialized_blocks'];
$document = new DOMDocument();
@$document->loadHTML($trigger);
$xpath = new DOMXPath($document);
if (1 !== $xpath->query('//button//span[@class="row"][span[@class="caption"]]/img')->length) {
    throw new RuntimeException('A caption and its icon must keep the row box that lays them out: ' . $trigger);
}
if (1 !== $xpath->query('//button[normalize-space()="Sort"][contains(@style,"line-height:1.4em")][not(.//*[@class="short"])]')->length) {
    throw new RuntimeException('A folded label box must pass on the font its variable set: ' . $trigger);
}
echo "Button decoration wrapper passed\n";
