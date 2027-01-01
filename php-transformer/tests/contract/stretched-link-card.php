<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    'heading' => array('<div class="visual">Artwork</div><div><h3>Title</h3><p>Text</p></div>', 'h3', false),
    'editorial visual' => array('<div class="editorial-visual aspect-[16/10]"></div><div><h3>Title</h3><p>Summary</p></div>', 'h3', false),
    'inline summary' => array('<div class="visual"></div><div><h3>Title</h3><div><span>$15.00</span> <span>Price</span></div></div>', 'h3', false),
    'plain card' => array('<h3>Title</h3><p>Summary</p>', 'h3', false),
    'heading only' => array('<h3>Title</h3>', 'h3', false),
    'boxed heading only' => array('<div class="title"><div><h3>Title</h3></div></div>', 'h3', false),
    'gallery card' => array('<div class="visual"><figure><img src="one.png" alt="One"></figure><figure><img src="two.png" alt="Two"></figure></div><div><h3>Title</h3><p>Summary</p></div>', 'h3', false),
    'captioned figure' => array('<div class="visual"><figure><img src="one.png" alt="One"><figcaption>Caption</figcaption></figure></div><h3>Title</h3><p>Summary</p>', '', true),
    'read-more icon' => array('<div class="visual"></div><div><h3>Title</h3><p>Summary</p><span>Read guide <svg viewBox="0 0 24 24"><path d="M7 7h10v10"></path></svg></span></div>', 'h3', false),
    'trailing cue' => array('<div class="icon flex"></div><div><h3>Title</h3><p>Summary</p></div><span class="ml-auto">→</span>', 'h3', false),
    'text' => array('<div class="visual"></div><p>Text</p>', 'p', false),
    'button' => array('<div><h3>Title</h3><button>Choose</button></div>', '', true),
    // A cart button that does something of its own keeps the source wrapper.
    'other button' => array('<div><h3>Title</h3><p>Summary</p><button>Save</button></div>', '', true),
    'menu button' => array('<div><h3>Title</h3><p>Summary</p><button aria-haspopup="menu">Add to Cart</button></div>', '', true),
    'scripted button' => array('<div><h3>Title</h3><p>Summary</p><button onclick="choose()">Add to Cart</button></div>', '', true),
    'disabled button' => array('<div><h3>Title</h3><p>Summary</p><button disabled>Add to Cart</button></div>', '', true),
    'no carrier' => array('<pre>Code</pre>', '', true),
    'single label' => array('<div><p>Label</p></div>', '', true),
    'media card' => array('<img src="cover.png" alt=""><h3>Title</h3><p>Summary</p>', 'h3', false),
    'image and heading' => array('<img src="cover.png" alt="An illustrated cover"><h3>Title</h3>', 'h3', false),
    'icon row' => array('<svg viewBox="0 0 24 24"></svg><h3>Title</h3><p>Summary</p>', '', true),
    'headingless cue' => array('<div class="visual"></div><p>Text</p><span>→</span>', '', true),
    'role control' => array('<h3>Title</h3><p>Summary</p><span role="button" tabindex="0">Choose</span>', '', true),
    // A control role the keyboard cannot reach is a label the card link owns.
    'role label' => array('<div class="visual"><div role="img"></div></div><div><p>10 February 2025</p><h4 role="heading" aria-level="4">Title</h4><p>Summary</p><div><span role="button" aria-haspopup="menu">Continue Reading</span></div></div>', 'h4', false),
);
foreach ($cases as $name => [$content, $carrier, $shell]) {
    $card = '<a class="group block" id="card" href="/x/" target="_blank" rel="noopener">' . $content . '</a>';
    $out = (new HtmlTransformer())->transform('<main>' . $card . str_replace('id="card"', 'id="second"', $card) . '</main>')->toArray();
    $markup = $out['serialized_blocks'];
    if ($shell) {
        if (!str_contains($markup, '/layout-shell')) {
            throw new RuntimeException($name . ': unsafe cards must retain the layout shell');
        }
        continue;
    }
    if (str_contains($markup, '/layout-shell')) {
        throw new RuntimeException($name . ': safe cards must be native');
    }
    $stripComments = static fn (string $html): string => preg_replace('/<!--\s*\/?wp:[^>]*?-->/s', '', $html);
    $saved = $stripComments($markup);
    $again = (new HtmlTransformer())->transform($saved)->toArray();
    // Gallery and image lowering can pick up their own save classes on a
    // second pass. The saved HTML and heading link must stay the same.
    $stable = in_array($name, array('gallery card', 'media card', 'image and heading'), true)
        ? ('gallery card' !== $name || str_contains($markup, '<!-- wp:gallery ')) && $saved === $stripComments($again['serialized_blocks'])
        : $markup === $again['serialized_blocks'];
    if (!$stable) {
        throw new RuntimeException($name . ': saved stretched cards must be a fixed point' . "\n" . $markup . "\n" . $again['serialized_blocks']);
    }
    $dom = new DOMDocument();
    @$dom->loadHTML($markup);
    $xpath = new DOMXPath($dom);
    $groups = $xpath->query('//div[@id="card" and contains(concat(" ", @class, " "), " group ") and contains(concat(" ", @class, " "), " block ")]');
    $links = $xpath->query('//' . $carrier . '/a[@href="/x/" and @target="_blank" and @rel="noopener"]');
    if (1 !== $groups->length || 2 !== $links->length || 2 !== $xpath->query('//a')->length) {
        throw new RuntimeException($name . ': card identity and single preferred text destination must survive');
    }
    if ('image and heading' === $name) {
        if (2 !== $xpath->query('//div[contains(@class,"blocks-engine-stretched-link")]/figure/img[@src="cover.png" and @alt="An illustrated cover"]')->length) {
            throw new RuntimeException($name . ': the image must remain a separate block inside the linked card');
        }
        if (2 !== substr_count($markup, '"link":{"color":{"text":"inherit"}}')
            || 2 !== $xpath->query('//h3[contains(concat(" ", @class, " "), " has-link-color ")]/a')->length) {
            throw new RuntimeException($name . ': the heading link must inherit through its native colour control');
        }
    } elseif ('media card' === $name && str_contains($markup, 'has-link-color')) {
        throw new RuntimeException($name . ': existing summary cards must keep their current colour cascade');
    }
    $css = implode("\n", array_column($out['assets'], 'content'));
    if (1 !== substr_count($css, ':where(body:not(.editor-styles-wrapper):not(.wp-admin)) .blocks-engine-stretched-link-carrier>a::after{content:"";position:absolute;inset:0}')
        || !str_contains($css, ':where(.blocks-engine-stretched-link){position:relative}')) {
        throw new RuntimeException($name . ': multi-card pages must share one stretch rule');
    }
}
// A cart button with no action of its own only opens the product. It becomes a
// native button with the same destination, above the card's hitbox.
$card = '<a class="card" href="/x/" target="_blank" rel="noopener"><img src="cover.png" alt=""><div><h3>Title</h3><div><span>$15.00</span><span>Price</span></div><button type="submit" class="buy" tabindex="0" aria-disabled="false">Add to Cart</button></div></a>';
$out = (new HtmlTransformer())->transform('<style>.buy{padding:8px 16px;background:#656f8c;color:#fff}</style><main><p>Intro</p>' . $card . '</main>')->toArray();
$markup = $out['serialized_blocks'];
if (str_contains($markup, '/layout-shell') || str_contains($markup, '<button')) {
    throw new RuntimeException('a card with a button that follows its link must be native: ' . $markup);
}
$dom = new DOMDocument();
@$dom->loadHTML($markup);
$xpath = new DOMXPath($dom);
foreach (array('h3' => 'Title', 'div[contains(@class, "wp-block-button ")]' => 'Add to Cart') as $holder => $label) {
    $links = $xpath->query('//' . $holder . '/a[@href="/x/" and @target="_blank" and @rel="noopener"]');
    if (1 !== $links->length || $label !== trim($links->item(0)->textContent)) {
        throw new RuntimeException($label . ': must open the card destination');
    }
}
if (!str_contains(implode("\n", array_column($out['assets'], 'content')), ':where(.blocks-engine-stretched-link-button){position:relative;z-index:1}')) {
    throw new RuntimeException('the button must stay above the card hitbox');
}
echo "Stretched link card contract passed.\n";
