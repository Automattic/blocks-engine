<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use DOMDocument;

/**
 * Immutable compiled documents, indexed once for all author stylesheets.
 *
 * Work is keyed on content, not on the route that asks. Routes whose
 * documents have the same structure (tags, attributes, tree shape and the
 * text emptiness `:empty` reads; other text is never read) share one
 * representative, and an element's result is reported by its document-order
 * ordinal, which is the same on every route of the group. Elements whose
 * ancestor chains carry the same tags and attributes, such as one shared
 * shell appended to every route, share each result of a selector that reads
 * only ancestors. Both keys live as long as this index, one compose pass.
 *
 * Routes built with one shared tail (withSharedTail()) hold that tail once
 * and are composed in front of it in turn; the index changes no document
 * otherwise.
 */
final class RouteSelectorMatchIndex
{
    private CssSelectorMatchCache $cache;
    /** @var array<string, int> Route to its number, which keys its elements in the match cache. */
    private array $numbers = array();
    /** @var array<string, list<int>> Representative route to its elements' interned ancestor-chain content, by document-order ordinal. */
    private array $ancestry = array();
    /** @var array<string, string> Route to the first route with the same document structure. */
    private array $representatives = array();
    private array $owners = array();
    /** @var array<string, list<\DOMElement>> Representative route with its own document to its elements, by ordinal. */
    private array $documents = array();
    /** @var array<string, array{nodes: list<\DOMNode>, elements: list<\DOMElement>, html: array<string, string>, body: array<string, string>}> Representative route composed with the shared tail. */
    private array $routes = array();
    /** @var array{html: \DOMElement, body: \DOMElement, first: ?\DOMNode, elements: list<\DOMElement>, keys: array<string, list<int>>, composed: ?string}|null */
    private ?array $tail = null;
    private ?string $bound = null;
    /** @var list<\DOMElement> */
    private array $boundElements = array();
    /** @var array<string, array<string, list<int>>> Representative route to tag, id and class keys to their element ordinals, ascending; a composed route's own elements only. */
    private array $keys = array();
    private array $selectors = array();
    private array $hits = array();
    private array $cascadeArms = array();
    private array $cascadeMatches = array();
    private int $resolutions = 0;
    /** @var array<string, array<string, true>> Classes self-closing dynamic blocks render, per route. */
    private array $dynamicClasses = array();

    /** @param array<string,DOMDocument> $documents */
    public function __construct(array $documents = array())
    {
        $this->cache = new CssSelectorMatchCache();
        // Transient: only the interned ids outlive construction.
        $chains = $structures = array();
        foreach ($documents as $owner => $document) {
            $scan = $this->scan((string) $owner, $document, $chains);
            if (!$this->represent((string) $owner, $scan, $structures)) continue;
            $this->documents[$owner] = $scan['elements'];
            $this->keys[$owner] = $this->keysOf($scan['elements']);
        }
    }

