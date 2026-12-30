# Compile captured author selectors to engine classes; restate specificity with repeated classes

**Status: Implemented as described below.** Stage A part 2 of [#8103](https://github.com/Automattic/blocks-engine/issues/8103), [#8159](https://github.com/Automattic/blocks-engine/issues/8159). Builds on the evidence binding in [ADR 0006](0006-box-tree-evidence-for-wrapper-folding.md). Stage B ([#8225](https://github.com/Automattic/blocks-engine/issues/8225)) uses the compiled classes in wrapper decisions; see the last section.

## Context

A box-tree sidecar may carry a `blocks-engine/rule-matches/v1` table (data-liberation-agent#2530). For every top-level author rule it lists the elements the capture browser matched for each selector at each viewport. Author selectors in imported pages depend on source structure: wrappers, sibling order and `:nth-child` positions that block markup does not keep. The table lets the engine replace a selector the capture vouches for with one class on exactly the matched elements. That class keeps working when the structure around those elements changes.

The rule must still win and lose against every other rule exactly as before. Other rules include author rules the table does not cover, engine rules and theme rules. So the compiled selector needs the authored selector's specificity, in the same unlayered cascade and source position.

## Decision

`HtmlToBlocks\Style\RuleMatchSelectorCompilation` runs when `HtmlCompilation` composes author CSS, after nested rules are flattened. It rewrites `<style>` contents and the `static_css`, `stylesheet_payloads` and `author_stylesheet_assets` options in place. `HtmlCompilation` adds each class to its matched elements by capture node id, while `BoxTreeWrapperEvidence` binds the source document. Without a table, the inputs are returned unchanged and the output is byte-identical.

**Class.** `be-m-` plus the first 10 hex characters of the SHA-256 of the canonical matched selector. The name is lengthened if it collides. Rules that repeat a selector share one class, and pseudo-element rules share the class of their originating selector. The class goes on the union of the selector's matches across viewports.

**Specificity encoding.** With the authored selector's specificity as `(a, b, c)` from `CssSelectorMatcher::specificityCounts()`, after the subject state and pseudo-element the table stripped:

- `b ≥ 1`: the class repeated `b` times (`.k.k` for `(0,2,0)`).
- `b = 0`: `:where(.k)`, which adds no weight.
- each id: `:not(#k)`. It never fails to match because the id `k` is never minted, and it adds `(1,0,0)`.
- each type: `:not(k)`. It always matches because `k` is never an element name, and it adds `(0,0,1)`.
- then the stripped `:state` and `::pseudo-element` are appended again, so `:hover` adds its own `(0,1,0)` as it did before.

For example, `#x .a p` becomes `.k:not(#k):not(k)`, and `main p + p` becomes `:where(.k):not(k):not(k):not(k)`. Declarations, at-rule nesting, source order and `@keyframes` are left alone. A selector list keeps any arm it cannot compile as authored text.

**Alternatives rejected.** Cascade layers would put compiled rules beneath every unlayered rule, which changes who wins. Keeping only a single class would lose to any engine or author rule with more weight. Inline styles cannot express states, pseudo-elements or `@media`. The repeated-class and `:not()` shims match the engine's existing specificity projection (`CssSpecificityProjection`, the `be-c-`/`be-t-` markers).

## Refusal

When the table cannot vouch for a selector, it keeps its authored text:

- it is not a top-level rule (a nested rule's text names elements only under its parent);
- it sits under an at-rule other than `@media`, `@supports`, `@layer` or `@container`;
- it has an `unmatched_reason`, or its sheet is `unreadable`;
- rules listing it disagree on what it matched;
- it matched no element, or matched an element that is not a uniquely identified `<body>` descendant;
- an element it matched at one viewport is observed unmatched at another;
- an element the table cannot name also matches it;
- the matched selector depends on state beyond document structure, such as ancestor `:hover` or `:target`;
- it depends on a class or attribute that the page's inline scripts or shipped runtime scripts write. Scripts are read by `RuntimeWrittenTokens`, and a write whose argument is not a literal counts as a write of every class or attribute.
- it depends on a class or attribute the capture's replay state says changes after load ([#8207](https://github.com/Automattic/blocks-engine/issues/8207)): the class tokens that differ between an element's viewport-entrance poses, any other attribute a pose writes, and the runtime state classes a script added. A compiled class would bake the captured pose in, so an entrance trigger such as `.reveal.is-visible` would never play.

Scripts that never reach the artifact cannot run in the imported page, so they cannot toggle its classes.

An element whose block lowering carries the class on a different box ([#8207](https://github.com/Automattic/blocks-engine/issues/8207)) never receives the class: an `<img>`, `<svg>` or `<picture>` (the image block's figure), a `<button>` (the button block's wrapper), a `<summary>` (a span inside the details block's own summary), or a RichText format tag (`strong`, `b`, `em`, `i`, `small`, `sub`, `sup`), whose class RichText strips onto a carrier inside the kept tag. On those, the class would style the wrong box, and a relative value such as `bolder` or `0.875em` would compound. A selector that matched such an element keeps its authored text, which still matches the element itself. If it also matched other elements and otherwise qualifies, the compiled selector is added beside the authored text (`.mx-auto,.be-m-…`), and those elements still receive the class. An element's classes therefore never depend on what else its route contains. Navigation repeated on every route lowers identically and stays in the shared chrome, even when a utility class it uses also lands on one route's images.

## Consequences

Compiled rules keep matching after structural rewrites, so a later stage can take more folds without having to prove each author selector still matches. This stage itself takes no new folds. Each matched element gains one class per compiled selector. On the captured fixture, the shipped CSS went from 10,369 bytes to 10,271 and the serialized blocks from 9,956 bytes to 10,056. `tests/contract/rule-match-selector-compilation-browser.mjs` (`composer test:rule-match-selector-compilation-browser`) checks that the compiled page has identical computed styles on every element, every `::before`/`::after` box and every hover target at each captured viewport.

## Stage B: wrapper folds under compiled rules

[#8225](https://github.com/Automattic/blocks-engine/issues/8225) takes those folds. `RuleMatchSelectorCompilation::isCompiledSelector()` recognizes an arm this compilation wrote: the engine class repeated or under `:where()`, its `:not()` weight shims, and the re-appended state and pseudo-element. A wrapper read by no other selector folds on box-tree geometry and paint evidence alone (ADR 0006, step 4). The selector-survival checks and the document-edge ID guard are skipped. The wrapper's compiled classes, ID and motion move to the child, which the compiled rules then match as they matched the wrapper. Selectors that keep their authored text keep today's checks for every wrapper they can read. On the `repro-8103` corpus (agency, bizcasual, bolt-lumen), single-child groups went from 134 to 129, with every visual cell passing and no route making more requests. `tests/contract/restated-wrapper-fold-compiled-rules.php` pins both sides: a wrapper whose rules are all compiled folds, and one that an authored rule reads does not.
