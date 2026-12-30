<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityProjection;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * A frame its lone image fills from the inside can be that image's figure.
 *
 * Image components commonly render `<span class="relative aspect-square
 * w-full"><img class="absolute inset-0 w-full h-full object-cover"></span>`:
 * the frame owns the box (its ratio sizes it) and the image is taken out of
 * flow to paint exactly that box. core/image models the pair as `figure >
 * img`, so the frame lowers as the image's figure: the figure takes the
 * frame's classes and identity while the image keeps its own rules, and the
 * same absolutely positioned image still fills its positioned figure. Lowered
 * as a Group around an Image instead, the frame is a wrapper an editor has to
 * click through without it meaning anything.
 *
 * Without a capture, the author cascade must prove a positioned box whose
 * ratio is its only sizing, with no padding or border between it and the
 * image, and the image must be absolutely positioned at all four zero insets
 * with a 100% width and height. Frames with identity, behavior, selectors
 * bound to them, a link, button or picture around them, or a crop focus core
 * cannot carry keep both boxes. A captured flex frame can also become the
 * figure if its static media host and image fill the same box at every width.
 */
final class PositionedImageFrameLowering
{
    private const FRAME_TAGS = array('div', 'span');

    private const FRAME_ATTRIBUTES = array('class', 'style');

    private const IMAGE_ATTRIBUTES = array(
        'src', 'srcset', 'sizes', 'alt', 'title', 'loading', 'decoding', 'fetchpriority',
        'width', 'height', 'class', 'style', 'crossorigin', 'referrerpolicy',
    );

    private const ZERO = array('0', '0px', '0%');

