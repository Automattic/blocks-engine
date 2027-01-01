<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CopyToClipboardBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$player = static function (string $key, string $id, string $tag = 'video', string $gate = '', bool $cover = true): string {
    $button = '<button class="play" style="position:absolute;inset:0" data-blocks-engine-capture-action="play-media" data-blocks-engine-capture-action-media="' . $key . '">Play ' . $id . '</button>';
    $coverMark = ' data-blocks-engine-capture-media-cover="' . $key . '"';
    $overlay = match ( $id ) {
        'mobile' => '<div class="poster"' . $coverMark . '><img src="poster.jpg" alt="">' . $button . '</div>',
        default => ( $cover ? '<img class="poster" src="poster.jpg" alt=""' . $coverMark . '>' : '' ) . $button,
    };
    return '<div class="player" style="position:relative"' . $gate . '><' . $tag . ' data-blocks-engine-capture-media-key="' . $key . '" src="' . $id . ( 'video' === $tag ? '.mp4" muted' : '.mp3"' ) . '></' . $tag . '>' . $overlay . '</div>';
};
$transform = static fn (string $html): array => (new HtmlTransformer())->transform('<main>' . $html . '</main>', array('source' => 'page'))->toArray();
// Explicit device-document selection makes variant gates survive as wrapper classes.
$visibility = '<style data-blocks-engine-capture-device-visibility="">html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>';
$html = '<!doctype html><title>Players</title>' . $visibility . '<main>'
    . $player('first:key', 'desktop', gate: ' data-blocks-engine-capture-device-hide="mobile"')
    . $player('first:key', 'mobile', gate: ' data-blocks-engine-capture-device-only="mobile"')
    . $player('second', 'second') . $player('sound', 'sound', 'audio', cover: false) . '</main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = $result['serialized_blocks'];
$assert(4 === substr_count($markup, 'data-blocks-engine-button-action="play-media"'), 'Each marked player has an operative button, including both device copies and audio.');
$assert(3 === substr_count($markup, '<!-- wp:video ') && str_contains($markup, '<!-- wp:audio '), 'The targets remain native media blocks.');
$assert(! preg_match('/data-blocks-engine-capture-(?:action|media-)/', $markup) && ! str_contains($markup, '<video class='), 'The bindings survive without leaking capture attributes or changing the saved video tag.');
$assert('pass' === (new Runtime())->validateBlockSerialization($markup)['status'], 'The media and cover blocks keep their canonical save shapes.');

// The view script completes these class names from the button's token, so
// publishing the theme's own names must neither drop nor rename them.
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html), 'class_namespace' => 'acme'))->toWordPressSitePlanView()['wordpress_site_plan'];
$published = implode('', array_column($plan['pages'], 'canonical_block_markup'));
$assert(array() !== $plan['published_class_names'], 'The plan ships in published names.');
foreach ( array('target-' . bin2hex('first:key') => 2, 'cover-' . bin2hex('first:key') => 2, 'target-' . bin2hex('sound') => 1, 'audio-no-controls' => 1) as $name => $count ) {
    $assert($count === preg_match_all('/<[a-z]+ [^>]*class="[^"]*be-captured-media-' . $name . '(?=[ "])/', $published), 'A published plan keeps ' . $name . ' on every element the view script looks up.');
}

// Site plan steps resolve address attributes. A button's action is not one: if
// they change it, the editor saves the block differently and calls it invalid.
$actions = '<button aria-label="Copy" data-blocks-engine-capture-action="copy-page-address"></button><button aria-label="Print" data-blocks-engine-capture-action="print"></button>';
foreach ( array(array(), array('provenance' => array('source_url' => 'https://example.test/page'))) as $provenance ) {
    $plan = (new ArtifactCompiler())->compile($provenance + array('entrypoint' => 'index.html', 'files' => array('index.html' => str_replace('</main>', $actions . '</main>', $html))))->toWordPressSitePlanView()['wordpress_site_plan'];
    preg_match_all('~<!-- wp:\S+/copy-to-clipboard (\{.*?\}) -->(.*?)<!-- /wp:~s', implode('', array_column($plan['pages'], 'canonical_block_markup')), $saved, PREG_SET_ORDER);
    $kinds = array();
    foreach ( $saved as $match ) {
        $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $kinds[] = $attrs['buttonAction'] ?? '';
        $assert((new CopyToClipboardBlockGenerator())->markup($attrs) === trim($match[2]), 'A planned button saves the markup its own attributes describe.');
    }
    $assert(array( 'copy-page-address' => 1, 'play-media' => 4, 'print' => 1 ) == array_count_values($kinds), 'A site plan keeps every button action as captured.');
}

