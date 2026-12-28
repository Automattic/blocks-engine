<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$card = <<<'HTML'
<a class="story" data-hook="card" href="/stories/seedlings/" target="_blank" rel="noopener">
    <div class="picture"><div><img src="seedlings.jpg" alt="Seedlings"></div></div>
    <div class="copy">
        <div class="byline"><span>April 12</span><span>3 min read</span></div>
        <div class="description"><div class="title">Starting seedlings</div><div>Choose a sunny spot.</div></div>
    </div>
    <div class="footer"><hr><div><span>7 views</span></div></div>
</a>
HTML;
$style = '<style>a[data-hook="card"]{display:flex;flex-direction:column;text-decoration:none}.byline{font-size:12px}</style>';
$transform = static fn (string $html): array => (new HtmlTransformer())->transform($style . '<main>' . $html . '</main>')->toArray();
$out = $transform($card);
$markup = $out['serialized_blocks'];
$dom = new DOMDocument();
@$dom->loadHTML($markup);
$xpath = new DOMXPath($dom);
if (str_contains($markup, '/layout-shell')
    || 1 !== $xpath->query('//div[contains(@class,"story blocks-engine-stretched-link")]//p[contains(@class,"blocks-engine-stretched-link-carrier")]/a[@href="/stories/seedlings/" and @target="_blank" and @rel="noopener" and text()="Starting seedlings"]')->length
    || 1 !== $xpath->query('//a')->length) {
    throw new RuntimeException('The media card must carry its single editable destination on the title, not the byline or excerpt.');
}
if (!str_contains(implode("\n", array_column($out['assets'], 'content')), 'flex-direction:column')) {
    throw new RuntimeException('The source attribute selector must still style the card.');
}
foreach (array(
    str_replace('<hr>', '<hr><button>Save</button>', $card),
    str_replace('class="description"', 'class="description" style="position:relative"', $card),
    str_replace('class="title"', 'class="title" aria-hidden="true"', $card),
) as $unsafe) {
    if (!str_contains($transform($unsafe)['serialized_blocks'], '/layout-shell')) {
        throw new RuntimeException('Cards with a separate control or an unsuitable title must retain their link wrapper.');
    }
}
echo "Headingless media stretched-link card contract passed.\n";