    public function __construct(
        private readonly ImageLowering $imageLowering,
        private readonly HtmlTransformerSession $session,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /** @return array<string, mixed>|null The core/image whose figure is the frame. */
    public function block(DOMElement $frame): ?array
    {
        $image = $this->filledFrameImage($frame);
        if (null === $image) {
            return $this->capturedFlexImageBlock($frame);
        }
        // The frame's ratio sizes this figure: the image inside is out of
        // flow, so the ratio cannot move down onto it as it does for an image
        // that carried the ratio class itself.
        $block = $this->imageLowering->convertImage($image, $frame, null, null, false, array(SourceBlockAttributeProjector::RATIO_FRAME_IMAGE_FIGURE_CLASS));

        return null !== $block && 'core/image' === ($block['blockName'] ?? null) ? $block : null;
    }

    /** @return array<string, mixed>|null A captured flex frame whose media host contributes no independent box. */
    private function capturedFlexImageBlock(DOMElement $frame): ?array
    {
        $evidence = $this->session->boxTreeWrapperEvidence();
        if ('div' !== strtolower($frame->tagName) || ! $evidence->hasEvidence()) return null;
        $host = $frame->firstElementChild;
        if (! $host instanceof DOMElement || $host->nextElementSibling || '' !== trim($frame->textContent)) return null;
        $image = SourceDom::imageOnlyCustomElement($host);
        if (null === $image || $image->parentNode !== $host
            || ! $this->hasOnlyAttributes($image, self::IMAGE_ATTRIBUTES)
            || ! $this->runtimeIslands->isSafeTransparentCustomElement($host) || $this->hasCropFocus($image)) return null;
        for ($ancestor = $frame->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if (in_array(strtolower($ancestor->tagName), array('a', 'button', 'picture'), true)) return null;
        }
        foreach (array($frame, $host, $image) as $node) {
            if (! $this->frameIdentityCanMove($node, $image)
                || $this->runtimeIslands->isRuntimeDomTarget($node)
                || array() !== $this->sourceElementDescription->interactiveAttributes($node)
                || ! $evidence->generatedBoxesAreEmpty($node)
                || ! $evidence->bordersAndPaddingAreZero($node)) return null;
        }
        if (! $evidence->sharesBorderBox($frame, $host) || ! $evidence->sharesBorderBox($host, $image)) return null;
        foreach (array('display' => array('block'), 'position' => array('static'), 'visibility' => array('visible'),
            'margin-top' => array('0px'), 'margin-right' => array('0px'), 'margin-bottom' => array('0px'), 'margin-left' => array('0px'),
            'transform' => array('none'), 'filter' => array('none'), 'background-image' => array('none'),
            'box-shadow' => array('none'), 'border-radius' => array('0px'), 'mask-image' => array('none'),
            'clip-path' => array('none'), 'mix-blend-mode' => array('normal')) as $property => $allowed) {
            $values = $evidence->usedValues($host, $property);
            if (null === $values || array_diff($values, $allowed)) return null;
        }
        foreach (array('overflow-x', 'overflow-y') as $axis) {
            $clip = $evidence->usedValues($frame, $axis);
            if (null === $clip || array_diff($clip, array('hidden')) || $clip !== $evidence->usedValues($host, $axis)) return null;
        }
        $display = $evidence->usedValues($frame, 'display');
        $position = $evidence->usedValues($image, 'position');
        if (null === $display || array_diff($display, array('flex')) || null === $position || array_diff($position, array('static'))) return null;
        $background = $evidence->usedValues($host, 'background-color');
        if (null === $background || array_filter($background, static fn (string $value): bool => ! CssValueInspector::isTransparentColor($value))) return null;
        $shape = $this->styleResolver->imageBox()->imageShapeDeclarations($image);
        foreach (array('width', 'height') as $axis) {
            if ('100%' !== CssValueInspector::comparable($shape[$axis]['value'] ?? '')
                || '100%' !== $this->styleResolver->resolvedDeclaration($host, $axis)) return null;
        }
        $arms = $this->flattenedHostRules($frame, $host, $image);
        $author = $this->session->authorStyleAnalysis();
        if (null === $arms || ! $author->isUnreadByOtherElements($host)) return null;
        // Share a carrier only among figures with the same restated arms.
        ksort($arms);
        $marker = $author->allocateStableMarker('attribute', 'captured-flex-frame-image:' . serialize($arms));
        $block = $this->imageLowering->convertImage($image, $frame, null, null, false, array($marker));
        if ('core/image' !== ($block['blockName'] ?? null)) return null;
        $projections = $this->session->authorSelectorProjectionState();
        foreach ($arms as $selector => [$scope, $weight]) {
            $projections->addRestatedSelectorArm($selector, $scope . ':where(.' . $marker . ') > :where(img)' . $weight);
        }
        return $block;
    }

    private function frameIdentityCanMove(DOMElement $node, DOMElement $image): bool
    {
        if ($node === $image) return true;
        $identity = new RestatedWrapperIdentity($this->session, $this->runtimeIslands);
        foreach (BoxTree::authoredAttributes($node) as $attribute) {
            $name = strtolower($attribute->name);
            if (in_array($name, self::FRAME_ATTRIBUTES, true)) continue;
            if (!str_starts_with($name, 'data-') || RestatedWrapperIdentity::DROP !== $identity->attributeUse($node, $name)[0]) return false;
        }
        return array() === SourceDom::eventMetadata($node);
    }

    /**
     * Only remove a host that sizes to its frame and clips on the same box.
     * Host opacity belongs to the lone image; leaf rules losing their ancestor
     * receive an arm with their original weight in the same stylesheet rule.
     *
     * @return array<string, array{string, string}>|null
     */
    private function flattenedHostRules(DOMElement $frame, DOMElement $host, DOMElement $image): ?array
    {
        $conditional = $this->styleResolver->conditionalStyle();
        if (array() !== SourceDeclarations::inline($host)
            || isset(SourceDeclarations::inline($image)['opacity'])
            || array() !== $conditional->stateAndPseudoElementDeclarations($host)
            || array() !== $conditional->stateAndPseudoElementDeclarations($image)) return null;
        $author = $this->session->authorStyleAnalysis();
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $after = new CssSelectorMatchCache();
        $arms = array();
        $knownHost = array('width' => '100%', 'height' => '100%', 'display' => 'block', 'overflow' => 'hidden', 'object-fit' => 'cover');
        $deviceGate = '/^(:where\(\[' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . '="[a-z0-9-]+"\]\))\s+/i';
        $candidates = array();
        $matches = array();
        foreach (array('host' => $host, 'image' => $image) as $part => $node) {
            foreach ($this->session->authorStyleRuleCandidates($node) as $rule) {
                $candidates[$rule['key']] = $rule;
                $matches[$part][$rule['key']] = $cache->matches($node, $rule['selector'], $rule['parsed'], true)['matches'];
            }
        }
        // Rehearse only the removed host: the normal type-selector projection
        // already maps the frame's source div to its replacement figure.
        $next = $image->nextSibling;
        $frame->replaceChild($image, $host);
        try {
            foreach ($this->session->authorStyleRuleCandidates($image, $after) as $rule) $candidates[$rule['key']] = $rule;
            foreach ($candidates as $rule) {
                $selector = trim($rule['selector']);
                $parsed = $rule['parsed'];
                $matchedHost = $matches['host'][$rule['key']] ?? false;
                $matchedImage = $matches['image'][$rule['key']] ?? false;
                $survives = $after->matches($image, $selector, $parsed, true)['matches'];
                if (($survives && !$matchedImage) || ($matchedImage && isset($rule['declarations']['opacity']))) return null;
                if (!$matchedHost && (!$matchedImage || $survives)) continue;
                if (null !== ($parsed['pseudo_state_suffix_span'] ?? null) || ! CssSelectorMatcher::dependsOnlyOnAncestors($parsed)) return null;
                if ($matchedHost) {
                    foreach ($rule['declarations'] as $name => $value) {
                        if ('opacity' !== $name && ($knownHost[$name] ?? null) !== CssValueInspector::comparable($value)) return null;
                    }
                    if ($matchedImage) return null;
                    if (!isset($rule['declarations']['opacity'])) continue;
                    if (array('opacity') !== array_keys($rule['declarations'])) return null;
                }
                $scope = '';
                if (preg_match($deviceGate, $selector, $device)) $scope = $device[1] . ' ';
                // Do not freeze another live attribute predicate into the marker.
                if (str_contains(substr($selector, strlen($scope)), '[')) return null;
                $weight = CssSpecificityProjection::shims($parsed, $author->specificityShim(), $author->classSpecificityShim(), $author->idSpecificityShim());
                $arms[$selector] = array($scope, $weight);
            }
        } finally {
            $frame->replaceChild($host, $image);
            $host->insertBefore($image, $next);
        }
        return $arms;
    }

    private function filledFrameImage(DOMElement $frame): ?DOMElement
    {
        if (!in_array(strtolower($frame->tagName), self::FRAME_TAGS, true)
            || !$this->hasOnlyAttributes($frame, self::FRAME_ATTRIBUTES)) {
            return null;
        }
        $image = null;
        foreach ($frame->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if (null !== $image || 'img' !== strtolower($child->tagName)) {
                    return null;
                }
                $image = $child;
                continue;
            }
            if (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent)) {
                return null;
            }
        }
        if (!$image instanceof DOMElement || $image->hasChildNodes()
            || !$this->hasOnlyAttributes($image, self::IMAGE_ATTRIBUTES)) {
            return null;
        }
        // A link, control or picture owns its own lowering of the media it wraps.
        for ($ancestor = $frame->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if (in_array(strtolower($ancestor->tagName), array('a', 'button', 'picture'), true)) {
                return null;
            }
        }
        foreach (array($frame, $image) as $element) {
            if ($this->runtimeIslands->isRuntimeDomTarget($element)
                || array() !== SourceDom::eventMetadata($element)
                || array() !== $this->sourceElementDescription->interactiveAttributes($element)) {
                return null;
            }
        }
        if (array() !== $this->session->authorSelectorProjectionState()->semanticMarkersForElement($frame)
            || $this->hasCropFocus($image)) {
            return null;
        }