    /**
     * An index over route documents that each end with the same markup,
     * such as every template part a route may render. Each document is
     * `<html><body>` . markup . tail, with the route's html and body
     * attributes set, and is matched exactly as that whole document.
     *
     * The tail is parsed once. A route's own nodes are kept apart and
     * moved in front of it while that route is matched, so a long tail is
     * not held once per route. Each route's whole document is still parsed
     * once to prove the composed one has the same elements, attributes,
     * tree and text emptiness; a route whose markup the parser joins to the
     * tail differently keeps its whole document.
     *
     * @param array<string, array{markup: string, html?: array<string, string>, body?: array<string, string>}> $routes
     */
    public static function withSharedTail(array $routes, string $tail): self
    {
        $index = new self();
        $shared = self::parse($tail, array(), array());
        $html = $shared->documentElement;
        $body = $shared->getElementsByTagName('body')->item(0);
        $first = $body?->firstChild;
        if (!$html instanceof \DOMElement || !$body instanceof \DOMElement || $html !== $body->parentNode) $shared = null;
        else {
            $elements = array_slice(iterator_to_array($shared->getElementsByTagName('*'), false), 2);
            $index->tail = array('html' => $html, 'body' => $body, 'first' => $first, 'elements' => $elements, 'keys' => $index->keysOf($elements), 'composed' => null);
        }
        $chains = $structures = array();
        foreach ($routes as $owner => $route) {
            $owner = (string) $owner;
            $document = self::parse($route['markup'] . $tail, $route['html'] ?? array(), $route['body'] ?? array());
            $scan = $index->scan($owner, $document, $chains);
            if (!$index->represent($owner, $scan, $structures)) continue;
            if (null !== $shared && !$scan['unique'] && $index->compose($owner, $route['markup'], $document)) {
                $composed = $index->scan($owner, $shared, $chains);
                if ($composed['structure'] === $scan['structure'] && $composed['elements'] === $index->elementsOf($owner)) {
                    // The tail's keys are shared; the route keys its own elements.
                    $index->keys[$owner] = $index->keysOf(array_merge(array($html, $body), $index->routes[$owner]['elements']));
                    continue;
                }
                $index->decompose($owner);
            }
            $index->documents[$owner] = $scan['elements'];
            $index->keys[$owner] = $index->keysOf($scan['elements']);
        }
        return $index;
    }

    /** @param array<string, string> $html @param array<string, string> $body */
    private static function parse(string $markup, array $html, array $body): DOMDocument
    {
        $document = \Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
        foreach (array('html' => $html, 'body' => $body) as $tag => $attributes) {
            $element = $document->getElementsByTagName($tag)->item(0);
            foreach ($attributes as $name => $value) $element?->setAttribute((string) $name, (string) $value);
        }
        return $document;
    }

    /**
     * Import a route's own markup into the shared tail's document and put
     * it in front of the tail, with the html and body attributes of the
     * route's whole document.
     */
    private function compose(string $owner, string $markup, DOMDocument $whole): bool
    {
        $own = self::parse($markup, array(), array())->getElementsByTagName('body')->item(0);
        if (null === $own) return false;
        $nodes = $elements = array();
        foreach ($own->childNodes as $child) $nodes[] = $this->tail['body']->ownerDocument->importNode($child, true);
        foreach ($nodes as $node) {
            if (!$node instanceof \DOMElement) continue;
            $elements[] = $node;
            foreach ($node->getElementsByTagName('*') as $element) $elements[] = $element;
        }
        $attributes = static function (?\DOMElement $element): array {
            $values = array();
            foreach ($element?->attributes ?? array() as $attribute) $values[$attribute->nodeName] = $attribute->value;
            return $values;
        };
        $this->routes[$owner] = array('nodes' => $nodes, 'elements' => $elements, 'html' => $attributes($whole->documentElement), 'body' => $attributes($whole->getElementsByTagName('body')->item(0)));
        $this->composeTail($owner);
        return true;
    }

    /** Drop a composed route whose document the composition does not reproduce. */
    private function decompose(string $owner): void
    {
        foreach ($this->routes[$owner]['nodes'] as $node) $node->parentNode?->removeChild($node);
        unset($this->routes[$owner]);
        $this->tail['composed'] = null;
        $this->bound = null;
        $this->boundElements = array();
    }

    /** Put a composed route's own nodes in front of the shared tail. */
    private function composeTail(string $owner): void
    {
        $tail = &$this->tail;
        if ($owner === $tail['composed']) return;
        if (null !== $tail['composed']) foreach ($this->routes[$tail['composed']]['nodes'] as $node) $node->parentNode?->removeChild($node);
        $route = $this->routes[$owner];
        foreach ($route['nodes'] as $node) $tail['body']->insertBefore($node, $tail['first']);
        foreach (array('html', 'body') as $tag) {
            $element = $tail[$tag];
            while ($element->attributes->length > 0) $element->removeAttributeNode($element->attributes->item(0));
            foreach ($route[$tag] as $name => $value) $element->setAttribute($name, $value);
        }
        $tail['composed'] = $owner;
    }

