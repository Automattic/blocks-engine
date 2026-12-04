<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;

$blocks = static fn (string $html): string => (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><body><main>' . $html . '</main></body></html>'),
))->toArray()['serialized_blocks'];
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$chrome = static fn (string $attrs): string => $blocks('<div ' . $attrs . '><p>Studio</p><p class="Active">Newsletter</p></div>');
$observed = $chrome('class="panel Active active" ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="Active"');
$resting = $chrome('class="panel active"');
$assert(ChromeIdentity::document($observed) === ChromeIdentity::document($resting)
    && ChromeIdentity::markup($observed) === ChromeIdentity::markup($resting)
    && str_contains($observed, 'panel Active active'), 'Chrome ignores only the named, case-sensitive class on its own carrier.');
$legacy = '<div class="sqs-slide-layer-content';
$assert(ChromeIdentity::document($legacy . ' scroll"></div>') === ChromeIdentity::document($legacy . '"></div>')
    && str_contains(ChromeIdentity::document($legacy . ' scroll selected" id="yui_123_panel" '
        . CaptureEvidence::RUNTIME_STATE_CLASSES . '="selected"></div>'), 'class="scroll sqs-slide-layer-content" id="yui_123_panel"'),
    'The declaration replaces, rather than extends, the legacy class and ID heuristics.');

$artwork = '<div style="display:grid"><svg style="display:block;width:40px;height:40px" viewBox="0 0 20 20">'
    . '<path d="M0 0h20v20H0z"/></svg><h2>Editable title</h2></div>';
$svg = $blocks('<div class="host" ' . CaptureEvidence::INTERACTION_HOST . '="">' . $artwork . '</div>');
$legacySvg = $blocks('<motion-wrapper style="display:contents"><span data-motion-part="layer"></span>' . $artwork . '</motion-wrapper>');
$assert(str_contains($svg, '<!-- wp:image ') && str_contains($svg, 'blocksEngineInlineSvg') && !str_contains($svg, '/svg-artwork')
    && str_contains($legacySvg, 'blocksEngineInlineSvg'),
    'An empty host signal keeps descendant SVG as a native inline image.');

$group = $blocks('<div ' . CaptureEvidence::INTERACTION_HOST . '="data-hook-key data-missing onclick"'
    . ' data-hook-key="card" data-unlisted="no"><div><h2>Title</h2><p>Copy</p></div></div>');
$legacyGroup = $blocks('<div class="host" data-interact-key="card" ' . CaptureEvidence::VIEWPORT_ENTRANCE
    . '="{&quot;attributes&quot;:{&quot;data-interact-key&quot;:{&quot;after&quot;:&quot;card&quot;}}}"><h2>Title</h2><p>Copy</p></div>');
$assert(1 === substr_count($group, '<!-- wp:group') && str_contains($group, '"blocksEngineRuntimeAttributes":{"data-hook-key":"card"}')
    && !str_contains($group, 'data-unlisted') && str_contains($legacyGroup, '"data-interact-key":"card"'),
    'The surviving Group carries only existing, named source hooks.');

// A boxless custom-element interaction host folds onto its only child: the
// hook carries onto that root instead of adding a Group level (#6126).
$hosted = static fn (string $key, string $inner): string => '<interact-element data-interact-key="' . $key . '" '
    . CaptureEvidence::INTERACTION_HOST . '="data-interact-key"><div id="comp-' . $key . '" class="card">' . $inner . '</div></interact-element>';
$folded = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><style>interact-element{display:contents}.grid{display:grid}'
        . '[data-interact-key="a"] :is(.card):is(#comp-a){color:red}</style></head><body><main><div class="grid">'
        . $hosted('a', '<h2>Title</h2><p>Copy</p>') . $hosted('b', '<p>Other copy here</p>')
        . $hosted('c', '<h3>Third</h3><ul><li>Item</li></ul>') . '</div></main></body></html>'),
))->toArray()['serialized_blocks'];
$assert(4 === substr_count($folded, '<!-- wp:group')
    && 1 === preg_match('/<!-- wp:group \{"anchor":"comp-a"[^>]*"blocksEngineRuntimeAttributes":\{"data-interact-key":"a"\}/', $folded)
    && str_contains($folded, 'style="color:red"'),
    'A boxless interaction host folds onto its child, which carries the hook and the rules addressed through it.');

$inline = $blocks('<p>Hello <span ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="{&quot;customProperties&quot;:[&quot;--Reveal&quot;]}"'
    . ' style="--Reveal:2px;--reveal:4px;--unused:3px">Title</span></p>');
$legacyInline = $blocks('<p>Hello <span ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="{}" style="--motion-reveal:2px">Title</span></p>');
$assert(str_contains($inline, 'style="--Reveal:2px;') && !str_contains($inline, '--reveal:4px')
    && !str_contains($inline, '--unused:3px') && str_contains($legacyInline, 'style="--motion-reveal:2px;'),
    'Entrance properties stay inline by exact name instead of the legacy prefix.');

$image = static fn (string $source, string $evidence = ''): string => $blocks('<img src="' . $source . '"' . $evidence
    . ' alt="Spread" style="position:absolute;object-fit:cover;width:100%;height:300px">');
$original = 'https://example.org/original.jpg';
$originalEvidence = ' ' . CaptureEvidence::ORIGINAL_SRC . '="' . $original . '"';
$rendition = '/v1/fill/w_600,h_300,al_c/thumbnail.webp';
$marked = $image('https://example.org/thumbnail.webp', $originalEvidence);
$assert($marked === $image($original . $rendition)
    && $marked === $image('https://example.org/other.jpg' . $rendition, $originalEvidence)
    && str_contains($marked, '<!-- wp:image ') && str_contains($marked, 'src="' . $original . '"'), 'A marked fill image uses the original without a recognizable rendition URL.');

echo "Neutral capture signals contract passed.\n";