        return $this->frameIsImageBox($frame, $image) ? $image : null;
    }

    /** @param array<int, string> $allowed */
    private function hasOnlyAttributes(DOMElement $element, array $allowed): bool
    {
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            // Engine bookkeeping on the source node is not authored identity.
            if (!in_array($name, $allowed, true) && !str_starts_with($name, 'data-blocks-engine-')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The frame is a positioned ratio box with no padding or border, and the
     * image is pinned to all four of its edges at its full size.
     */
    private function frameIsImageBox(DOMElement $frame, DOMElement $image): bool
    {
        $value = fn (DOMElement $element, string $property): string => $this->styleResolver->resolvedDeclaration($element, $property);
        if (!in_array($value($frame, 'position'), array('relative', 'absolute'), true)
            || 1 !== preg_match('#^[0-9.]+\s*(?:/\s*[0-9.]+)?$#', $value($frame, 'aspect-ratio'))
            || 'absolute' !== $value($image, 'position')) {
            return false;
        }
        // The ratio alone must size the frame's block axis.
        foreach (array('height' => array('', 'auto'), 'min-height' => array('', 'auto', '0', '0px'), 'max-height' => array('', 'none')) as $property => $unset) {
            if (!in_array($value($frame, $property), $unset, true)) {
                return false;
            }
        }
        foreach (array(array($frame, 'padding'), array($frame, 'border'), array($frame, 'border-width'), array($image, 'margin')) as [$element, $shorthand]) {
            if (!$this->statesNoLength($value($element, $shorthand))) {
                return false;
            }
        }
        $inset = $value($image, 'inset');
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            foreach (array(array($frame, 'padding-' . $side), array($frame, 'border-' . $side), array($frame, 'border-' . $side . '-width'), array($image, 'margin-' . $side)) as [$element, $property]) {
                if (!$this->statesNoLength($value($element, $property))) {
                    return false;
                }
            }
            $edge = $value($image, $side);
            if ('' === $edge) {
                $edge = $inset;
            }
            if (!in_array($edge, self::ZERO, true)) {
                return false;
            }
        }
        foreach (array('width', 'height') as $axis) {
            if ('100%' !== $value($image, $axis)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a box-edge value (padding, margin, border or its width) adds no
     * length: every length it states is zero. `border:0 solid #e5e7eb` (a
     * reset that only names a style and color) adds none.
     */
    private function statesNoLength(string $value): bool
    {
        if ('' === $value) {
            return true;
        }
        foreach (preg_split('/\s+/', $value) ?: array() as $token) {
            if (1 === preg_match('/^-?(?:\d+|\d*\.\d+)(?:[a-z%]+)?$/', $token) && 0.0 !== (float) $token) {
                return false;
            }
            if (in_array($token, array('thin', 'medium', 'thick'), true) || str_contains($token, '(')) {
                return false;
            }
        }

        return true;
    }

    /** An object-position crop core/image cannot carry on its own. */
    private function hasCropFocus(DOMElement $image): bool
    {
        $declarations = $this->styleResolver->imageBox()->imageShapeDeclarations($image);
        $position = strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations['object-position']['value'] ?? ''))));

        return '' !== $position && !in_array($position, array('center', 'center center', '50% 50%', 'unset', 'initial', 'revert', 'revert-layer'), true);
    }
}
