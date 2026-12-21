<?php
declare(strict_types=1);

/**
 * A button an author names apart from its content renders one caption and
 * announces another (#7363): `<button aria-label="Request email updates">↗</button>`
 * shows an arrow. The control metadata keeps `text` as the accessible name
 * and publishes the rendered caption and the name separately, so a consumer
 * does not paint the aria-label as the visible caption.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
    }
};
$submit = static function (string $html): array {
    $controls = (new HtmlTransformer())->transform($html)->toArray()['fallbacks'][0]['controls'] ?? array();
    return current(array_filter($controls, static fn(array $control): bool => in_array($control['type'] ?? '', array( 'submit', 'button' ), true))) ?: array();
};

$icon = $submit('<style>.sr{position:absolute;clip:rect(0 0 0 0)}</style><form class="newsletter-form"><label class="sr" for="e">Email address</label><input id="e" name="email" type="email" required><button aria-label="Request email updates">↗</button></form>');
$assert('↗' === ($icon['visible_text'] ?? null), 'the icon button publishes the glyph it renders as its caption', json_encode($icon));
$assert('Request email updates' === ($icon['accessible_name'] ?? null), 'the icon button publishes its aria-label as its accessible name', json_encode($icon));
$assert('Request email updates' === ($icon['text'] ?? null), 'text keeps the accessible name for existing consumers', json_encode($icon));

$hiddenGlyph = $submit('<form><input name="email" type="email"><button type="submit" aria-label="Send now"><span aria-hidden="true">×</span><span hidden>unused</span></button></form>');
$assert('×' === ($hiddenGlyph['visible_text'] ?? null) && 'Send now' === ($hiddenGlyph['accessible_name'] ?? null), 'an aria-hidden glyph is painted, a hidden span is not', json_encode($hiddenGlyph));

$plain = $submit('<form><input name="email" type="email"><button type="submit">Subscribe</button></form>');
$assert('Subscribe' === ($plain['text'] ?? null) && ! isset($plain['visible_text']) && ! isset($plain['accessible_name']), 'a button whose caption is its name publishes text alone', json_encode($plain));

$same = $submit('<form><input name="email" type="email"><button type="submit" aria-label="Subscribe"> Subscribe </button></form>');
$assert(! isset($same['visible_text']) && ! isset($same['accessible_name']), 'an aria-label equal to the caption adds nothing', json_encode($same));

$labelled = $submit('<style>.go{font-weight:700}</style><form><input name="email" type="email"><button type="submit" aria-label="Join the list"><span class="go">Go</span></button></form>');
$assert('go' === ($labelled['label_classes'] ?? null), 'the caption span is reported as the label element of a named button', json_encode($labelled));

// #8817: an icon-only button paints no text. Its caption is empty, not its
// aria-label, so a consumer renders the icon alone and keeps the name.
$svgOnly = $submit('<form><label for="ne">Email address</label><div style="display:grid;grid-template-columns:minmax(0,1fr) auto"><input id="ne" type="email" name="email" required><button type="submit" aria-label="Join newsletter" style="width:44px;height:44px;white-space:nowrap"><svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg></button></div></form>');
$assert('' === ($svgOnly['visible_text'] ?? null), 'an icon-only button publishes an empty caption', json_encode($svgOnly));
$assert('Join newsletter' === ($svgOnly['accessible_name'] ?? null) && 'Join newsletter' === ($svgOnly['text'] ?? null), 'an icon-only button keeps its aria-label as text and accessible name', json_encode($svgOnly));
$assert(! isset($svgOnly['label_classes']) && ! isset($svgOnly['label_parts']), 'an empty caption has no label element or parts', json_encode($svgOnly));

$iconSpan = $submit('<form><input name="email" type="email"><button type="submit" title="Search"><span class="icon-search"></span></button></form>');
$assert('' === ($iconSpan['visible_text'] ?? null) && 'Search' === ($iconSpan['accessible_name'] ?? null) && ! isset($iconSpan['label_classes']), 'a titled button with an empty icon span publishes an empty caption', json_encode($iconSpan));

$srOnly = $submit('<style>.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}</style><form><input name="email" type="email"><button type="submit"><svg aria-hidden="true"></svg><span class="sr-only">Subscribe</span></button></form>');
$assert('' === ($srOnly['visible_text'] ?? null) && 'Subscribe' === ($srOnly['accessible_name'] ?? null), 'a visually hidden caption is a name, not a painted caption', json_encode($srOnly));

$inputSubmit = $submit('<form><input name="email" type="email"><input type="submit" value="Sign up"></form>');
$assert('Sign up' === ($inputSubmit['text'] ?? null) && ! isset($inputSubmit['visible_text']) && ! isset($inputSubmit['accessible_name']), 'an input button paints its value, so it publishes text alone', json_encode($inputSubmit));

$namedInput = $submit('<form><input name="email" type="email"><input type="submit" value="Go" aria-label="Join the list"></form>');
$assert(! isset($namedInput['visible_text']), 'an input button never publishes an empty caption', json_encode($namedInput));

if ( $failures > 0 ) {
    exit(1);
}
fwrite(STDOUT, "form-button-visible-caption-accessible-name: ok\n");