$stripMarks = static fn (string $html): string => preg_replace('/ data-blocks-engine-capture-(?:action(?:-media)?|media-(?:key|cover))="[^"]*"/', '', $html);
$marked = $player('one', 'desktop');
$unmarked = $transform($stripMarks($marked));
$missing = $transform(str_replace('capture-media-key="one"', 'capture-media-key="other"', $marked));
$assert(! str_contains($unmarked['serialized_blocks'], 'data-blocks-engine-button-action') && $unmarked['serialized_blocks'] === $missing['serialized_blocks'], 'A missing target gives identical output to no evidence at all.');
$assert(array() === $missing['source_reports']['generated_blocks'] && array() === $unmarked['source_reports']['generated_blocks'], 'Neither case emits an action runtime.');

$definition = array_column($result['source_reports']['companion_plugin_payload']['blocks'], null, 'name')['copy-to-clipboard'];
$assert('file:./view.js' === $definition['block_json']['viewScript'], 'The companion block loads the action runtime.');
$assert(str_contains($definition['assets']['style.css'], '.be-captured-media-audio-no-controls:not(.be-captured-media-playing) > audio{display:none!important}'), 'Native audio controls are visually dormant until playback.');
$document = new DOMDocument();
$document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING);
$pack = static function (DOMElement $node) use (&$pack): array {
    $children = array();
    foreach ( $node->childNodes as $child ) {
        if ( $child instanceof DOMElement ) {
            $children[] = $pack($child);
        }
    }
    return array(
        'tag' => $node->tagName,
        'attrs' => array_column(iterator_to_array($node->attributes), 'value', 'name'),
        'label' => 'button' === $node->tagName ? $node->textContent : '',
        'children' => $children,
    );
};
$buttons = array();
$collectButtons = static function (array $blocks) use (&$collectButtons, &$buttons): void {
    foreach ( $blocks as $block ) {
        if ( 'play-media' === ($block['attrs']['buttonAction'] ?? '') ) {
            $buttons[] = array($block['attrs'], $block['innerHTML']);
        }
        $collectButtons($block['innerBlocks'] ?? array());
    }
};
$collectButtons((new Runtime())->parseBlocks($markup));
$assert(4 === count($buttons), 'All four saved play buttons can be validated against the companion editor save.');
$runner = <<<'JS'
const assert = require( 'node:assert/strict' );
const vm = require( 'node:vm' );
const { tree, buttons, editor, view } = JSON.parse( Buffer.from( process.argv[ 1 ], 'base64' ) );
let save;
vm.runInNewContext( editor, { window: { wp: {
    blocks: { registerBlockType: ( name, settings ) => { save = settings.save; } },
    blockEditor: {}, components: {}, element: { createElement: ( tag, props, html ) => html }
} } } );
for ( const [ attributes, markup ] of buttons ) {
    assert.equal( save( { attributes } ), markup );
}

