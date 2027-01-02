<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\DataAttributeReferences;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ConditionalPresentation;
use DOMElement;
use DOMXPath;

/**
 * Leaves out the closed original of a dialog that is stored open.
 *
 * The dialog projector leaves a menu panel in the page, because a native
 * navigation may take it over as its overlay, and adds the captured open dialog
 * beside it. Where no navigation took the panel, the button opens the dialog and
 * nothing can show the panel any more: an owner could edit it without effect.
 *
 * The panel stays wherever that is not proven: it can show at some width, holds
 * something else than the dialog, or anything outside it opens, names, scripts
 * or is styled by it.
 */
final class ClosedDialogCopies
{
    /** Carries the decision into the markup that the chrome journal keys a conversion by. */
    private const MARKER = 'data-blocks-engine-closed-dialog-copy';

    /** Elements that are content without any text. */
    private const CONTENT_TAGS = array( 'a', 'area', 'audio', 'button', 'canvas', 'embed', 'form', 'iframe', 'img', 'input', 'object', 'option', 'path', 'select', 'source', 'svg', 'textarea', 'use', 'video' );

    /** What those elements show, open or send. */
    private const CONTENT_ATTRIBUTES = array( 'action', 'alt', 'aria-label', 'd', 'data', 'href', 'method', 'name', 'placeholder', 'poster', 'src', 'srcset', 'type', 'value', 'xlink:href' );

    /** Elements that act on the page from wherever they stand. */
    private const PAGE_WIDE_TAGS = array( 'link', 'noscript', 'script', 'style', 'template' );

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly ConditionalPresentation $conditionalStyle,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /** Runs once navigation ownership is settled, before conversion. */
    public function suppress(DOMElement $root): void
    {
        foreach ( iterator_to_array($root->getElementsByTagName('dialog')) as $dialog ) {
            $panel = 'true' === SourceDom::attr($dialog, 'data-blocks-engine-captured-dialog') ? $this->unreachablePanel($dialog) : null;
            if ( null === $panel || ! $this->isClosedAtEveryWidth($panel) || self::content($panel) !== self::content($dialog)
                || $this->isAddressed($panel, $dialog) || ! $this->session->authorStyleAnalysis()->isUnreadByOtherElements($panel) ) {
                continue;
            }
            $panel->setAttribute(self::MARKER, '');
            $this->session->navigationProjectionState()->suppress($panel);
            $this->session->authorSelectorProjectionState()->omitElements(SourceDom::subtreeElements($panel));
        }
    }

    /** The panel that the dialog's buttons, and no others, opened in the source. */
    private function unreachablePanel(DOMElement $dialog): ?DOMElement
    {
        $state = $this->session->navigationProjectionState();
        if ( $state->isInsideSuppressed($dialog) ) {
            return null;
        }
        $xpath = new DOMXPath($dialog->ownerDocument);
        $names = array();
        $triggers = SourceDom::tokens(SourceDom::attr($dialog, 'data-blocks-engine-triggers'));
        foreach ( $triggers as $id ) {
            $matches = $xpath->query('//*[@id=' . SourceDom::xpathLiteral($id) . ']');
            $trigger = $matches && 1 === $matches->length ? $matches->item(0) : null;
            // A navigation that took the button over owns the panel, not the dialog.
            if ( ! $trigger instanceof DOMElement || $state->hasTargetForControl($trigger) || $state->isInsideSuppressed($trigger) ) {
                return null;
            }
            $names[trim(SourceDom::attr($trigger, CaptureEvidence::DIALOG_TRIGGER))] = true;
        }
        $panelName = (string) array_key_first($names);
        if ( 1 !== count($names) || '' === $panelName ) {
            return null;
        }
        $literal = SourceDom::xpathLiteral($panelName);
        $openers = $xpath->query('//*[@' . CaptureEvidence::DIALOG_TRIGGER . '=' . $literal . ']');
        $panels = $xpath->query('//*[@' . CaptureEvidence::DIALOG_PANEL . '=' . $literal . ']');
        $panel = $panels && 1 === $panels->length ? $panels->item(0) : null;

        return $panel instanceof DOMElement && $openers && count($triggers) === $openers->length
            && ! SourceDom::elementContains($panel, $dialog) && ! SourceDom::elementContains($dialog, $panel) ? $panel : null;
    }

