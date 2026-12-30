<?php
declare(strict_types=1);

/**
 * A link around one box (`<a><div class="avatar"><span><svg></span></div></a>`)
 * hands its destination to the image inside, and what is left of it is a box.
 * That box folds into its only child on the same proof as a `div`:
 *
 * - the image keeps the link, and the link's own type rules (`a{margin:0}`)
 *   reach the child by the class naming their source tag;
 * - a rule that reaches the child through the link (`a>.avatar`), or that
 *   would change the child (`a{opacity:.5}` on a translucent child), keeps
 *   it; so does an attribute the fold cannot restate, or a box unlike the child's.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rlwf_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-link-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $css = '', array $link = array(), array $child = array(), string $attributes = ''): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><p>Intro</p>'
        . '<div class="byline" data-blocks-engine-node-id="row"><a href="/author/"' . $attributes . ' data-blocks-engine-node-id="a"><div class="avatar" data-blocks-engine-node-id="c">'
        . '<span class="disc" role="img" aria-label="Author" data-blocks-engine-node-id="s"><svg viewBox="0 0 10 10" width="32" height="32" class="face" data-blocks-engine-node-id="v"><circle cx="5" cy="5" r="5"></circle></svg></span></div></a>'
        . '<div class="meta" data-blocks-engine-node-id="m"><p data-blocks-engine-node-id="p1">Ada</p><p data-blocks-engine-node-id="p2">Today</p></div></div><p>Outro</p></main></body></html>';
    $box = array('box' => array(8, 120, 32, 32));
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'a{margin:0;padding:0;border:0;cursor:pointer;text-decoration:none}.byline{display:flex}.avatar{display:flex}.disc{display:block;width:32px;height:32px;overflow:hidden;border-radius:50%}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'row' => array('box' => array(8, 120, 1424, 48), 'styles' => array('display' => 'flex')),
            'a' => $link + $box,
            'c' => array_replace_recursive($box + array('styles' => array('display' => 'flex')), $child),
            's' => $box, 'v' => $box, 'm' => array('box' => array(40, 120, 200, 48)), 'p1' => array(), 'p2' => array(),
        )),
    )))->toArray();
    $markup = (string) $result['serialized_blocks'];
    rlwf_assert(1 === preg_match('#<a href="/author/?[^"]*"[^>]*><img#', $markup), 'the image should carry the link: ' . $markup);
    return array('folded' => 1 === preg_match('/<div class="wp-block-group (?=[^"]*\bavatar\b)[^"]*\bblocks-engine-subject-tag-a\b/', $markup), 'markup' => $markup);
};

$folded = $compile();
rlwf_assert($folded['folded'], 'the link box should fold into its child: ' . $folded['markup']);
$groups = static fn (array $page): int => substr_count($page['markup'], '<div class="wp-block-group');
rlwf_assert($groups($folded) === $groups($compile('a>.avatar{opacity:.9}')) - 1, 'the fold should save one group: ' . $folded['markup']);
rlwf_assert($compile('', array(), array(), ' data-hook="profile"')['folded'], 'an attribute nothing reads should not keep the link box');

rlwf_assert(! $compile('a>.avatar{opacity:.9}')['folded'], 'a rule reaching the child through the link should keep its box');
rlwf_assert(! $compile('a{opacity:.5}.avatar{opacity:.5}', array('styles' => array('opacity' => '0.5')), array('styles' => array('opacity' => '0.5')))['folded'], 'paint the child already declares should keep the link box');
rlwf_assert(! $compile('', array('box' => array(8, 120, 48, 48)))['folded'], 'a link with its own box should keep it');
rlwf_assert(! $compile('', array(), array(), ' title="Author page"')['folded'], 'an attribute the fold cannot restate should keep the link box');
rlwf_assert(! $compile('.avatar:only-child{opacity:.9}')['folded'], 'a sibling rule the child would stop matching should keep the link box');

echo "restated-link-wrapper-fold: ok\n";