async function checkDevice( mobile ) {
    const played = [];
    let focused;
    function element( { tag, attrs, label, children }, parent ) {
        const classes = new Set( ( attrs.class || '' ).split( ' ' ) );
        const node = {
            localName: tag, attrs, label, parentElement: parent, dataset: {},
            controls: 'controls' in attrs, muted: true, volume: 0,
            classList: { contains: value => classes.has( value ), add: value => classes.add( value ) },
            getAttribute: name => attrs[ name ] ?? null,
            hasAttribute: name => name in attrs,
            matches: selector => selector.split( ',' ).includes( tag ),
            contains: other => other === node || node.children.some( child => child.contains( other ) ),
            getClientRects: () => node.hidden || classes.has( mobile ? 'blocks-engine-device-hide-mobile' : 'blocks-engine-device-only-mobile' )
                || ( parent && ! parent.getClientRects().length ) ? [] : [ {} ],
            style: { setProperty: ( prop, value, priority ) => {
                assert.deepEqual( [ prop, value, priority ], [ 'display', 'none', 'important' ] );
                node.hidden = true;
            } },
            addEventListener: ( type, listener ) => { assert.equal( type, 'click' ); node.click = listener; },
            getElementsByClassName: value => descendants( node ).filter( item => item.classList.contains( value ) ),
            querySelector: selector => descendants( node ).find( item => item.matches( selector ) ),
            play: async () => { assert.equal( node.muted, false ); assert.equal( node.volume, 1 ); played.push( node ); },
            focus: () => { assert.equal( node.controls, true ); focused = node; }
        };
        node.children = children.map( child => element( child, node ) );
        return node;
    }
    const descendants = node => node.children.flatMap( child => [ child, ...descendants( child ) ] );
    const body = element( tree );
    const nodes = descendants( body );
    const players = nodes.filter( node => node.matches( 'video,audio' ) );
    const controls = nodes.filter( node => node.matches( 'button' ) );
    const coverFor = button => {
        const token = button.attrs[ 'data-blocks-engine-action-media' ];
        return nodes.filter( node => node.classList.contains( 'be-captured-media-cover-' + token ) );
    };
    vm.runInNewContext( view, {
        document: {
            readyState: 'complete',
            querySelectorAll: selector => controls.filter( node => selector.split( ',' ).some( arm => {
                const [ , name, value ] = arm.match( /\[([\w-]+)="([^"]+)"\]/ );
                return node.attrs[ name ] === value;
            } ) )
        },
        window: { getComputedStyle: () => ( { visibility: 'visible' } ) }
    } );
    assert.equal( players.filter( node => node.localName === 'video' && ! node.controls ).length, 3 );
    assert.equal( controls.length, 4 );
    assert.ok( controls.every( button => button.attrs.style === 'position:absolute;inset:0' ) );
    assert.ok( ! nodes.some( node => node.hidden ) );
    const click = id => controls.find( node => node.label === 'Play ' + id );
    const event = { preventDefault() {} };
    const shown = mobile ? 'mobile' : 'desktop';
    const hidden = mobile ? 'desktop' : 'mobile';
    click( hidden ).click( event );
    assert.equal( played.length, 0 );
    for ( const [ id, extension ] of [ [ shown, 'mp4' ], [ 'second', 'mp4' ], [ 'sound', 'mp3' ] ] ) {
        const button = click( id );
        const media = players.find( node => node.attrs.src === id + '.' + extension );
        const visibleCovers = coverFor( button ).filter( cover => cover.getClientRects().length );
        assert.equal( visibleCovers.length, id === 'sound' ? 0 : 1 );
        button.click( event );
        assert.equal( played.at( -1 ), media ); // The call is in the user activation, not deferred.
        await new Promise( resolve => setImmediate( resolve ) );
        assert.ok( visibleCovers.every( cover => cover.hidden ) );
        assert.equal( button.hidden, true );
        assert.equal( focused, media );
        assert.equal( media.tabIndex, 0 );
        if ( id === shown ) {
            assert.ok( ! click( 'second' ).hidden && ! coverFor( click( 'second' ) )[ 0 ].hidden );
        }
        if ( id === 'sound' ) assert.ok( media.parentElement.classList.contains( 'be-captured-media-playing' ) );
    }
    assert.equal( played.length, 3 );
    assert.equal( players.find( node => node.attrs.src === hidden + '.mp4' ).controls, false );
    assert.equal( coverFor( click( shown ) ).filter( cover => cover.hidden ).length, 1 );
}
Promise.all( [ checkDevice( false ), checkDevice( true ) ] ).catch( error => { console.error( error ); process.exitCode = 1; } );
JS;
$body = $document->getElementsByTagName('body')->item(0);
$data = json_encode(array('tree' => $pack($body), 'buttons' => $buttons, 'editor' => $definition['assets']['index.js'], 'view' => $definition['view_js']), JSON_THROW_ON_ERROR);
passthru('node -e ' . escapeshellarg($runner) . ' ' . escapeshellarg(base64_encode($data)), $status);
$assert(0 === $status, 'The shipped editor save and media view script honor the emitted contract.');
// An SVG-only overlay keeps the native action and inline artwork without
// requiring a generated block. The theme must supply the script on its own.
$iconPlayer = '<main><video src="demo.mp4" data-blocks-engine-capture-media-key="demo"></video>'
    . '<div class="poster" data-blocks-engine-capture-media-cover="demo"><button class="start" aria-label="Watch demo"'
    . ' data-blocks-engine-capture-action="play-media" data-blocks-engine-capture-action-media="demo">'
    . '<svg viewBox="0 0 24 24"><path fill="currentColor" d="M5 5l14 7-14 7z"/></svg></button></div></main>';
$iconResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $iconPlayer)))->toWordPressSitePlanView()['wordpress_site_plan'];
$iconMarkup = implode('', array_column($iconResult['pages'], 'canonical_block_markup'));
$assert(!str_contains($iconMarkup, '/copy-to-clipboard'), 'An SVG-only play overlay does not require a companion block.');
$findIconControl = static function (array $blocks) use (&$findIconControl): ?array {
    foreach ($blocks as $block) {
        if (isset($block['attrs']['metadata']['blocksEngineControlBox']['data-blocks-engine-button-action'])) return $block;
        $nested = $findIconControl($block['innerBlocks'] ?? array());
        if (null !== $nested) return $nested;
    }
    return null;
};
$iconControl = $findIconControl((new Runtime())->parseBlocks($iconMarkup));
$metadata = $iconControl['attrs']['metadata'] ?? array();
$box = $metadata['blocksEngineControlBox'] ?? array();
$assert('core/group' === ($iconControl['blockName'] ?? null) && 'button' === ($metadata['blocksEngineControlTagName'] ?? null)
    && 'button' === ($box['type'] ?? null) && 'Watch demo' === ($box['aria-label'] ?? null)
    && 'play-media' === ($box['data-blocks-engine-button-action'] ?? null) && bin2hex('demo') === ($box['data-blocks-engine-action-media'] ?? null), 'The core group publishes a named, keyboard-activatable play button.');
$iconImage = $iconControl['innerBlocks'][0] ?? array();
$assert('core/image' === ($iconImage['blockName'] ?? null) && str_contains($iconImage['attrs']['metadata']['blocksEngineInlineSvg']['svg'] ?? '', 'currentColor'), 'The editor can replace the icon, and its default artwork still takes its paint from the document.');
$assert('pass' === (new Runtime())->validateBlockSerialization($iconMarkup)['status'], 'The icon and its button box save valid core markup.');
$iconBootstrap = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::functionsPhp(array(), pages: $iconResult['pages']);
$assert(str_contains($iconBootstrap, 'wp_enqueue_script( \'blocks-engine-copy-to-clipboard\' )')
    && str_contains($iconBootstrap, 'function playMedia( button )'), 'The theme ships playback without a companion or a clipboard button.');

// A flex box around the one button must not become core/buttons without the action.
foreach ( array('block', 'flex', 'grid') as $display ) {
    $rowMarkup = (string) $transform('<style>.layer{display:' . $display . '}.play{width:50px;height:50px}</style><div class="player"><video data-blocks-engine-capture-media-key="film" src="film.mp4"></video>'
        . '<div data-blocks-engine-capture-media-cover="film"><div class="layer"><button type="button" class="play" aria-label="Play video" data-blocks-engine-capture-action="play-media" data-blocks-engine-capture-action-media="film"><svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="17" stroke="#fff"/></svg></button></div></div></div>')['serialized_blocks'];
    $assert(str_contains($rowMarkup, 'play-media') && str_contains($rowMarkup, bin2hex('film')), 'The button plays its video in a display:' . $display . ' box.');
}

fwrite(STDOUT, "Captured play media contract passed\n");
