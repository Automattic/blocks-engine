<?php
declare(strict_types=1);

/**
 * A link an owner adds to an imported menu takes the colour, font size and
 * font weight the links beside it share, also when an item has a dropdown:
 * core/navigation owns the value natively, and the added link inherits it.
 * What the menu already holds keeps its own values: a property stays on the
 * items when a dropdown link has none of its own or the links differ, and the
 * items keep the text values their line boxes and icons inherited before. A
 * link may leave its colour to the box around its label. Shared padding has no
 * attribute on the menu, so a rule states it for added links only.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

$base = 'body{color:#111;font-size:16px;line-height:1.5}.bar{display:flex;list-style:none;margin:0;padding:0}'
    . '.item{color:#224466;font-size:14px;font-weight:700}.item:hover{color:#cc0000}';
$own = '.entry{color:#333333;font-size:13px;font-weight:400}';
$submenu = '<ul class="sub"><li><a class="entry" href="/c">Gamma</a></li><li><a class="entry" href="/d">Delta</a></li></ul>';
$panel = '<div class="sub"><a class="entry" href="/c">Gamma</a><a class="entry" href="/d">Delta</a></div>';
$all = array( 'color' => '#224466', 'fontSize' => '14px', 'fontWeight' => '700' );

// name => [ extra CSS, submenu, class of the last link, values the navigation owns ]
$cases = array(
    'plain links sharing a class style' => array( '', '', 'item', $all ),
    'a submenu whose links have their own values' => array( $own, $submenu, 'item', $all ),
    'a submenu whose links sit outside list items' => array( $own, $panel, 'item', $all ),
    'a submenu outside list items whose links only inherit' => array( '.entry{letter-spacing:1px}', $panel, 'item', array() ),
    'a submenu whose links have some values of their own' => array( '.entry{color:#333333}', $submenu, 'item', array( 'color' => '#224466' ) ),
    'a submenu whose links only inherit' => array( '.entry{letter-spacing:1px}', $submenu, 'item', array() ),
    'a submenu whose links say inherit' => array( '.entry{color:inherit;font-size:inherit;font-weight:inherit}', $submenu, 'item', array() ),
    'top-level links that differ' => array( $own . '.lead{color:#008800;font-size:15px}', $submenu, 'item lead', array( 'fontWeight' => '700' ) ),
    'boxes sized from the menu font' => array( $own . '.bar{gap:1em}', $submenu, 'item', array( 'color' => '#224466', 'fontWeight' => '700' ) ),
    'a menu border in the text colour' => array( $own . '.bar{border-bottom:2px solid}', $submenu, 'item', array( 'fontSize' => '14px', 'fontWeight' => '700' ) ),
);

$failures = array();
foreach ( $cases as $name => [ $css, $dropdown, $last, $expected ] ) {
    $html = '<!doctype html><html><head><style>' . $base . $css . '</style></head><body><header><nav class="menu"><ul class="bar">'
        . '<li><a class="item" href="/a">Alpha</a></li><li><a class="item" href="/b">Beta</a>' . $dropdown . '</li>'
        . '<li><a class="' . $last . '" href="/e">Epsilon</a></li></ul></nav></header><main><p>Body text.</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    preg_match('/<!-- wp:navigation (\{.*?\}) -->/s', (string) ($result['serialized_blocks'] ?? ''), $match);
    $attrs = json_decode($match[1] ?? '', true);
    if ( ! is_array($attrs) ) {
        $failures[] = $name . ': the menu imports as core/navigation';
        continue;
    }
    $owned = array_filter(array(
        'color' => $attrs['customTextColor'] ?? null,
        'fontSize' => $attrs['style']['typography']['fontSize'] ?? null,
        'fontWeight' => $attrs['style']['typography']['fontWeight'] ?? null,
    ));
    if ( $expected !== $owned ) {
        $failures[] = $name . ': the navigation owns ' . json_encode($expected) . ', got ' . json_encode($owned);
    }

    $stylesheet = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        $stylesheet .= str_ends_with((string) ($asset['path'] ?? ''), '.css') ? (string) ($asset['content'] ?? '') : '';
    }
    // The imported items keep what they inherited; an added link has no
    // engine class, so it takes the navigation's values. The rule names their
    // markers: a class predicate would keep them from being published.
    preg_match('/>\.wp-block-navigation-item(?::is\([^)]*\)|\.blocks-engine-navigation-[\w-]+)\)\{([^}]*)\}/', $stylesheet, $kept);
    $inherited = array_intersect_key(array( 'color' => 'color:#111', 'fontSize' => 'font-size:16px', 'fontWeight' => 'font-weight:initial' ), $expected);
    if ( implode(';', $inherited) !== ($kept[1] ?? '') ) {
        $failures[] = $name . ': imported items keep ' . implode(';', $inherited) . ', got ' . ($kept[1] ?? 'nothing');
    }
    foreach ( array() === $inherited ? array() : array( 'open', 'close' ) as $button ) {
        if ( ! str_contains($stylesheet, '-container-' . $button . '{' . implode(';', $inherited) . '}') ) {
            $failures[] = $name . ': the overlay ' . $button . ' button keeps what it inherited';
        }
    }
    $plan = ClassPublisher::publish($result['source_reports']['wordpress_site_plan'], 'example');
    if ( array() === preg_grep('/^blocks-engine-navigation-instance-/', array_keys($plan[ClassPublisher::MAP_KEY] ?? array())) ) {
        $failures[] = $name . ': the menu ships published class names';
    }
    if ( 1 !== preg_match('/\.wp-block-navigation-item__content[^{}]*:hover\{color:#cc0000\}/', $stylesheet) ) {
        $failures[] = $name . ': the links keep their hover colour';
    }
}

// name => [ label CSS, label of the last link, colour the navigation owns ]
$labels = array(
    'labels sharing a colour' => array( '.label{color:#224466}.link:hover .label{color:#cc0000}', '<p class="label">Epsilon</p>', '#224466' ),
    'labels that differ' => array( '.label{color:#224466}.lead{color:#008800}', '<p class="lead">Epsilon</p>', null ),
    'a label beside text that only inherits' => array( '.label{color:#224466}', '<p class="label">Epsilon</p> new', null ),
);
foreach ( $labels as $name => [ $css, $last, $expected ] ) {
    $html = '<!doctype html><html><head><style>body{color:#111}.bar{display:flex;list-style:none;margin:0;padding:0}' . $css . '</style></head><body><header><nav class="menu"><ul class="bar">'
        . '<li><a class="link" href="/a"><p class="label">Alpha</p></a></li><li><a class="link" href="/b"><p class="label">Beta</p></a><ul class="sub"><li><a class="link" href="/c"><p class="label">Gamma</p></a></li></ul></li>'
        . '<li><a class="link" href="/e">' . $last . '</a></li></ul></nav></header><main><p>Body text.</p></main></body></html>';
    preg_match('/<!-- wp:navigation (\{.*?\}) -->/s', (string) ((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['serialized_blocks'] ?? ''), $match);
    $attrs = json_decode($match[1] ?? '', true);
    if ( ! is_array($attrs) || $expected !== ($attrs['customTextColor'] ?? null) ) {
        $failures[] = $name . ': the navigation owns ' . json_encode($expected) . ', got ' . json_encode($attrs['customTextColor'] ?? null);
    }
}

// name => [ link CSS, class of the last link, box an added link gets ]
$boxes = array(
    'links sharing their padding' => array( '.link{display:block;padding:8px 12px}', 'link', 'display:block;padding:8px 12px' ),
    'links with different padding' => array( '.link{padding:8px}.lead{padding:4px}', 'link lead', '' ),
    'links without padding' => array( '.link{display:block}', 'link', '' ),
);
foreach ( $boxes as $name => [ $css, $last, $expected ] ) {
    $html = '<!doctype html><html><head><style>body{color:#111}.bar{display:flex;list-style:none;margin:0;padding:0}.link{font-weight:700}' . $css . '</style></head><body><header><nav class="menu"><ul class="bar">'
        . '<li><a class="link" href="/a">Alpha</a></li><li><a class="link" href="/b">Beta</a></li><li><a class="' . $last . '" href="/e">Epsilon</a></li></ul></nav></header><main><p>Body text.</p></main></body></html>';
    $css = implode('', array_column((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['assets'] ?? array(), 'content'));
    preg_match('/>\.wp-block-navigation-link:not\(:is\([^)]*\)\)>\.wp-block-navigation-item__content\{([^}]*)\}/', $css, $match);
    if ( $expected !== ($match[1] ?? '') ) {
        $failures[] = $name . ': an added link gets ' . json_encode($expected) . ', got ' . json_encode($match[1] ?? '');
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "navigation shared link text: ok\n";
