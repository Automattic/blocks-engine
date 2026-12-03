    function safeEditorUrl( value, formAction ) {
        value = String( value || '' );
        var previous;
        do {
            previous = value;
            value = value.replace( /&#(?:([0-9]+)|x([a-f0-9]+));/gi, function( entity, decimal, hex ) {
                var code = hex ? parseInt( hex, 16 ) : Number( decimal );
                return code < 32 || code === 127 ? '' : entity;
            } );
            if ( typeof document !== 'undefined' && value.includes( '&' ) ) {
                var decoder = document.createElement( 'textarea' );
                value = value.replace( /&(?:[a-z][a-z0-9]*|#[0-9]+|#x[a-f0-9]+);/gi, function( entity ) {
                    decoder.innerHTML = entity;
                    return decoder.value;
                } );
            }
            value = value.replace( /[\u0000-\u001f\u007f]/g, '' ).replace( /^ +| +$/g, '' );
        } while ( value !== previous );
        var scheme = /^([a-z][a-z0-9+.-]*):/i.exec( value.replace( / /g, '' ) );
        if ( ! scheme ) return value;
        var allowed = formAction ? /^(?:http|https)$/i : /^(?:http|https|mailto|tel)$/i;
        return value.toLowerCase().startsWith( scheme[0].toLowerCase() ) && allowed.test( scheme[1] ) ? value : '';
    }
