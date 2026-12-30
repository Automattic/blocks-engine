<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ConditionalPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeclaredPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TypographyPresentation;
use Closure;
use DOMElement;

final class ElementPresentationResolverFixture implements ElementPresentationResolver
{
    public function __construct(
        private readonly Closure $presentationAttributes,
        private readonly ?Closure $presentationDeclarations = null,
        private readonly ?Closure $structuralPresentationDeclarations = null,
        private readonly ?Closure $bakedTypographyFontSize = null,
        private readonly ?Closure $authorStructuralDeclarations = null
    ) {}

    public function presentationAttributes(DOMElement $element, array $excludedGeometryProperties = array(), array $forcedGeometryProperties = array()): array
    { return ($this->presentationAttributes)($element, $excludedGeometryProperties, $forcedGeometryProperties); }

    public function fragmentAnchor(DOMElement $element): string
    { return $element->getAttribute('id'); }

    public function presentationDeclarations(DOMElement $element): array
    { return null === $this->presentationDeclarations ? array() : ($this->presentationDeclarations)($element); }

    public function structuralPresentationDeclarations(DOMElement $element): array
    { return null === $this->structuralPresentationDeclarations ? array() : ($this->structuralPresentationDeclarations)($element); }

    public function authorStructuralDeclarations(DOMElement $element): array
    { return null === $this->authorStructuralDeclarations ? array() : ($this->authorStructuralDeclarations)($element); }

    public function typography(): TypographyPresentation
    {
        $bakedTypographyFontSize = $this->bakedTypographyFontSize;

        return new class ($bakedTypographyFontSize) implements TypographyPresentation {
            public function __construct(private readonly ?Closure $bakedTypographyFontSize) {}

            public function bakedTypographyFontSize(DOMElement $element): string
            { return null === $this->bakedTypographyFontSize ? '' : ($this->bakedTypographyFontSize)($element); }

            public function responsiveTypographyClassName(DOMElement $element): string
            { return ''; }
        };
    }

    public function isRightToLeft(DOMElement $element): bool
    {
        return false;
    }

    public function conditionalStyle(): ConditionalPresentation
    {
        return new class implements ConditionalPresentation {
            public function authorDeclaredValuesAtAnyViewport(DOMElement $element, ?array $properties): array { return array(); }
            public function declaredPresentation(DOMElement $element, string $property): DeclaredPresentation
            { return DeclaredPresentation::none(); }

            public function hasPropertyValueAtEveryViewport(DOMElement $element, string $property, string $value): bool
            { return false; }

            public function authoredControlPresentation(DOMElement $element, array $properties): array
            { return array(); }

            public function restatableConditionalValues(DOMElement $element, string $property, array $carried, ?callable $excludeSelector = null): array
            { return array(); }

            public function isDisplayNoneAtEveryViewport(DOMElement $element): bool
            { return false; }

            public function computesDisplayNoneAtEveryViewport(DOMElement $element): bool
            { return false; }
        };
    }

}
