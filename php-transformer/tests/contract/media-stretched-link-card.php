<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Category overlays and product cards need no editorial summary to be safe.
foreach (array(
    '<img src="category.jpg" alt=""><div class="shade"></div><p>Category</p>',
    '<img src="product.jpg" alt=""><div><p>Brand</p><p>Product</p><p>Price</p></div>',
    '<div><img src="product.jpg" alt=""></div><div><p>Brand</p><p>Product</p><p>Price</p></div>',
    '<div class="visual"><img src="service.jpg" alt=""></div><div class="body"><h3>Service</h3><p>Description</p><span>Learn more →</span></div>',
    '<div class="card__bg"><img src="category.jpg" alt=""></div><div class="overlay"><p>Category</p><h3>Service</h3><p>Description</p></div>',
    // A direct-child image is its own visual region, and a text-only div
    // beside the heading is the summary (a CMS list card with a "Read more" row).
    '<img src="story.jpg" alt=""><h3>Story</h3><p>Summary</p>',
    '<img src="story.jpg" alt=""><div><h3>Story</h3><div>Summary</div><div class="more"><div>Read more</div><img src="arrow.svg" alt=""></div></div>',
) as $content) {
    $out = (new HtmlTransformer())->transform('<main><a class="group" href="/destination/">' . $content . '</a></main>')->toArray();
    $markup = $out['serialized_blocks'];
    $dom = new DOMDocument();
    @$dom->loadHTML($markup);
    $xpath = new DOMXPath($dom);
    $carrier = str_contains($content, '<h3>') ? 'h3' : 'p';
    if (str_contains($markup, '/layout-shell')
        || 1 !== $xpath->query('//div[contains(@class,"blocks-engine-stretched-link")]')->length
        || 1 !== $xpath->query('//' . $carrier . '/a[@href="/destination/"]')->length
        || 1 !== $xpath->query('//a')->length) {
        throw new RuntimeException('Safe media/label cards need one native editable destination: ' . $markup);
    }
}
// A second hitbox, or a layer stacked over the stretched hitbox, cannot
// share the card's single native destination.
foreach (array(
    '<img src="story.jpg" alt=""><div><h3>Story</h3><div>Summary</div><div style="position:absolute;top:0;z-index:1">New</div></div>',
    '<img src="story.jpg" alt=""><div><h3>Story</h3><div>Summary</div><button>Save</button></div>',
    '<img src="story.jpg" alt=""><div><h3>Story</h3><div>Summary</div><span role="button" tabindex="0">Share</span></div>',
) as $content) {
    $out = (new HtmlTransformer())->transform('<main><a class="card" href="/story/">' . $content . '</a></main>')->toArray();
    if (!str_contains($out['serialized_blocks'], '<a class="card" href="/story/">')
        || str_contains($out['serialized_blocks'], 'blocks-engine-stretched-link')) {
        throw new RuntimeException('Cards with another control must retain their source link: ' . $out['serialized_blocks']);
    }
}
echo "Media stretched-link card contract passed.\n";