    /**
     * One document's elements in document order with their interned
     * ancestor chains, and its structure.
     *
     * @param array<string, int> $chains
     * @return array{elements: list<\DOMElement>, ancestry: list<int>, structure: string, dynamic: array<string, true>, unique: bool}
     */
    private function scan(string $owner, DOMDocument $document, array &$chains): array
    {
        $this->numbers[$owner] ??= count($this->numbers);
        $elements = $ancestry = $dynamic = array();
        $ordinals = new \WeakMap();
        $structure = '';
        $unique = false;
        foreach ($document->getElementsByTagName('*') as $element) {
            $ordinal = count($elements);
            $elements[] = $element;
            $ordinals[$element] = $ordinal;
            $ancestry[] = self::ancestry($element, $element->parentNode instanceof \DOMElement && isset($ordinals[$element->parentNode]) ? $ancestry[$ordinals[$element->parentNode]] : null, $this->numbers[$owner] . ':' . $ordinal, $chains, $unique);
            // The preorder sequence of ancestor chains fixes the tree.
            $structure .= $ancestry[$ordinal] . (self::hasText($element) ? 't' : '') . ',';
        }
        // A self-closing block (core/navigation-link) renders its className
        // on the front end, but its serialized form is a comment the
        // parser cannot match against.
        foreach ((new \DOMXPath($document))->query('//comment()') ?: array() as $comment) {
            if (1 !== preg_match('/^\s*wp:[a-z0-9\/-]+\s+(\{.*\})\s*\/\s*$/s', (string) $comment->nodeValue, $block)) continue;
            $attributes = json_decode($block[1], true);
            foreach (preg_split('/\s+/', is_array($attributes) && is_string($attributes['className'] ?? null) ? $attributes['className'] : '') ?: array() as $class) {
                if ('' !== $class) $dynamic[$class] = true;
            }
        }
        $classes = array_keys($dynamic);
        sort($classes, SORT_STRING);
        $structure .= "\0" . implode(' ', $classes);
        return array('elements' => $elements, 'ancestry' => $ancestry, 'structure' => $structure, 'dynamic' => $dynamic, 'unique' => $unique);
    }

    /**
     * Tag, id and class keys to the ordinals of the elements that carry them.
     *
     * @param list<\DOMElement> $elements
     * @return array<string, list<int>>
     */
    private function keysOf(array $elements): array
    {
        $keys = array();
        foreach ($elements as $ordinal => $element) {
            $names = array('t:' . strtolower($element->tagName));
            if ($element->hasAttribute('id')) $names[] = 'i:' . $element->getAttribute('id');
            foreach ($this->cache->classTokenList($element->hasAttribute('class') ? $element->getAttribute('class') : null) as $class) $names[] = 'c:' . $class;
            // A list per key: a set of every element of many documents
            // costs several times its ids. A repeated class lists one once.
            foreach (array_unique($names) as $key) $keys[$key][] = $ordinal;
        }
        return $keys;
    }

    /**
     * Record a scanned route, and whether it is the first of its structure,
     * which its group's queries are answered on.
     *
     * @param array<string, string> $structures
     */
    private function represent(string $owner, array $scan, array &$structures): bool
    {
        $this->owners[$owner] = true;
        $this->representatives[$owner] = $structures[$scan['structure']] ??= $owner;
        if ($owner !== $this->representatives[$owner]) return false;
        $this->ancestry[$owner] = $scan['ancestry'];
        if (array() !== $scan['dynamic']) $this->dynamicClasses[$owner] = $scan['dynamic'];
        return true;
    }

