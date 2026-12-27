# Verified editable collection filters

The collection filter companion consumes a capture producer's bounded
`typed-search` evidence. It is a local collection predicate, with independently
observed category membership, rather than a site-wide WordPress search.

Captured interaction HTML is normalized before projection: absolute `href`,
`action`, and `src` URLs matching the page's `sourceUrl` origin (scheme, host,
and port) become root-relative capture paths. When the capture receipt lists the
captured pages, a link to a page it leaves out keeps its source URL. Collections,
choice groups, selectable sets, and other captured-state consumers share this
normalization; cross-origin URLs and query/fragment suffixes are unchanged. The
sidecar itself is not rewritten.

## Projection and authoring

- The captured interaction report and route receipt must use their canonical v1
  schemas. A filter must have captured status, verified replay and restoration,
  the `normalized-text-includes` predicate, and blocked data-request evidence.
- The projector matches the portable field, target, category, item and empty-state
  annotations in the already localized HTML. It checks canonical item keys and
  memberships against evidence before promoting their shared authoring scope.
- Matching selectable-set snapshots are superseded by the canonical collection;
  category activation never inserts additional copies of item content.
- Search controls and category labels use a generated companion block. Collection
  content and the source no-match copy remain ordinary editable inner blocks.
  Native accordion collections keep one `core/accordion` with native answer
  paragraphs. Ordinary native group/card collections use the same filter runtime.
- Source disclosure controls, including observed SVG state annotations, pass
  unchanged into the normal accordion converter.

## Runtime

The companion declares its script module through the WordPress Interactivity API.
Input and category events are scoped to the owning collection. The runtime reads
the current native item's complete text tree, including closed answers, normalizes
whitespace, and composes case-insensitive inclusion with captured category
membership. Owner-edited answers therefore become searchable after save/reopen
without a separately maintained search index.

Category paint comes from separately observed active/inactive attributes; labels
remain owner-editable. The observed empty-state content stays in its original
inside/after placement and is shown only when no item matches.

### Choice text colour

A choice owns its text colour per state in `active.style.color` and
`inactive.style.color`, edited as "Selected text" (or "Expanded text") and "Text"
in the block's Color panel. An imported colour is saved as
`var(--blocks-engine-state-color, var(--blocks-engine-resting-color, <literal>))`.
Each author rule that colours the choice also sets these properties
(`StateColorOwnership`), so the author's cascade still decides the paint until an
owner edits it. An edit saves `var(--blocks-engine-state-color, <picked>)`: it
replaces the resting colour at every width, and authored hover and focus colours
still apply. Clearing it returns the state to the author's rules. A choice whose
resting colour is inherited, `currentcolor` or `!important`, or whose interaction
colour is a CSS-wide keyword, keeps its author rules and imports with an empty control.

## Finite bootstrap

`finiteBootstrap.schema` must be `blocks-engine-capture/finite-bootstrap/v1`. That
record is admitted only when restoration, replay, observed-response replay,
intercepted verification, declared count, complete text-only coverage, observed
answers, universal-query order, and ordered global/category probes all recompute.
Category mode shows the selected category. A nonempty query searches the whole
universe and hides the category strip, not the input, status, or results.
Optional `finiteBootstrap.status` uses `blocks-engine-capture/collection-status/v1`.
Absent status is valid and adds no label. A present record is projected only
when every node has source HTML, `{count}` or `{query}` tokens, matching binds,
`before-items` or `after-items`, and `hidesAtZero: true`. The runtime writes
`textContent` from the editable `data-blocks-engine-capture-status-template` attribute. An empty
query hides those labels. At zero they stay hidden. When the source empty
state contains that count template rendered at zero with the same tag, role,
live attributes, and class, that node remains the collection status and the
empty container owns its visibility. Invalid present status is not claimed,
and the capture helper stays while those labels are not projected. This does
not measure visual parity.
`categoriesAgree: false` moves the same nodes into `order.categoryKeys`; it does
not clone them. Missing `finiteBootstrap` still requires the blocked
category-and-query Ward checks, including initial-category membership.

## Bounds and unsupported mappings

Projection is bounded to 128 report pages, 100 items, 32 categories, and 512 KiB
of evidence per filter. Unknown predicates, unverified restoration, mismatched
portable annotations, and incomplete evidence are not promoted.

Native mapping currently supports direct group/card items and the core accordion
family. A conversion that changes canonical item cardinality records
`html_collection_item_mapping_unproven` rather than silently claiming a proven
working filter. The runtime also checks cardinality before changing visibility.

## Verification

`php tests/unit/collection-filter-block.php` verifies canonical native authoring,
duplicate headings with distinct answers, ordinary card collections, declaration
transport, and rejection of unsupported evidence. The companion browser fixture
runs actual DOM filtering for answer-only terms, uppercase queries, category/query
composition, external no-match content, and edited answers:

```sh
php tests/unit/collection-filter-block.php
node tests/unit/collection-filter-browser.mjs
php tests/unit/collection-filter-choice-color.php
node tests/unit/collection-filter-choice-color-browser.mjs
```

The browser fixture resolves `playwright`, or accepts `PLAYWRIGHT_MODULE` for an
installed browser harness. Fresh-import acceptance additionally requires real
editor paragraph/image save-and-reopen and source/capture/WordPress behavior
comparisons at 390, 768 and 1440 pixels.
