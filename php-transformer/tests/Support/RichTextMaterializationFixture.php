<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

final class RichTextMaterializationFixture implements RichTextMaterialization
{
    /** @param array<string, Closure> $operations */
    public function __construct(private readonly array $operations = array()) {}

    /** @param array<int, string> $excludedTags */
    public function content(DOMElement $element, array $excludedTags = array(), bool $includeElement = false, ?DOMElement $liftedTarget = null): string { return isset($this->operations['content']) ? ($this->operations['content'])($element, $excludedTags) : (string) $element->textContent; }
    public function blockFragmentTarget(DOMElement $block): ?DOMElement { return null; }
    public function innerHtml(DOMElement $element, ?DOMElement $serialized = null): string { return SourceDom::innerHtml($serialized ?? $element); }
    public function keptTagMarkup(DOMElement $element): string { return SourceDom::outerHtml($element); }
    public function requiresHtmlFallback(string $content): bool { return isset($this->operations['requiresHtmlFallback']) && ($this->operations['requiresHtmlFallback'])($content); }
    public function hasStructuralHtml(string $content): bool { return isset($this->operations['hasStructuralHtml']) && ($this->operations['hasStructuralHtml'])($content); }
    public function inlineVisualDeclarations(DOMElement $element): array { return isset($this->operations['inlineVisualDeclarations']) ? ($this->operations['inlineVisualDeclarations'])($element) : array(); }
    public function withoutKeptFormatTagDeclarations(DOMElement $element, array $declarations): array { return $declarations; }
    public function contentWithoutDecorativeSvg(DOMElement $element): string { return $this->content($element); }
    public function contentWithMaterializedSvgImages(DOMElement $element, string $content, ?\Closure $imageMarkup = null): ?string { return isset($this->operations['contentWithMaterializedSvgImages']) ? ($this->operations['contentWithMaterializedSvgImages'])($element, $content) : $content; }
    public function contentWithInlineSafeButtonsLowered(DOMElement $element, string $content): ?string { return isset($this->operations['contentWithInlineSafeButtonsLowered']) ? ($this->operations['contentWithInlineSafeButtonsLowered'])($element, $content) : null; }
    public function requiresHtmlFallbackWithoutNativeSvgImageObjects(string $content): bool { return $this->requiresHtmlFallback($content); }
    public function requiresHtmlFallbackForElement(DOMElement $element, string $content): bool { return $this->requiresHtmlFallbackWithoutNativeSvgImageObjects($content); }
    public function containsNativeSvgImageObject(string $content): bool { return isset($this->operations['containsNativeSvgImageObject']) && ($this->operations['containsNativeSvgImageObject'])($content); }
    public function stripDecorativeSvg(string $content): string { return $content; }
    public function markupWithOwnedTextColors(DOMElement $element, bool $includeElement, bool $ownElementColor = false): string { return $includeElement ? SourceDom::outerHtml($element) : SourceDom::innerHtml($element); }
    public function carryLabelColors(DOMElement $label, DOMElement $copy): void {}
}