    /**
     * A representative route's elements by ordinal, keyed in the match
     * cache by route and ordinal. A composed route is moved in front of the
     * shared tail first.
     *
     * @return list<\DOMElement>
     */
    private function elementsOf(string $owner): array
    {
        if ($owner === $this->bound) return $this->boundElements;
        if (isset($this->routes[$owner])) {
            $this->composeTail($owner);
            $elements = array_merge(array($this->tail['html'], $this->tail['body']), $this->routes[$owner]['elements'], $this->tail['elements']);
        } else {
            $elements = $this->documents[$owner] ?? array();
        }
        // The index never mutates a route's document while it is bound, and
        // a key names the same content on every binding of its route.
        $this->cache->bindElementKeys($elements, 'route:' . $this->numbers[$owner] . ':');
        $this->bound = $owner;
        return $this->boundElements = $elements;
    }

    /**
     * The interned content of an element's ancestor chain: its tag name and
     * attributes, after its parent's chain. A namespaced element or attribute
     * may answer attribute reads it does not list, so it gets a unique chain,
     * and $seen records that one did.
     *
     * @param array<string, int> $chains
     */
    private static function ancestry(\DOMElement $element, ?int $parent, string $id, array &$chains, bool &$seen): int
    {
        $attributes = array();
        $unique = null !== $element->namespaceURI || ( $element->parentNode instanceof \DOMElement && null === $parent );
        foreach ($element->attributes ?? array() as $attribute) {
            if (null !== $attribute->namespaceURI || array_key_exists($attribute->nodeName, $attributes)) $unique = true;
            $attributes[$attribute->nodeName] = $attribute->value;
        }
        ksort($attributes, SORT_STRING);
        // An element's own tag and attributes are interned apart, so a chain
        // repeated on every route keys on two short ids, not its attributes.
        $key = $unique ? "\1" . $id : $parent . "\0" . ($chains['s' . serialize(array(strtolower($element->tagName), $attributes))] ??= count($chains));
        $seen = $seen || $unique;
        return $chains[$key] ??= count($chains);
    }