    /** Whether the panel is the capture's own hidden box, which no author class or rule shows. */
    private function isClosedAtEveryWidth(DOMElement $panel): bool
    {
        $snapshot = json_decode(SourceDom::attr($panel, CaptureEvidence::EXISTING_PANEL), true);
        $classes = array_filter(SourceDom::classNames($panel), static fn (string $class): bool => ! str_starts_with($class, 'blocks-engine-'));
        if ( ! $panel->hasAttribute('hidden') || array( CaptureEvidence::DIALOG_CLASS ) !== array_values($classes)
            || $panel->hasAttribute('style') || $panel->hasAttribute(CaptureEvidence::RESTING_PANEL) || $panel->hasAttribute(CaptureEvidence::OBSERVED_PLACEMENT)
            || ( $panel->hasAttribute(CaptureEvidence::EXISTING_PANEL) && true !== ($snapshot['resting']['hidden'] ?? null) ) ) {
            return false;
        }
        $displays = $this->conditionalStyle->authorDeclaredValuesAtAnyViewport($panel, array( 'display' ))['display'] ?? array();

        return array() === array_filter($displays, static fn (string $value): bool => 1 !== preg_match('/^\s*none\b/i', $value))
            || $this->conditionalStyle->isDisplayNoneAtEveryViewport($panel);
    }

    /**
     * The words, links, images and fields of a box, in order.
     *
     * @return list<string|array<string, string>>
     */
    private static function content(DOMElement $box): array
    {
        $content = array();
        $text = '';
        foreach ( (new DOMXPath($box->ownerDocument))->query('.//text() | .//*', $box) ?: array() as $node ) {
            if ( ! $node instanceof DOMElement ) {
                $text .= $node->nodeValue;
                continue;
            }
            $shown = array();
            if ( in_array(strtolower($node->tagName), self::CONTENT_TAGS, true) ) {
                $shown = array( 'tag' => strtolower($node->tagName) );
                foreach ( self::CONTENT_ATTRIBUTES as $name ) {
                    if ( $node->hasAttribute($name) ) $shown[$name] = trim($node->getAttribute($name));
                }
            }
            if ( 0 < preg_match_all('/url\([^)]*\)/i', SourceDom::attr($node, 'style'), $images) ) {
                $shown['style'] = implode(' ', $images[0]);
            }
            if ( array() !== $shown ) {
                array_push($content, self::words($text), $shown);
                $text = '';
            }
        }
        $content[] = self::words($text);

        return $content;
    }

    private static function words(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Whether a script acts on the panel, or an element outside the panel and its dialog names something in it. */
    private function isAddressed(DOMElement $panel, DOMElement $dialog): bool
    {
        $ids = array();
        $scripted = self::namesInScripts(DataAttributeReferences::documentScripts($this->session, $panel));
        foreach ( SourceDom::subtreeElements($panel) as $node ) {
            if ( in_array(strtolower($node->tagName), self::PAGE_WIDE_TAGS, true)
                || ( ! $node->isSameNode($panel) && array() !== array_intersect_key($scripted, array_flip(SourceDom::classNames($node))) )
                || ( $this->runtimeIslands->isRuntimeDomTarget($node) && ! $this->runtimeIslands->isCapturedDialogRuntimeBinding($node) ) ) {
                return true;
            }
            $id = trim(SourceDom::attr($node, 'id'));
            if ( '' !== $id ) $ids[$id] = true;
        }
        if ( array() !== array_intersect_key($scripted, $ids) ) {
            return true;
        }
        $inside = new \SplObjectStorage();
        foreach ( array( ...SourceDom::subtreeElements($panel), ...SourceDom::subtreeElements($dialog) ) as $node ) {
            $inside[$node] = true;
        }
        $panelName = SourceDom::attr($panel, CaptureEvidence::DIALOG_PANEL);
        foreach ( $panel->ownerDocument->getElementsByTagName('*') as $node ) {
            if ( isset($inside[$node]) ) {
                continue;
            }
            if ( $panelName === SourceDom::attr($node, CaptureEvidence::DIALOG_CLOSE) ) {
                return true;
            }
            foreach ( $node->attributes as $attribute ) {
                foreach ( self::namedIds(strtolower($attribute->nodeName), $attribute->value) as $id ) {
                    if ( isset($ids[$id]) ) return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, int> The names in the strings of a script that are a whole string or stand in a selector. */
    private static function namesInScripts(string $scripts): array
    {
        preg_match_all('/"[^"\r\n]*"|\'[^\'\r\n]*\'|`[^`]*`/', $scripts, $strings);
        preg_match_all('/(?<=["\'`#.])[\w-]+/', implode("\n", $strings[0]), $names);

        return array_flip($names[0]);
    }

    /** @return list<string> The ids an attribute may name. */
    private static function namedIds(string $name, string $value): array
    {
        if ( str_starts_with($name, CaptureEvidence::ATTRIBUTE_PREFIX) ) {
            return array();
        }
        if ( 'href' === $name || 'xlink:href' === $name ) {
            return SourceDom::hrefFragmentIds($value);
        }
        $ids = preg_match_all('/url\(\s*["\']?#([^"\')\s]+)/i', $value, $matches) ? $matches[1] : array();
        if ( in_array($name, array( 'for', 'form', 'headers', 'list', 'popovertarget', 'commandfor' ), true) || str_starts_with($name, 'aria-') || str_starts_with($name, 'data-') ) {
            foreach ( SourceDom::tokens($value) as $token ) $ids[] = ltrim($token, '#');
        }

        return $ids;
    }
}
