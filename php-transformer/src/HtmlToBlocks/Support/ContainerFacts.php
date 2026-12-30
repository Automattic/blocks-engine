<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use SplObjectStorage;
use WeakMap;

/** Conversion-scoped, descendant-only evidence for rejecting impossible matches. */
final class ContainerFacts
{
    public const CAROUSEL = 1;
    public const RUNTIME_TARGET = 2;
    public const MEDIA = 4;
    public const VARIANT = 8;
    public const ENTRY = 16;
    public const DISCLOSURE = 32;
    public const SCRIPT = 64;
    public const CANVAS = 128;
    public const TEMPLATE = 256;
    public const IFRAME = 512;
    public const FORM = 1024;
    public const RUNTIME_HEAVY = self::SCRIPT | self::CANVAS | self::TEMPLATE | self::IFRAME | self::FORM;

    private const TAGS = array(
        'script' => self::SCRIPT,
        'canvas' => self::CANVAS,
        'template' => self::TEMPLATE,
        'iframe' => self::IFRAME,
        'form' => self::FORM,
        'input' => self::ENTRY,
        'select' => self::ENTRY,
        'textarea' => self::ENTRY,
    );

    /** @var WeakMap<DOMDocument, self>|null */
    private static ?WeakMap $documents = null;
    /** @var SplObjectStorage<DOMElement, int> */
    private SplObjectStorage $descendants;
    private int $visits = 0;

    /** @param (Closure(DOMElement): bool)|null $runtimeTarget */
    private function __construct(private readonly ?Closure $runtimeTarget)
    {
        $this->descendants = new SplObjectStorage();
    }

    /** @param (Closure(DOMElement): bool)|null $runtimeTarget */
    public static function install(DOMDocument $document, ?Closure $runtimeTarget = null): self
    {
        self::$documents ??= new WeakMap();
        return self::$documents[$document] = new self($runtimeTarget);
    }

    public static function release(DOMDocument $document): void
    {
        if (null !== self::$documents) unset(self::$documents[$document]);
    }

    /** Unknown (including standalone recognizer calls) must keep the original scan. */
    public static function mayHave(DOMElement $root, int $anyOf): bool
    {
        return self::has($root, $anyOf) ?? true;
    }

    /** A definite answer only within the lifetime of the conversion index. */
    public static function has(DOMElement $root, int $anyOf): ?bool
    {
        $document = $root->ownerDocument;
        $facts = null === $document ? null : (self::$documents[$document] ?? null);
        return null === $facts ? null : 0 !== ($facts->below($root) & $anyOf);
    }

    /** Invalidate at the mutation boundary, including when restoring a temporary tree. */
    public static function changed(?DOMNode $element): void
    {
        $document = $element?->ownerDocument;
        $facts = null === $document ? null : (self::$documents[$document] ?? null);
        if (null === $facts) return;
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            unset($facts->descendants[$node]);
        }
    }

    public function visits(): int
    {
        return $this->visits;
    }

    private function below(DOMElement $root): int
    {
        if (isset($this->descendants[$root])) return $this->descendants[$root];
        $mask = 0;
        for ($child = $root->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            ++$this->visits;
            $tag = strtolower($child->tagName);
            $id = $child->getAttribute('id');
            $role = $child->getAttribute('role');
            $mask |= self::TAGS[$tag] ?? 0;
            if ($child->hasAttribute('aria-controls') || $child->hasAttribute('aria-expanded')) $mask |= self::DISCLOSURE;
            if ('source' === $child->localName && '' !== $child->getAttribute('srcset')) $mask |= self::MEDIA;
            if (str_contains($id, CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX)) $mask |= self::VARIANT;
            // Deliberately broader than carousel ownership: the existing recognizer
            // still resolves evidence precedence, token boundaries and the list path.
            if ($child->hasAttribute(CaptureEvidence::GALLERY) || $child->hasAttribute(CaptureEvidence::GALLERY_STAGE)
                || $child->hasAttribute('data-blocks-engine-slideshow') || 'carousel' === strtolower(trim($child->getAttribute('aria-roledescription')))
                || preg_match('/carousel|gallery|slider|slideshow/i', $tag . ' ' . $id . ' ' . $role . ' ' . $child->getAttribute('class'))) {
                $mask |= self::CAROUSEL;
            }
            if (null !== $this->runtimeTarget && ($this->runtimeTarget)($child)) $mask |= self::RUNTIME_TARGET;
            $mask |= $this->below($child);
        }
        return $this->descendants[$root] = $mask;
    }
}