    /** Whether an element has a non-empty text child, which `:empty` reads. */
    private static function hasText(\DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMText && '' !== $child->textContent) return true;
        }
        return false;
    }

    /**
     * The elements of one route's document that a selector arm may style,
     * matched structurally in every interaction state, or null when the arm
     * cannot be evaluated — an unsupported selector or a missing document —
     * so cascade interaction cannot be disproved. A pseudo-element arm styles
     * `<id>::name` of each matched host element.
     *
     * @return array<int|string, true>|null
     */
    public function matchedElements(string $arm, string $owner): ?array
    {
        $owner = $this->representatives[$owner] ?? $owner;
        if ( ! array_key_exists($arm, $this->cascadeMatches) || ! array_key_exists($owner, $this->cascadeMatches[$arm]) ) {
            ++$this->resolutions;
            $this->cascadeMatches[$arm][$owner] = $this->computeMatchedElements($arm, $owner);
        }
        return $this->cascadeMatches[$arm][$owner];
    }

    /**
     * Selector arms evaluated against a document so far, and selector
     * matcher executions behind them: both grow with distinct arms and
     * distinct documents, never with routes that repeat a structure.
     *
     * @return array{resolutions: int, executions: int}
     */
    public function workCounts(): array
    {
        return array('resolutions' => $this->resolutions, 'executions' => $this->cache->matchExecutions);
    }

    /** @return array<int|string, true>|null */
    private function computeMatchedElements(string $arm, string $owner): ?array
    {
        if ( ! isset($this->owners[$owner]) ) {
            return null;
        }
        // An arm naming a class only a dynamic block renders cannot be
        // disproved from the serialized document.
        if ( isset($this->dynamicClasses[$owner]) && preg_match_all('/\.(-?[_a-zA-Z][\w-]*)/', $arm, $classes) ) {
            foreach ( $classes[1] as $class ) {
                if ( isset($this->dynamicClasses[$owner][$class]) ) return null;
            }
        }
        if ( ! array_key_exists($arm, $this->cascadeArms) ) {
            [$structural, $pseudo] = self::cascadeSubject($arm) ?? array('', null);
            $parsed = '' === $structural ? array('supported' => false) : CssSelectorMatcher::parse($structural);
            if ( ! $parsed['supported'] ) {
                // Without the pseudo-classes the matcher cannot evaluate, the
                // subject matches a superset, which can only keep more rules.
                [$structural, $pseudo] = self::cascadeSubject($arm, true) ?? array('', null);
                $parsed = '' === $structural ? array('supported' => false) : CssSelectorMatcher::parse($structural);
            }
            $this->cascadeArms[$arm] = array($parsed, $pseudo);
        }
        [$parsed, $pseudo] = $this->cascadeArms[$arm];
        if ( ! $parsed['supported'] ) {
            return null;
        }
        $candidates = $this->candidates($parsed, $owner);
        $matched = array();
        if ( array() === $candidates ) {
            return $matched;
        }
        $elements = $this->elementsOf($owner);
        foreach ( null === $candidates ? array_keys($elements) : array_keys($candidates) as $ordinal ) {
            if ( $this->cache->matches($elements[$ordinal], $arm, $parsed, true, $this->ancestry[$owner][$ordinal])['matches'] ) {
                $matched[ null === $pseudo ? $ordinal : $ordinal . $pseudo ] = true;
            }
        }
        return $matched;
    }

    /**
     * The structural subject of a cascade arm and the pseudo-element it
     * styles, or null when the arm cannot be reduced. State pseudo-classes
     * are dropped, so the subject matches in every state: a superset, which
     * can only keep more rules. A pseudo-element is its own cascade target,
     * so it competes only with rules for the same pseudo-element of a host.
     *
     * @return array{0: string, 1: ?string}|null
     */
    private static function cascadeSubject(string $arm, bool $anyPseudoClass = false): ?array
    {
        if ( str_contains($arm, '\\') ) {
            return array($arm, null);
        }
        $subject = '';
        $pseudo = null;
        $length = strlen($arm);
        for ( $i = 0; $i < $length; ) {
            $char = $arm[ $i ];
            if ( '"' === $char || "'" === $char || '[' === $char || '(' === $char ) {
                $end = CssSyntaxScanner::matchingClose($arm, $i);
                if ( null === $end ) return null;
                ++$end;
                if ( null !== $pseudo ) return null;
                $subject .= substr($arm, $i, $end - $i);
                $i = $end;
                continue;
            }
            if ( ':' !== $char ) {
                // Only state pseudo-classes may follow a pseudo-element.
                if ( null !== $pseudo ) return null;
                $subject .= $char;
                ++$i;
                continue;
            }
            $double = ':' === ( $arm[ $i + 1 ] ?? '' );
            if ( 1 !== preg_match('/\G:{1,2}(-?[A-Za-z][\w-]*)/', $arm, $name, 0, $i) ) return null;
            $end = $i + strlen($name[0]);
            $argument = null;
            if ( '(' === ( $arm[ $end ] ?? '' ) ) {
                $close = CssSyntaxScanner::matchingClose($arm, $end);
                if ( null === $close ) return null;
                ++$close;
                $argument = substr($arm, $end + 1, $close - $end - 2);
                $end = $close;
            }
            $lower = strtolower($name[1]);
            $element = $double || isset(self::LEGACY_PSEUDO_ELEMENTS[ $lower ]);
            if ( ! $element && ! $anyPseudoClass && ( null === $argument ? ! self::isStatePseudoClass($lower) : ( 'not' !== $lower || ! self::onlyStates($argument) ) ) ) {
                if ( null !== $pseudo ) return null;
                $subject .= substr($arm, $i, $end - $i);
                $i = $end;
                continue;
            }
            // A compound left empty by a dropped pseudo matches any element.
            if ( 1 === preg_match('/(?:^|[\s>+~])$/', $subject) && ( $element || $end >= $length || false !== strpos(" \t\n\r\f>+~", $arm[ $end ]) ) ) {
                $subject .= '*';
            }
            if ( $element ) {
                if ( null !== $pseudo ) return null;
                $pseudo = '::' . $lower . ( null === $argument ? '' : '(' . trim($argument) . ')' );
            }
            $i = $end;
        }
        return array(trim($subject), $pseudo);
    }

    /** Pseudo-classes that vary with user, form or media state, never structure. */
    private static function isStatePseudoClass(string $name): bool
    {
        return isset(self::STATE_PSEUDO_CLASSES[ $name ]) || 1 === preg_match('/^-(?:moz|webkit|ms|o)-/', $name);
    }

    /** Whether a :not() argument lists only state pseudo-classes. */
    private static function onlyStates(string $argument): bool
    {
        return 1 === preg_match('/^(?:\s*(?::[A-Za-z-]+\s*)+,?)+$/', $argument)
            && array() === array_filter(preg_split('/[\s,:]+/', $argument, -1, PREG_SPLIT_NO_EMPTY) ?: array(), static fn (string $name): bool => ! self::isStatePseudoClass(strtolower($name)));
    }

    private const LEGACY_PSEUDO_ELEMENTS = array( 'before' => true, 'after' => true, 'first-line' => true, 'first-letter' => true );

    private const STATE_PSEUDO_CLASSES = array(
        'hover' => true, 'focus' => true, 'focus-visible' => true, 'focus-within' => true, 'active' => true,
        'visited' => true, 'any-link' => true, 'link' => true, 'target' => true, 'target-within' => true,
        'disabled' => true, 'enabled' => true, 'checked' => true, 'indeterminate' => true, 'default' => true,
        'placeholder-shown' => true, 'autofill' => true, 'valid' => true, 'invalid' => true, 'user-valid' => true,
        'user-invalid' => true, 'required' => true, 'optional' => true, 'read-only' => true, 'read-write' => true,
        'in-range' => true, 'out-of-range' => true, 'blank' => true, 'open' => true, 'closed' => true,
        'popover-open' => true, 'modal' => true, 'fullscreen' => true, 'picture-in-picture' => true,
        'playing' => true, 'paused' => true, 'seeking' => true, 'buffering' => true, 'stalled' => true,
        'muted' => true, 'volume-locked' => true, 'current' => true, 'past' => true, 'future' => true,
    );

    /**
     * Compiled markup cannot disprove state WordPress restores at render time.
     * Use the same class vocabulary as RouteStateProjector's route binding,
     * including Core's current-menu/current_page classes and BE's current item.
     * Scan the whole arm, including functional pseudo-class arguments.
     */
    public static function dependsOnRouteState(string $arm): bool
    {
        // Capture device ancestors are restored at render time, including on
        // shared parts absent from an individual route's serialized content.
        // Their absence cannot prove a flattened projection inert elsewhere.
        if (preg_match('/\[\s*(?:aria-current|data-status|data-state|' . preg_quote(\Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . '|' . preg_quote(\Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence::DEVICE_DOCUMENT, '/') . ')\b/i', $arm)) return true;
        // Escapes cannot safely be interpreted by this lightweight proof.
        if (str_contains($arm, '\\')) return true;
        preg_match_all('/\.([A-Za-z0-9_-]+)/', $arm, $classes);
        foreach ($classes[1] as $class) {
            if (\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary::containsCurrentStateToken($class)) return true;
        }
        // Class attribute selectors may name the same mutable state tokens.
        return 1 === preg_match('/\[\s*class\b/i', $arm);
    }

    /** Missing documents and unsupported selectors are never evidence of inertness. */
    public function inertOutside(string $arm, array $outside): bool
    {
        if (self::dependsOnRouteState($arm)) return false;
        if (!isset($this->selectors[$arm])) {
            // Match the structural subject in every state, as the projector does.
            // Do not rewrite quoted attributes or functional negations: those
            // require reasoning about state alternatives, so retain their scope.
            $structural = $arm;
            if (false === strpbrk($arm, '\\"\'') && !str_contains($arm, ':not(')) {
                $structural = preg_replace('/:(?:hover|focus-visible|focus-within|focus|active|visited|any-link|link|disabled|enabled|target)(?![\w(-])/i', '', $arm) ?? $arm;
            }
            $parsed = CssSelectorMatcher::parse($structural);
            $this->selectors[$arm] = $parsed;
        }
        $parsed = $this->selectors[$arm];
        if (!$parsed['supported']) return false;
        foreach ($outside as $owner => $_) {
            if (!isset($this->owners[$owner])) return false;
            $owner = $this->representatives[$owner];
            if (!isset($this->hits[$arm][$owner])) {
                $hit = false;
                $candidates = $this->candidates($parsed, $owner);
                $elements = array() === $candidates ? array() : $this->elementsOf($owner);
                foreach (null === $candidates ? array_keys($elements) : array_keys($candidates) as $ordinal) {
                    $match = $this->cache->matches($elements[$ordinal], $arm, $parsed, true, $this->ancestry[$owner][$ordinal]);
                    if (!$match['supported'] || $match['matches']) { $hit = true; break; }
                }
                $this->hits[$arm][$owner] = $hit;
            }
            if ($this->hits[$arm][$owner]) return false;
        }
        return true;
    }

    /**
     * Possible subjects on one route by ordinal, or null when no key narrows the search.
     * Every preceding compound must match somewhere on the route, whether it
     * is connected by a descendant, child, adjacent or general sibling combinator.
     * An absent key proves no match; its presence does not prove a relationship.
     *
     * @return array<int,true>|null
     */
    private function candidates(array $parsed, string $owner): ?array
    {
        $compounds = $parsed['compounds'];
        $subject = array_pop($compounds);
        foreach ($compounds as $preceding) {
            if (array() === $this->compoundCandidates($preceding, $owner)) return array();
        }
        return $this->compoundCandidates($subject, $owner);
    }

    /**
     * Smallest necessary key set for a compound (a conservative superset).
     * Negations supply no positive keys. An any group can narrow the search
     * only when every alternative's subject is keyed; otherwise it is unbounded.
     *
     * @return array<int,true>|null
     */
    private function compoundCandidates(array $compound, string $owner): ?array
    {
        // A key option stays a key until it is picked: a composed route's
        // list is its own ordinals, then the shared tail's after them.
        $options = array();
        foreach ($compound['classes'] as $class) $options[] = 'c:' . $class;
        // An id can also match an editor anchor carrier. Union, never intersect.
        foreach ($compound['ids'] as $id) {
            $options[] = array_keys(array_fill_keys($this->keyed($owner, 'i:' . $id), true)
                + array_fill_keys($this->keyed($owner, 'c:' . \Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker::editorAnchorClass($id)), true));
        }
        if (null !== $compound['type']) $options[] = 't:' . strtolower($compound['type']);
        foreach ($compound['any'] ?? array() as $group) {
            $union = array();
            foreach ($group['alternatives'] as $alternative) {
                $subject = $this->compoundCandidates($alternative['compounds'][count($alternative['compounds']) - 1], $owner);
                if (null === $subject) continue 2;
                $union += $subject;
            }
            $options[] = array_keys($union);
        }
        $best = null;
        $least = 0;
        foreach ($options as $option) {
            $size = is_string($option) ? count($this->keys[$owner][$option] ?? array()) + (isset($this->routes[$owner]) ? count($this->tail['keys'][$option] ?? array()) : 0) : count($option);
            if (null === $best || $size < $least) [$best, $least] = array($option, $size);
            if (0 === $least) break;
        }
        return null === $best ? null : array_fill_keys(is_string($best) ? $this->keyed($owner, $best) : $best, true);
    }

    /**
     * A route's element ordinals under one tag, id or class key, ascending.
     *
     * @return list<int>
     */
    private function keyed(string $owner, string $key): array
    {
        $ordinals = $this->keys[$owner][$key] ?? array();
        if (!isset($this->routes[$owner], $this->tail['keys'][$key])) return $ordinals;
        $offset = 2 + count($this->routes[$owner]['elements']);
        foreach ($this->tail['keys'][$key] as $ordinal) $ordinals[] = $offset + $ordinal;
        return $ordinals;
    }
}
