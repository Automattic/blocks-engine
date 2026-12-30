<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/**
 * Front-end copy contract shared by the generated copy-to-clipboard block and
 * a core button whose metadata names a copy payload: a control marked
 * `data-blocks-engine-copy="true"` copies `data-blocks-engine-copy-text` and
 * announces `data-blocks-engine-copy-announcement` in its live region.
 * Generated action buttons either copy the current address or open print.
 */
final class CopyToClipboardScript
{
    /** Keep the live region out of layout and centre bare action icons unless author CSS overrides it. */
    public const STATUS_CSS = '.blocks-engine-copy-to-clipboard__status{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}'
        . ':where(button[data-blocks-engine-action-icon-only]){display:inline-flex;align-items:center;justify-content:center}';

    public static function viewScript(): string
    {
        return <<<'JS'
( function() {
    function announce( button, message ) {
        var status = button.querySelector( '.blocks-engine-copy-to-clipboard__status' );
        if ( status ) {
            status.textContent = message;
        }
    }
    function copyText( text ) {
        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            return navigator.clipboard.writeText( text );
        }
        return new Promise( function( resolve, reject ) {
            var input = document.createElement( 'textarea' );
            input.value = text;
            input.setAttribute( 'readonly', '' );
            input.style.position = 'fixed';
            input.style.left = '-9999px';
            document.body.appendChild( input );
            input.select();
            try {
                document.execCommand( 'copy' ) ? resolve() : reject( new Error( 'copy failed' ) );
            } catch ( error ) {
                reject( error );
            }
            document.body.removeChild( input );
        } );
    }
    function mount( button ) {
        if ( button.dataset.blocksEngineCopyMounted ) {
            return;
        }
        button.dataset.blocksEngineCopyMounted = 'true';
        button.addEventListener( 'click', function( event ) {
            event.preventDefault();
            var action = button.getAttribute( 'data-blocks-engine-button-action' );
            if ( 'print' === action ) {
                window.print();
                return;
            }
            var text = 'copy-page-address' === action ? window.location.href : ( button.getAttribute( 'data-blocks-engine-copy-text' ) || '' );
            var announcement = button.getAttribute( 'data-blocks-engine-copy-announcement' ) || 'Copied';
            copyText( text ).then( function() {
                announce( button, announcement );
                window.setTimeout( function() { announce( button, '' ); }, 2000 );
            } );
        } );
    }
    function mountAll() {
        document.querySelectorAll( '[data-blocks-engine-copy="true"],button[data-blocks-engine-button-action="print"]' ).forEach( mount );
    }
    if ( 'loading' === document.readyState ) {
        document.addEventListener( 'DOMContentLoaded', mountAll );
    } else {
        mountAll();
    }
} )();
JS;
    }
}
