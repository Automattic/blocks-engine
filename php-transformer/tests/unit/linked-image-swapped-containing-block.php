<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

// #7244: the padding spacer, not the moved link's line box, centers the logo.
$source = '<style>body{margin:0}.top{height:48px}'
    . '.main-header{display:flex;align-items:center;height:110px}'
    . '.header-logo{height:110px;width:368px;padding-left:100px}'
    . '.header-logo__link{height:inherit;display:inline-block;position:relative;width:100%;text-decoration:none}'
    . '.header-logo-image-container{position:relative}'
    . '.header-logo-image-container:after{content:"";display:block;padding-bottom:100px}'
    . '.header-logo-image{position:absolute;top:0;bottom:0;left:0;right:0;margin:auto;max-height:75px;max-width:250px}'
    . '.header-logo--left .header-logo-image{right:unset}</style>'
    . '<div class="top">Banner</div><div class="main-header"><div class="header-logo header-logo--left">'
    . '<a class="header-logo__link" href="/"><div class="header-logo-image-container">'
    . '<img class="header-logo-image" src="/wide.png" width="2400" height="2000" alt="Store logo">'
    . '</div></a></div><p>Search</p></div>';
$result = (new HtmlTransformer())->transform($source, array())->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$document = new DOMDocument();
@$document->loadHTML($result['serialized_blocks']);
$link = (new DOMXPath($document))->query('//figure[contains(@class,"header-logo-image-container")]/a[@href="/"]')->item(0);
if ( ! $link instanceof DOMElement || ! str_contains($result['serialized_blocks'], '<!-- wp:image ') ) {
    throw new RuntimeException('Expected the container to become a native image figure with the link inside.');
}
$matcher = new CssSelectorMatcher();
$transparent = false;
preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
foreach ( $rules as $rule ) {
    if ( str_contains($rule[2], 'display:block!important')
        && str_contains($rule[2], 'position:static!important')
        && str_contains($rule[2], 'height:auto!important')
        && str_contains($rule[2], 'width:auto!important')
        && $matcher->matches($link, $matcher->parse(trim($rule[1])))['matches'] ) {
        $transparent = true;
    }
}
if ( ! $transparent ) {
    throw new RuntimeException('The moved link must not form a positioned, sized box inside the image container.');
}

// A flex or grid card inside the link sized the image as its item: percentages
// resolved against the card. The moved link is the item now, so it must fill the
// card and lay the image out the same way, at every width the card does.
$linkBox = static function (string $containerCss) use ($matcher): string {
    $source = '<style>.cell>a{display:block}.card{height:118px;padding:0 18px;' . $containerCss . '}'
        . '.card img{max-width:94%;max-height:84px}</style>'
        . '<div class="cell"><a href="/partner"><div class="card"><img src="/logo.png" alt="Partner logo"></div></a></div>';
    $result = (new HtmlTransformer())->transform($source, array())->toArray();
    $document = new DOMDocument();
    @$document->loadHTML($result['serialized_blocks']);
    $link = (new DOMXPath($document))->query('//figure[contains(@class,"card")]/a[@href="/partner"]')->item(0);
    if ( ! $link instanceof DOMElement ) throw new RuntimeException('Expected the card to become an image figure with the link inside.');
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    preg_match_all('/([^{}]+)\{([^{}]*position:static!important[^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    foreach ( $rules as $rule ) {
        if ( $matcher->matches($link, $matcher->parse(trim($rule[1])))['matches'] ) return $rule[2];
    }
    return '';
};
foreach ( array( 'display:flex;align-items:center;justify-content:center', 'display:grid;place-items:center', '}@media (min-width:600px){.card{display:flex;align-items:center}' ) as $containerCss ) {
    $box = $linkBox($containerCss);
    foreach ( array( 'display:inherit!important', 'width:100%!important', 'height:100%!important', 'align-items:inherit!important', 'justify-content:inherit!important', 'justify-items:inherit!important' ) as $declaration ) {
        if ( ! str_contains($box, $declaration) ) throw new RuntimeException($containerCss . ': the moved link must stand in for its container, missing ' . $declaration . ' in ' . $box);
    }
}
if ( ! str_contains($linkBox('text-align:center'), 'display:block!important') ) {
    throw new RuntimeException('A link in a block container stays a plain block.');
}

echo "Linked image swapped containing block passed\n";
