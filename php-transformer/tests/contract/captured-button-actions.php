<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};

$buttons = '<section class="article-actions">'
    . '<button data-blocks-engine-capture-action="copy-page-address" aria-label="Share" class="share-icon"><svg width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M0 0h12v12z"/></svg></button>'
    . '<button data-blocks-engine-capture-action="print">Paper version</button>'
    . '<button data-blocks-engine-capture-action="unknown">Other</button></section>';
$header = '<header><a href="/">Index</a><button data-blocks-engine-capture-action="print">Print view</button></header>';
$files = array(array('path' => 'index.html', 'content' => '<!doctype html><title>Index</title>' . $header . '<main><p>Index</p></main>'));
foreach ( array( 'First', 'Second' ) as $title ) {
    $files[] = array(
        'path' => strtolower($title) . '.html',
        'metadata' => array('post_type' => 'post'),
        'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $header . '<main><article><h1>' . $title
            . '</h1><p>Article body: ' . $title . '.</p></article>' . $buttons . '</main></body></html>',
    );
}
$report = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports'];
$plan = $report['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$posts = array_values(array_filter($plan['pages'], static fn (array $page): bool => 'post' === $page['post_type']));
$assert(2 === count($posts), 'Both articles are planned as posts.');
$slug = $posts[0]['route_template'] ?? 'single';
$assert($slug === ($posts[1]['route_template'] ?? 'single'), 'Both posts use the same template.');
$markup = array_column($plan['templates'], 'canonical_block_markup', 'slug')[$slug];
$assert(str_contains($markup, '<!-- wp:post-content'), 'The shared template renders each article body.');
$assert(str_contains($markup, 'data-blocks-engine-button-action="copy-page-address"') && str_contains($markup, 'data-blocks-engine-button-action="print"'), 'Both actions survive in the shared template.');
$assert(str_contains($markup, '<svg') && str_contains($markup, 'aria-label="Share"') && str_contains($markup, 'aria-live="polite"'), 'The icon-only copy keeps its artwork, name and announcement.');
$assert(str_contains($markup, '>Other</button>') && 2 === substr_count($markup, 'data-blocks-engine-button-action='), 'The unknown action leaves an ordinary button.');
$assert(!str_contains($markup, 'data-blocks-engine-capture-action') && !str_contains($markup, 'copyText') && !str_contains($markup, 'data-blocks-engine-copy-text'), 'Neither evidence nor a clipboard payload is published in the shared template.');
$assert(!preg_match('~https?://|first\.html|second\.html~i', $markup), 'The shared markup contains neither article address.');

$parts = implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
$assert(str_contains($parts, 'data-blocks-engine-button-action="print">Print view</button>'), 'The same runtime contract survives in shared parts.');
$assert(!str_contains($parts, 'data-blocks-engine-capture-action'), 'Shared parts do not publish the capture attribute.');

$block = array_column($report['companion_plugin_payload']['blocks'], null, 'name')['copy-to-clipboard'];
$assert('file:./view.js' === $block['block_json']['viewScript'], 'The runtime is loaded with the block, not just on a particular route.');
$script = $block['view_js'];
$runner = <<<'JS'
const assert = require( 'node:assert/strict' );
const vm = require( 'node:vm' );
const script = Buffer.from( process.argv[1], 'base64' ).toString();
const markup = Buffer.from( process.argv[2], 'base64' ).toString();
async function checkArticle( path ) {
    const copied = [];
    const buttons = Array.from( markup.matchAll( /<button\b([^>]*)>(.*?)<\/button>/gs ), ( [ , open, body ] ) => {
        const attrs = Object.fromEntries( Array.from( open.matchAll( /([\w-]+)="([^"]*)"/g ), ( [ , name, value ] ) => [ name, value ] ) );
        const status = body.includes( 'aria-live="polite"' ) ? { textContent: '' } : null;
        return {
            attrs, status, dataset: {},
            getAttribute: name => attrs[ name ] ?? null,
            querySelector: selector => selector === '.blocks-engine-copy-to-clipboard__status' ? status : null,
            addEventListener( event, handler ) { assert.equal( event, 'click' ); this.click = handler; }
        };
    } );
    let prints = 0;
    const location = { href: 'https://example.test' + path };
    vm.runInNewContext( script, {
        document: {
            readyState: 'complete',
            querySelectorAll: selector => buttons.filter( button => selector.split( ',' ).some( arm => {
                const [ , name, value ] = arm.match( /\[([\w-]+)="([^"]+)"\]/ );
                return button.attrs[ name ] === value;
            } ) )
        },
        window: { location, print: () => { prints++; }, setTimeout: () => {} },
        navigator: { clipboard: { writeText: async text => { copied.push( text ); } } }
    } );
    // A location change after mounting must be visible to the click handler.
    location.href += '?mode=reading#section';
    const event = { preventDefault() {} };
    buttons.find( b => b.attrs['data-blocks-engine-button-action'] === 'copy-page-address' ).click( event );
    buttons.find( b => b.attrs['data-blocks-engine-button-action'] === 'print' ).click( event );
    assert.equal( buttons.find( b => !b.attrs['data-blocks-engine-button-action'] ).click, undefined );
    await Promise.resolve();
    assert.deepEqual( copied, [ location.href ] );
    assert.equal( prints, 1 );
    assert.equal( buttons.find( b => b.status ).status.textContent, 'Copied' );
}
Promise.all( [ checkArticle( '/first/' ), checkArticle( '/second/' ) ] ).catch( error => { console.error( error ); process.exitCode = 1; } );
JS;
passthru('node -e ' . escapeshellarg($runner) . ' ' . escapeshellarg(base64_encode($script)) . ' ' . escapeshellarg(base64_encode($markup)), $status);
$assert(0 === $status, 'The shipped runtime copies the current address, announces success and prints on both articles.');
fwrite(STDOUT, "Captured button actions contract passed\n");
