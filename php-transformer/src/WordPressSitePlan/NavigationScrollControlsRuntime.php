<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Renders a scrolling menu's recorded previous and next controls inside its
 * core navigation. They start hidden and show only while the menu has more
 * content on their side, so a menu that fits, or a page without script, shows
 * none. Like the source's, they are pointer aids: keyboard and assistive
 * technology reach the links themselves, which scroll into view on focus.
 */
final class NavigationScrollControlsRuntime
{
    public static function source(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/navigation', static function ( string $content, array $block ): string {
    $controls = $block['attrs']['metadata']['blocksEngineNavigationScrollControls'] ?? null;
    $end = strrpos( $content, '</nav>' );
    if ( ! is_array( $controls ) || false === $end ) return $content;
    $attributes = array_fill_keys( array( 'xmlns', 'width', 'height', 'viewbox', 'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'points', 'transform', 'class', 'style' ), true );
    $allowed = array_fill_keys( array( 'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon' ), $attributes );
    $html = '';
    foreach ( array( 'back' => -1, 'forward' => 1 ) as $name => $direction ) {
        $svg = is_string( $controls[ $name ] ?? null ) ? wp_kses( $controls[ $name ], $allowed ) : '';
        if ( ! str_starts_with( $svg, '<svg' ) ) return $content;
        $html .= '<span class="blocks-engine-navigation-scroll-control is-' . $name . '" data-direction="' . $direction . '" aria-hidden="true" hidden><button type="button" tabindex="-1">' . $svg . '</button></span>';
    }
    return substr_replace( $content, $html, $end, 0 );
}, 20, 2 );
PHP
            . "\nadd_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-navigation-scroll-controls', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-navigation-scroll-controls' ); wp_add_inline_script( 'blocks-engine-navigation-scroll-controls', " . var_export(self::viewScript(), true) . " ); } );";
    }

    private static function viewScript(): string
    {
        return <<<'JS'
( function() {
    function mount( nav ) {
        var controls = [].slice.call( nav.querySelectorAll( ':scope > .blocks-engine-navigation-scroll-control' ) );
        var scroller = nav;
        while ( scroller && ! /^(auto|scroll)$/.test( getComputedStyle( scroller ).overflowX ) ) scroller = scroller.parentElement;
        if ( ! controls.length || ! scroller || scroller === document.body || scroller === document.documentElement ) return;
        function update() {
            var style = getComputedStyle( nav );
            var rtl = 'rtl' === style.direction;
            var range = scroller.scrollWidth - scroller.clientWidth;
            // Distance from the left edge; a right-to-left scroller counts down from 0.
            var left = scroller.scrollLeft + ( rtl ? range : 0 );
            var row = /flex/.test( style.display ) && 0 === style.flexDirection.indexOf( 'row' );
            controls.forEach( function( control ) {
                var back = '-1' === control.dataset.direction;
                control.hidden = ! row || ( back ? left <= 1 : left >= range - 1 );
                // Each control sits at its own end of the row without taking space there.
                control.style.order = back === rtl ? 9999 : -9999;
                control.style[ back === rtl ? 'marginInlineStart' : 'marginInlineEnd' ] = '-' + ( parseFloat( style.columnGap ) || 0 ) + 'px';
            } );
        }
        controls.forEach( function( control ) {
            // Hidden from assistive technology, so a press must not focus it.
            control.firstElementChild.addEventListener( 'mousedown', function( event ) { event.preventDefault(); } );
            control.firstElementChild.addEventListener( 'click', function() {
                scroller.scrollBy( {
                    left: Number( control.dataset.direction ) * scroller.clientWidth * 0.8,
                    behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth'
                } );
            } );
        } );
        // Bring a link reached by keyboard clear of the controls and the edges.
        nav.addEventListener( 'focusin', function( event ) {
            if ( ! event.target.matches( ':focus-visible' ) || event.target.closest( '.wp-block-navigation__submenu-container' ) ) return;
            var link = event.target.getBoundingClientRect();
            var view = scroller.getBoundingClientRect();
            var inset = Math.max.apply( null, controls.map( function( control ) { return control.firstElementChild.offsetWidth; } ) );
            var before = link.left - view.left - inset;
            var after = link.right - view.right + inset;
            if ( before < 0 ) scroller.scrollBy( before, 0 );
            else if ( after > 0 ) scroller.scrollBy( Math.min( after, before ), 0 );
        } );
        scroller.addEventListener( 'scroll', update, { passive: true } );
        window.addEventListener( 'resize', update );
        if ( window.ResizeObserver ) {
            var observer = new ResizeObserver( update );
            observer.observe( scroller );
            observer.observe( nav );
        }
        update();
    }
    function mountAll() {
        var navs = new Set();
        document.querySelectorAll( '.blocks-engine-navigation-scroll-control' ).forEach( function( control ) { navs.add( control.parentElement ); } );
        navs.forEach( mount );
    }
    if ( 'loading' === document.readyState ) document.addEventListener( 'DOMContentLoaded', mountAll ); else mountAll();
} )();
JS;
    }
}
