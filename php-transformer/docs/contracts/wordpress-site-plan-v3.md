# WordPress Site Plan v3

`blocks-engine/wordpress-site-plan/v3` is the destination-independent block-theme materialization contract emitted at `TransformerResult.source_reports.wordpress_site_plan` for artifact compilation. The public API is `WordPressSitePlan::fromResult()`, `WordPressSitePlan::assertValid()`, and `WordPressSitePlanResolver::resolve()`. A consumer combines the resolved plan with its own materialization receipt. Destination IDs, paths outside declared writes, and product report formats remain consumer-owned.

## Canonical plan

- `pages`, `templates`, and `template_parts` carry final `canonical_block_markup`; `routes` and `operations` declare the desired site structure and materialization order.
- `writes` declares theme files and asset payloads under unique, normalized relative paths. `reference_tokens` binds asset references in canonical markup and stylesheets to declared assets. Resolution uses explicit destinations rather than rediscovering assets in the source.
- `plan_identity` identifies canonical plan content; per-unit `reconciliation_identity` identifies stable source/target pairs independently of their mutable content. `diagnostics`, `quality`, and `reporting` describe the compiler outcome without dictating consumer policy.

The v3 schema adds asset consumer and destination declarations and attachment resolution (see [Asset consumers and destinations](#asset-consumers-and-destinations)). The current validator requires v3; [v2](archive/wordpress-site-plan-v2.md) and [v1](archive/wordpress-site-plan-v1.md) are historical references, not alternative inputs to the current resolver.

## Omitted Pages

A `template_part_binding_mismatch` is an `error` diagnostic in both the compile result and the plan. Each finding records `template_slug`, `part_slug`, `area`, `reference_count`, `allowed_reference_count`, and `expected` (whether placement calls for the part in that template). It degrades quality to `success_with_warnings` unless another failure already blocks the import. The template and its write stay as compiled. A `template_part_undeclared_reference` is also an `error` that degrades quality without invalidating the plan. It records the document kind (`unit`), `document_slug`, `source_path` (when available), `part_slug`, and `area` once per missing slug and area in each document. Markup and writes are unchanged. Duplicate template part slugs, duplicate targets, and unsafe write paths still invalidate the plan.

A non-entrypoint page that cannot be compiled is omitted rather than failing the plan. Each one is a `page_compile_omitted` warning in the plan's `diagnostics` (unit `page`, with `source_path`, `reason_code` and `message`); the page is absent from `pages` and `routes`, and links to it are reported as unresolved navigation links. See [omitted-page-receipt](omitted-page-receipt.md).

## Degraded Units

A problem confined to one asset or binding degrades that unit and records a warning in the plan's `diagnostics`; it does not fail the plan. The strict validator still rejects a plan that carries the condition.

- `wordpress_site_plan_colliding_asset_target` (unit `asset`): two assets resolved to one theme target. Identical bytes are written once (`reason_code` `identical_content`); the later occurrence is kept so its cascade position wins. Different bytes give the later asset a deterministic numbered target such as `name-2.css`, with a token and reconciliation identity derived from it (`reason_code` `colliding_asset_target`). The row names `source_path`, `colliding_source_path`, `target_path` and `resolved_target_path`.
- `runtime_entity_binding_unanchored` (unit `binding`): a runtime entity binding names a block the page does not emit (`anchor_not_emitted`) or a page the plan does not emit (`document_not_emitted`). The binding is dropped and the block stays static; the entity keeps its other bindings. An anchor that is emitted but cannot be told apart from an identical block still fails closed.

Rows with identical fields are reported once with an `omitted_count`. A plan that carries any of these findings has `quality.status` `success_with_warnings`, the same rule `WordPressSitePlan::withFindings()` applies to findings measured after the plan is built. The `document_head_*_dropped` findings follow the same rule: WordPress renders the document head (core owns charset and viewport, platform fields own route SEO and the site icon, and the theme enqueues stylesheets and executable scripts), so every other source head item is a `document_head_element_dropped` finding with reason `unrendered`.

## Document Metadata

Every page and template part has `document_metadata`. It is normalized compiler output, not source HTML:

```php
array(
    'source_context' => array('source_path' => 'nested/about.html', 'kind' => 'html'),
    'title' => 'About',
    'title_declaration' => array('order' => 0, 'placement' => 'head'),
    'meta' => array(),
    'links' => array(),
    'scripts' => array(),
)
```

`meta`, `links`, and `scripts` are ordered source rows. Their zero-based `order` equals their array index. `placement` is `head` or `body`; `title_declaration` always has `order: 0` and `placement: head`. `source_context` identifies the compiler document that supplied the declarations.

### Native post field handoff

A post's `metadata.excerpt`, when declared, is the complete authored excerpt
string. Consumers persist it as `post_excerpt`, independently of
`canonical_block_markup` / `post_content`, including an explicitly empty value.
They apply normal WordPress slashing at insertion and preserve the entire value.
Compact listing slots use native `core/post-excerpt` only when their description
is proven against that post's source declaration; full-content listings retain
`core/post-content`. The block's length is derived from the complete source
descriptions, rather than applying the default crop to authored excerpts.

`metadata.featured_image`, when declared, hands a compact listing card's image
to the post it summarizes: `asset_token` names the plan asset, `alt` is the
source alt text, and `target_path` is that asset's declared theme write.
Consumers attach that file and set it as the post thumbnail. The card's image
slot is then a native `core/post-featured-image` carrying the source width,
height, scale and class, so each post renders its own image.

Lead images of one post design that differ only in width, each shown at its
file's own pixel width, share one slot that states no width or height. It is
marked `blocks-engine-intrinsic-featured-image`, and the theme shows each post's
image at its attachment's width, within the author's rules. The proof is
`design_usage.intrinsic_images`: the files a document's `<img width>` shows at
their own width, or, for a remote image, the size WordPress puts in its file
name (`photo-800x392.jpg`). Any other lead image keeps its explicit size, and so
do all of them unless most of the design's lead images are proven.

A single image whose source is an absolute `http(s)` URL, such as media a
capture deferred, is handed off in a second form:
`{ "source_url": "<exact URL>", "alt": "..." }`, without `asset_token` or
`target_path`. The plan writes no file for it, and the image is no longer in the
post's content: the consumer must import that URL as the post thumbnail or
render the image itself. A post's lead image ahead of its article body uses the
same two forms, so posts with captured and remote lead images share a template.
Relative and `data:` URLs, and slots with more than one image, are not handed off.

An article that opens with its own photo as a Group background hands that image
off the same way, when the article is factored in place and some peer article
does not carry the image. The template's Group keeps its native background
settings, names no image, and is marked
`metadata.blocksEngineFeaturedBackground`; the theme reads the viewed post's
featured image into it on render. A post without a featured image shows none.

`metadata.post_meta` is an optional map of nonempty string keys to string values.
Consumers pass the map through native `meta_input` with the same WordPress
slashing contract. Linked listing metadata uses these post-owned fields through
native `core/post-meta` block bindings. The generated theme bootstrap registers
the string fields with REST visibility, so the frontend and Gutenberg read the
same post-owned value instead of repeating the first card's metadata.

## Page Routes

Each page has `route.path`, `route.parent_path`, and `route.slug`. The route is derived
from the normalized source path: root `index.*` is `/`, `nested/index.*` is `/nested`,
and `nested/about.*` is `/nested/about`. `operations` first provides topologically
ordered `create_page` rows, including parent source references and reconciliation
identities, then the `site_reading` front-page operation. Missing directory parents are
declared synthetic pages, so materializers create the same hierarchy without inferring
or manually reparenting pages. A physical directory index replaces the corresponding
synthetic parent; route collisions fail closed. A safe lowercase `metadata.route_path`
is preserved when the source contract declares an explicit canonical route.
Each source path segment is decoded once before slugification. Public routes and
`create_page` slugs keep WordPress's lowercase UTF-8 percent octets for characters
that do not fold to ASCII. Literal UTF-8 and percent-encoded spellings of a captured
URL resolve to the same public route. This does not allow escaped ASCII delimiters
in a canonical route: encoded path separators, dot segments, and NUL still fail
closed during source path decoding. Internal template identities remain ASCII;
when needed, an emitted ASCII template override is explicitly assigned to its page.
The canonical route map is computed before page, link, metadata, operation, resolver,
report, and script-scope projection. It rewrites relative and root-relative document
links while preserving query and fragment suffixes; declared asset references continue
to use asset tokens rather than page routes.

## Content Decisions

Each page row may add `content_decision` with schema
`blocks-engine/content-decision/v1`. Its `state` is `declared`, `inferred`, or
`defaulted`; `provenance` identifies an explicit declaration; and bounded
`evidence` records normalized source signals. `post_type` remains the
consumer-facing materialization intent. Explicit frontmatter `page` and `post`
values are declared decisions. Next, the body classes WordPress prints on a singular
view decide: `page` with `page-id-<digits>` is a page (`body-class:page-id` evidence)
and `single-post` with `postid-<digits>` is a post (`body-class:postid`). Both tokens
of a pair are required, and the entry document stays a page. A page identified this way
keeps the publication date its metadata states, but is no evidence of a listing or a
dated permalink structure. Otherwise article semantics, publication dates,
and dated `/{YYYY}/{MM}/` routes infer `post`; unresolved documents default to
`page`. Publication timestamps are RFC3339 UTC strings in
`publication_timestamp` and evidence rows. Evidence accepts only complete
`YYYY-MM-DD` dates or ISO datetimes with an explicit `Z` or numeric offset, so
projection never depends on the runtime clock or timezone. A structured timestamp,
declared `published` dates included, that two or more posts share to the second does
not date a post whose own byline names a different day: that post's `html:visible-date`
row comes first and supplies its `publication_timestamp`.

Routes remain canonical source-document and link-reference paths. Page routes
form page hierarchy and may receive synthetic parents. Post routes never create
or inherit page parents: `parent_source_path` is empty, and a WordPress
materializer applies its configured post permalink policy. This preserves the
source route for deterministic references without claiming it is a post
permalink. Captured native archive documents also participate in link resolution,
without becoming page routes: capture-file references become the retained archive
path, and the generated block-render filter resolves that identity with WordPress's
date, term, or author link functions. Neither resolution nor archive identity uses
`REQUEST_URI`. Uncaptured absolute source destinations remain unchanged.

## Date Archives

The additive `date_archives` list declares native date queries at captured source
routes. Producers emit an empty list when none are proven; consumers of older
plans may treat an absent list as empty.

```js
date_archives: [{
  archive: {
    source_path: 'posts/archives/2026/10/index.html',
    source_route: '/posts/archives/2026/10',
    query: { year: 2026, monthnum: 10 }, // optional day: 16
    presentation_markup: '...' // optional captured block markup
  }
}]
```

The query uses integer WordPress date query variables matching the route suffix.
Year archives omit `monthnum` and `day`; month archives omit `day`. Sources must
be captured documents absent from materialized pages, and source paths and
routes are unique. Consumers serve the source route using WordPress's native
date query; no post membership is declared. The plan retains captured
presentation using the taxonomy archive projection, including its static-card
fallback when a live loop cannot reproduce the capture. Unless `date.html` is
explicitly declared, the plan writes a template per capture (for example,
`templates/date-2026-10.html`). The generated theme selects it in WordPress's
date template hierarchy using the native date query, preferring the requested
source route when several captures share the same date. Live loops inherit that
query, including pagination. Dates without a matching capture use the native
fallback hierarchy.
Date-only month/day routes with at least one dated card linking to another route
are native archives, as are documents with the existing `archive date` body
classes. A lone article without an outward dated card remains content.

## Author Archives

The additive, required `author_entities` list contains at most 256 proven authors:

```js
author_entities: [{
  kind: 'author',
  slug: 'adam', // nicename: ^[a-z0-9][a-z0-9-]{0,49}$
  name: 'Adam Zieliński',
  membership_source_paths: ['stories/first.html', 'stories/second.html'],
  archive: {
    source_path: 'author/adam/index.html',
    source_route: '/author/adam',
    presentation_markup: '<!-- wp:query ... -->...',
    query: { post_type: 'post', author: 'adam' }
  },
  evidence: { membership: true, name: true, archive: true }
}]
```

The slug equals the archive route leaf. The name is the exact archive heading
name (a single named element beside prefix text, such as
`Author: <span>Adam Zieliński</span>`, names the author). At least one canonical
post listed by the archive must link back with that exact name. Membership
contains posts only, is unique and sorted, and is bounded to 10,000 source paths.
Link resolution, source-file aliases, same-origin restrictions and heading
extraction are shared with taxonomy proof. Matching numbered archive captures
can contribute reciprocal members; pagination captures remain suppressed views.

A post's own byline proves its author without an archive, and such an entity has
no `archive`. The byline names the author through a `rel="author"` link, or, when
unlinked, prints the name that the article's JSON-LD `author` or the page's
`<meta name="author">` gives. An unlinked byline is the first one after the post
title and holds only a short label, the name, separators and the post's own date.
It becomes an unlinked `core/post-author-name` with the source's text styling;
its label and separators stay. A name the page metadata does not confirm, or one
that derives no nicename, stays literal.

Duplicate slug claims produce `wordpress_site_plan_author_archive_ambiguous_slug`;
a post claimed by multiple proven authors produces
`wordpress_site_plan_author_membership_ambiguous`. Conflicting authors are
withheld entirely, without guessing either identity or membership. Unproven
archives remain ordinary documents with
`wordpress_site_plan_author_archive_unproven`. A presentation that cannot become
a native inherited query keeps the author and membership, omits
`archive.presentation_markup`, and emits the info diagnostic
`wordpress_site_plan_author_archive_presentation_template_hierarchy` with the
source path and route. No per-author template is emitted; WordPress's template
hierarchy serves the archive.

Proven archives follow the category presentation path into native WordPress
`author` fallback template and `author-<slug>` source-specific templates, retaining
source-owned shell and head resources. As with category entities, the canonical
archive document remains source evidence in the plan, but its source path and
pagination sources are absent from `pages`, `routes`, and page operations. Consumers create users
with the nicename and display name and assign each member post to that user.
Core's author rewrite owns `/author/<slug>/` and pagination; no custom author
rewrite is registered. New posts then appear through the inherited native query.

## Taxonomy Archives

The additive `taxonomy_entities` list contains only proven native term/archive
relationships. The producer recognizes a captured category document only when
its canonical route has category-archive form, its visible heading names a
bounded slug on that route, it links to at least one canonical source document
classified as a post, and those article documents link back to that exact route
with the same visible term name. Thus the route is one evidence source, not a
guessing rule. Uncorroborated collection candidates remain ordinary documents
and produce `wordpress_site_plan_taxonomy_archive_unproven` when they list
posts. Route or slug spellings outside the canonical term vocabulary produce
`wordpress_site_plan_taxonomy_archive_unsupported_spelling`, and two
corroborated archives claiming one term slug produce
`wordpress_site_plan_taxonomy_archive_ambiguous_term`; neither constructs an
entity that could fail the whole plan. Link evidence counts only when it is
root-relative or absolute on the declared source origin, so an unrelated
external link can never corroborate local term membership.

A menu of terms on a post is not a return link. A slot is a menu when it prints
the same two or more archives of one taxonomy on every post that has it, and
at least two of those posts also print terms of that taxonomy in a slot that
varies from post to post. A repeated lone link to an archive such a menu names
is part of that menu. Without such a slot the repeated links remain proof. An
archive that a menu names, but no post is filed under, is an empty term.

WordPress body classes are a second identity proof. A `/category/` or `/tag/`
document whose body carries `archive`, the taxonomy, and `<taxonomy>-<class>`
is that term's archive, where `<class>` is the slug through
`sanitize_html_class()`, or the numeric term id when no class character of the
slug survives (a slug written wholly in a non-Latin script). Identity alone
proves the term, its name and its numbered captures, never members. Members of
an identity-proven archive are its reciprocal members plus the posts its own
listing enumerates across the archive and the numbered captures that carry
the same identity, because WordPress single posts often print only their
primary term. A listing link counts only in a structural slot (element path
by tag and authored non-numeric id) that lists no posts on any single post, so
menus, sidebars, recent and related posts never grant membership; across two
or more views, a post its slot repeats on every view is a widget and does not
count. When the proven members cannot fill a captured numbered page at the
first page's entry count, the warning
`wordpress_site_plan_taxonomy_archive_pagination_shortfall` names those pages,
which WordPress will not serve.

A `post_tag` whose archive was not captured is proven by posts' own
`rel="tag"` links to a same-origin `/tag/<slug>` route. The slug comes from the
link and the name from its text. The entity has no `archive`, its `evidence` is
`{ membership: true, name: true }`, and its `provenance` is `link:rel-tag`
(`metadata:content_index` when a content record declares the term). The link
must sit in the article that holds the post's title, outside `aside`, `nav`
and any card titled by a link to another post. Without an article element, a
slot that lists posts and a link every post repeats are chrome. Captured
archives and declared terms take precedence. Two names for one slug report
`wordpress_site_plan_taxonomy_declared_term_ambiguous`.

A plan carries at most 10,000 taxonomy terms. Above that it keeps terms with a
captured archive first, then the terms with the most posts, with ties in
taxonomy and slug order; a hierarchical category is kept only with its
ancestors. The warning `wordpress_site_plan_taxonomy_terms_exceed_bound` counts
the omitted terms. A content record declares at most 256 terms per post.

Hierarchical routes (`/category/parent/child`, at any depth) use the leaf as
`slug` and carry an optional `parent` string naming the immediate parent's slug
in the same taxonomy. Top-level entities omit `parent`. The parent must itself
have a proven archive at the immediate ancestor route; otherwise the child
stays unproven with `wordpress_site_plan_taxonomy_archive_unproven_parent`
naming the missing parent route. Presentation failure does not invalidate a
proven parent or its descendants. Leaf slugs are unique across the taxonomy, not just
within one parent. Child membership and numbered captures use the same proof
as top-level archives. Validation rejects absent, self-referential, malformed,
or route-detached parents, independently of entity order.

The original two-member threshold (introduced in `0535c3e5`) had no documented
single-member false-positive case. Reciprocal matching-label links, canonical
post classification, and same-origin checks remain mandatory. Single-card
query conversion is allowed only for proven taxonomy archives; ordinary
listing inference still requires multiple cards.

SSI's current `materialize_taxonomy_entities()` does not read `parent`: it
inserts terms with only `slug`. To persist this hierarchy, SSI must resolve the
optional parent slug to a term ID in the same taxonomy (parents first, or in a
second pass), pass that ID as WordPress's `parent` argument on insertion, and
reconcile existing terms' parent IDs with ownership/conflict protection,
rollback, and receipts. Missing `parent` means a root term. The plan field is a
slug, not a WordPress database ID.

Each emitted `taxonomy_term` records its bounded canonical post source paths,
the archive source identity and route, optional captured presentation markup, and native
query scope (`post_type`, taxonomy, and term). A consumer materializes the term
and memberships and uses the archive document as presentation evidence, not as
a frozen page owner. WordPress owns routes through the page hierarchy and
permalink structure. The plan retains `route.path` and `archive.source_route`
so the importer's Redirection materializer can redirect differing source URLs
at import time, including archive URLs. The generated theme registers no route
resolver, permalink filter, or rewrite rules. Future posts belong to
WordPress's native archive query.

When multiple converted tag archives have the same presentation after resolving
captured term and listing data, the largest equivalent group shares `tag.html`.
Archives can share only if they also have equivalent provider entities at the
same block occurrences. One binding per shared occurrence targets the template's
actual `source_path`, and the kept entity records the source fallback identities
it replaces. Archives with incompatible bindings retain their own templates.
An archive that prints no term label can share too. If no two archives are
identical but some share a design, one of the largest such set becomes `tag.html`
as its only listed member. The comparison first ignores per-document engine
marker seeds and site header and footer contents. If that finds no match, it
also ignores sampled device attributes and geometry carriers within the listing
card, treats equivalent font preset spellings in the card as equal, and lets
plain images with the same complete `srcset` differ in which candidate is saved
as `src`. The representative has the set's most common header and footer, then
the template parts most templates render. The comparison does not strip the
representative's card attributes, including its fallback excerpt length. It
keeps its own stylesheet context, and the other archives keep their templates.

Folded archives record `archive.shared_template: 'tag'` instead of duplicating
`presentation_markup`. The template lists its captured members and their page
sizes in `shared_tag_archives`; those member paths are not binding targets.
WordPress resolves other tags through the same template, with its default
archive page size. If the shared design uses separate inherited Query Loops
for different device layouts, the template keeps each loop and its wrappers.
Distinct designs retain their own template; explicitly declared `tag.html`
surfaces are never replaced.

If presentation cannot become an inherited Query Loop, the term keeps its name,
parent, membership, and pagination ownership but omits `presentation_markup` and
its per-term template. The info diagnostic
`wordpress_site_plan_taxonomy_archive_presentation_template_hierarchy` records
the source path and route; WordPress's template hierarchy serves the archive.
A declared term archive marked `generated` (`declared_content.term_archive.generated`)
is a stand-in listing the exporter wrote for a term the source never rendered:
it proves the term and its route the same way, but always omits
`presentation_markup` and its per-term template.
A declared record names a post's tags in `terms` and its categories in `categories`;
a `term_archive` lists a tag unless its `taxonomy` is `category`. The numbered
captures below a declared archive's route belong to it.
Neither projected nor fallback archive sources materialize as plan pages, and
page ancestry skips archive sources so every nonempty `parent_source_path`
names a materialized page.

An HTML detail document with exactly one valid schema.org `Event` JSON-LD claim
can add a provider-neutral `entity_collection:events` declaration with
`generic/events/v1` entities. Each entity retains `source_path`, its canonical
`source_route`, name, ISO `start_date` and `end_date` with explicit offsets,
optional description, venue name/address, and HTTP(S) or portable root-relative
image where observed. The existing page
continues to own the route; event metadata does not create another page or
assume tickets, a provider, or a time-relative publication policy. Malformed or
ambiguous event evidence leaves the source document as an ordinary page.

`operations.kind` remains `create_page` for v2 compatibility. Its additive
`post_type` is authoritative for materialization, so consumers create the
declared document type rather than assuming a page. For WordPress runtime
scopes, materializers persist each row's existing `reconciliation_identity` as
`_blocks_engine_reconciliation_identity`; post and page asset guards query that
value. This distinguishes duplicate post slugs and materialized page slugs that
diverge from the planned route (WordPress reserves numeric hierarchical slugs)
without assigning page ancestry or depending on a permalink structure.

A page-scoped stylesheet asset can list several page `scopes` (and document
`stylesheet_instances` for each of them). Page-scoped stylesheets with identical
bytes and delivery contract (media, target, placement, parent stylesheet,
directory) are published as one asset when that leaves every page's enqueue
order unchanged: a page's slice of a shared stylesheet, its compatibility
replay or its editor state is then one file for all the pages that produce it,
instead of one copy per page. Consumers must enqueue such an asset for each
scope, as they already do for an asset scoped by the pages that link it.

## Asset consumers and destinations

Every asset row carries `consumers`, `destination` and `theme_write_reasons`, derived from where its token lands in final block markup and stylesheet writes, not from source selectors:

- `consumers[]`: `{kind: "block", document_kind, document, block_name, block_path, attribute_path, count}` for pages, templates, template parts and synced patterns (`attribute_path` is `url` for a core/image `<img src>`, `innerHTML` for saved markup, otherwise the dotted attribute path), or `{kind: "stylesheet", target_path, count}` for CSS writes.
- `destination`: `media_library` when any block consumes the asset, otherwise `theme`.
- `theme_write_reasons[]`: for `media_library` assets, one `{reason: "attachment_url_required", target_path, count}` per stylesheet consumer. Theme CSS has no portable reference to uploads, so the theme write is kept unless the publisher resolves the asset.

`WordPressSitePlanResolver::resolve()` accepts `attachment_resolutions` (`token => {id, url}`, positive integer id, absolute http(s) URL) for `media_library` assets only. A resolved asset loses its theme write; every reference, including stylesheets, resolves to the attachment URL; and image blocks carry core attachment attributes: `id` + `url` (core/image, plus the `wp-image-<id>` class) and core/cover, `mediaId` + `mediaUrl` (core/media-text), and `style.background.backgroundImage` `{id, url, source: "file"}`. The resolved plan records the map under `resolution.attachment_resolutions`. Without attachment resolutions the output is byte-identical to theme-URL resolution.

Meta rows preserve `charset`, `name`, `property`, `http_equiv`, and `content`. Link rows preserve `rel`, `type`, `media`, `integrity`, `crossorigin`, `referrerpolicy`, `as`, `fetchpriority`, `sizes`, and `hreflang`. Script rows preserve `type`, `integrity`, `crossorigin`, `referrerpolicy`, and `fetchpriority`, plus independent booleans for `async`, `defer`, `module`, and `nomodule`. Explicitly present empty values are retained as `''` so consumers can distinguish them from absent attributes, except `crossorigin`: its empty or boolean HTML state is normalized to `anonymous`, matching browser CORS semantics. `effective_loading` records browser loading semantics: `async` wins over `defer`; non-async module scripts are `defer`; other scripts are `blocking`. Inline scripts carry `source_kind: inline` and `body_hash`, not their source body.

URL-bearing link and external-script declarations contain either an explicit absolute or protocol-relative `url`, or an `asset_reference` token. Local artifact URLs must use `asset_reference`; undeclared local URLs are invalid. Resolver output adds `resolved_url` for each `asset_reference`. That URL is exactly the URL of a declared resolved theme-asset write. Explicit external URLs remain unchanged.

Document metadata is canonical runtime input as well as reporting data. The generated
theme scaffold registers supported local-write and external HTTP(S) script declarations
once, preserves their normalized loading and tag attributes, and enqueues them only for
their source scope. Entry-page declarations run on `is_front_page()`, other page
declarations resolve the queried page by its persisted reconciliation identity
and fall back to comparing the page URI with their normalized source route path
when that meta is absent, and bound template-part declarations run
as global shell scripts. The scaffold preserves declaration order through scope-local
enqueue-hook priorities, without dependencies that would change WordPress loading strategy.

`reference_semantics.dynamic_script_references` and
`dynamic_client_assets.status` are both `proven` for fully materialized static script
declarations. They are both `not_proven` with `materializer_may_reject: true` when
inline source, an external or unsupported URL or contradictory declaration, an unbound template
part, dynamic import, script injection, or runtime URL construction prevents complete
proof. The accompanying diagnostics are the deterministic explanation. Consumers that
set `require_proven_dynamic_client_assets` are rejected only for that unproven state.
Supported external URLs remain in the generated scaffold for callers that accept the
runtime-reference risk, but cannot pass that proof gate.

## Shared regions and navigation ownership

Header/footer content ownership and its rendered position are separate decisions.
An extracted region with layout ancestors uses `inline_shared_shell`: the
template-part reference sits at its exact source position inside those ancestors.
For a page, the ancestors, the references and the chrome around the main content
live in the route's template. The generic `page` template carries the frame most inner pages share in structure (compared without per-document marker seeds and dialog ids), so a page made later in WordPress gets the site chrome. A page uses it only when its frame is byte-identical, because the seeded markers in a frame are what that page's own stylesheet targets. Any other page gets `page-{slug}`; the home page gets `front-page`, with
`post-content` in the gap, and the page keeps only the blocks between the header
and the footer (`ShellExtraction::hoistInlineShellFrames`). The theme drops Core's
post-content wrapper element for that marked block, so the rendered tree matches
the source. A main landmark or page heading normally proves where the content
starts. A page or post without either also splits when it leads, at the top
level, with the same header opening that another route proves this way; all its
later blocks stay content. A page that cannot be split safely (two references to one region, a
`main` landmark in the frame, or a runtime binding in the frame) keeps its
references in its content. `placement.source_paths` accounts for the participating routes.
The shared part carries its authored landmark; the generated runtime unwraps
Core's template-part transport wrapper. This preserves direct-child CSS, flex/grid
participation, sibling order, and native disclosure containment without detached
selector or paint-order compensation. Later article-template projection retains
these occurrence-owned regions. Top-level shells can still bind through templates;
heterogeneous responsive bundles retain their explicit viewport-partition contract.

Generated templates can share chrome their captured frames repeat byte for
byte (empty visual boxes as `frame-decoration`, other subtrees such as scroll
markers or skip controls as `frame-chrome`) via an uncategorized
`shared_template_content` part. The largest repeated subtree is shared first,
and a subtree holding a template part, the content slot, a main, header,
footer or navigation landmark, or an inert holder stays in its template. This
happens after stylesheet delivery and selector pruning, so those passes still
see each box in its original template context. A template can reference the
same part at multiple positions when it repeats the subtree outside chrome
already shared as a larger part. An identical copy in a page's own content
stays in that page and does not prevent templates from sharing their copies.
Each reference stays in its original box
position, and `unwrap_frontend` tells the generated bootstrap to
remove the transport element so child and sibling selectors still see the
original frontend structure. A `page-shared-*` template keeps its member
pages' captured frame, so it references the same parts.

Article templates (`single`, `single-post-article-*`, `page-article-*`) that
still differ after post factoring store the chrome they repeat byte for byte in
`article-chrome` parts of the same kind. A generated page template can
use the same part when the subtree is also in its captured frame. A template
that repeats such a subtree references the part at each place. A subtree earns
a separate part when one stored copy plus all its references uses fewer
markup bytes than keeping every copy inline. The parts
may hold header, footer and navigation landmarks and shell part references;
the content slot and
runtime-bound blocks stay in the template, whose bindings are re-anchored.
Captured archive templates (`tag`, `tag-*`, `category-*`, `author*`, dates)
take part too, after tag archives of one design have folded into `tag`; their
queries always stay in the template, but the card a query repeats for each post
can share its subtrees: it needs only the post its post template sets up. A page that holds the same markup in its
own content keeps that copy; it does not stop the templates from sharing theirs.

Navigation entities use the producer-owned `explicit_refs/v1` contract declared in
`reference_semantics.navigation_entities`. Every factored `core/navigation` host
has a `ref` of `{{wordpress-site-plan:navigation:navigation-<16hex>}}`, and retains
its own overlay, layout and class attributes. Entity content preserves hierarchy,
full destinations, link behavior, rich labels and item presentation. Different
presentation remains separate unless its serialized content is equivalent.
Native `core/details` owns its panel even when a desktop sibling repeats the same
menu; capture-specific class names do not determine this ownership.
Post article chrome (one single template) and listing cards (one query loop
template) keep one copy of repeated markup. They do so only when the kept copy
renders the same menus as every dropped copy; otherwise the posts or the listing
stay as captured, so no menu entity is left without a reference.
A post that no shared design absorbs (a single document, or each copy of a
device document) still factors when its article body is proven: its own derived
`single-post-article-<hash>` template holds the title, date, chrome and the
`core/post-content` slot, and `post_content` holds only the article. When that
declines, the post keeps its captured content and the plan reports a page
warning, `wordpress_site_plan_post_chrome_retained` (single documents) or
`wordpress_site_plan_post_device_chrome_retained` (device documents), whose
`reason_code` names why.

A tag row in a post's own article becomes `core/post-terms` for `post_tag`,
whatever its classes. It may hold a short label or icon, separators and links
to exactly the post's imported tags; prose, or a row whose links differ from
those tags, stays as captured. The label and icon become the block's `prefix`,
the text between links its `separator`, and the row's classes and styles its
own. Posts with and without tags share a template, because the block renders
nothing for a post without tags. A box around the row stays in the template
only for posts that print it filled or empty; other posts keep a template of
their own. The captured label wrapper and
term links keep their authored CSS selectors, rather than relying on match
classes the native block cannot render. The authored single also keeps the
share trigger in the source footer layout even if its capture ID varies by post.
Byline date formats are shared across matching captures: a single-digit day
distinguishes `d` from `j`, while two-digit days do not vote. Conflicting
samples retain their source format instead of forcing a site-wide preference.

Lists in post chrome can share one ordered union when every member capture is
exactly that list with its own route's items removed. The saved native item
blocks retain their content and carry `metadata.blocksEngineOmitCurrent`; the
generated theme suppresses matching items using the queried post's persisted
reconciliation identity, even when its served permalink differs from the plan
route. Items without a known post identity retain local permalink matching.
A new post that is not in the list sees the full union. Different item content,
unrelated omissions, or an order the captures cannot establish are not evidence
for merging lists. Lists inside the post's own `<article>` (related posts) are
not candidates; they stay with related-query recognition.

A language switch links to the served page's own translation. Header and footer
copies whose link differs only that way share one part when each varying target
is its document's own `rel="alternate" hreflang` route. The part or menu keeps
the link used by pages without a translation, and the link's block records it in
`metadata.blocksEngineAlternateLinks` as `{hreflang, fallback}` rows. Each
translated page records its targets in `metadata.alternate_links`
(`hreflang => route`). The generated theme links a served page to its own
target while the block still links to the recorded fallback; an edited URL
renders as saved. Varying links that no document declares are not evidence for
sharing.

Synced patterns follow the same token-and-entity model. `core/tabs` admits only a
tab list and its panels, so content a captured selectable set leaves unchanged is
repeated in every `core/tab-panel`. A maximal block subtree whose serialized
markup is identical at the same position in every panel of one tabs block is
declared once in the optional `synced_patterns` group as
`{identity, title, canonical_block_markup, source_path, provenance}`. It must
render in every panel: a subtree a panel hides (a `hidden` attribute, inline
`display:none`, or a class some stylesheet rule hides) stays inline, as do the
panel's whole content and single text blocks (paragraph, heading, list). Each
panel references it as `<!-- wp:block {"ref":"{{wordpress-site-plan:pattern:pattern-<16hex>}}"} /-->`,
where the token is `pattern-` plus the first 16 hex of `identity`
(`SyncedPatternProjection`). The title is the subtree's first heading, else the
nearest heading before it in the panel, else the tab list label, else `Shared
content`. `source_path` is `wordpress-site-plan/synced-patterns/<token>`, and
`provenance.occurrences` records each page, panel count and in-panel block path.
The group and `reference_semantics.synced_patterns` (`explicit_refs/v1`) are
present only when a pattern is declared. `core/block` renders pattern content in
place without a wrapper on the front end, so panel-ancestor author styles still
apply; in the editor its wrapper takes no box and the editor restatement of child
combinators tolerates it.

Runtime bindings inside a synced pattern belong to the pattern document, like
bindings in a shared template part. The final `EntityBindings::canonical()` pass
matches bindings on the page markup before the projection, then rebases each
one: a binding in the first panel's copy moves to the pattern `source_path` with
`occurrence` and `position` recomputed on the pattern markup, the copies in the
other panels are dropped (with entities left without bindings, whose fallback
identities the kept entity lists in `replaced_fallback_identities`), and the
remaining page bindings renumber on the final page markup. Consumers apply
bindings to synced pattern documents as they do to template parts.

A derived per-post template that carries runtime bindings owns a separate
`wordpress-site-plan/templates/<slug>.html` source path. Bindings to factored
chrome use that path; bindings to the editable post body keep the post path.
Each binding's occurrence and position address the markup of its owning document.
When the authored `single` template uses chrome from a device or single-document
capture with provider forms, it takes the source path
`wordpress-site-plan/templates/single.html`. Each form binding in the retained
chrome gains a corresponding placement there, so new posts render the native
control too.

Consumers persist declared entities and resolve their references to integer IDs.
They do not rediscover menu equivalence. The plan validator checks declarations
and reference ownership together; the resolver projects entity asset references
into `resolved_block_markup` without introducing destination IDs.

## Design system

The theme's palette, type scale, font families, spacing scale and content width
come from what the documents render, not from every literal the stylesheets
mention (`WordPressSitePlan\DesignSystem`).

The HTML transformer records each document's rendered usage as
`compiled_site.pages[].design_usage` (`blocks-engine/design-usage/v1`). It reads
the resolved styles the conversion already computed, with inheritance and user
agent defaults. Usage holds text colour, size and family per role (body, link,
heading, button), the background behind the text, backgrounds, spacing and
centred `max-width` containers. `class_styles` records, per class list, the
colour, background colour, font size, font family and padding sides the
elements with those classes render, with the values media queries give them,
or `!` when a value cannot be bound. Each is weighted by element count and by text
area (characters × size²). Documents are summed with integer weights, so route
order cannot change the result. Each document's text and background weights
are first scaled to the same total (1,000,000), so every route counts the
same: one long route in its own style cannot outweigh the shared header and
footer and the other routes.

`header_overlay` lists, per viewport, where a fixed or absolute site header ends
(`header_bottom`) and where the page's first heading or paragraph below it
starts (`text_top`). The templates the import generates (`404`, `index`, new
pages, and `single` when no post was captured) take that start as the top
padding of their content group, so the header does not cover their title: the
position at least two captured pages share at the widest viewport, and never
less than the header's height at any viewport. Without a shared position it is
the header's height. Captured pages keep the space in their own content. A
header in normal flow, a sticky one, and one whose wrapper reserves its height
add nothing (`WordPressSitePlan\HeaderClearance`).

`phone_text` is the box a page's body paragraphs span together at the narrowest
viewport below 600px they are measured at, with the content box of the body
(`page`) and of each named element around them (`wrappers`). The same generated
templates take the gutter more than half of the captured pages keep there as the
side padding of their content group. It counts from the innermost box the
template's own frame, or else the body, already gives, so a gutter is never
added twice (`WordPressSitePlan\PageGutter`).

Clustering is deterministic:

- A preset binding never changes a painted colour: a block attribute, stylesheet declaration or element style binds a colour only to a token whose value is that exact colour, so an import paints 1:1. A near shade the palette omits follows its group's representative through stylesheets instead: the rule keeps the literal, and a copy under `@supports (color:rgb(from red r g b))` right after it restates the shade relative to the representative preset (`rgb(from var(--wp--preset--color--base) calc(r - 8) calc(g - 8) calc(b - 11))`), which paints the exact source value at the default palette and moves with the representative when a site owner edits it. Block attributes never carry a derivation (WordPress's safecss strips relative colours and `color-mix()` from inline styles), so a block's text in a near shade (an inline text colour, or the colour its author class list renders) names a derived palette token instead: `<representative>-shade-<hex as letters>`, whose value is that same derivation, so the block owns its text colour through its native colour support without adding an independent colour. A near-shade background the block carries in its own style names the same kind of derived token, so it follows a palette edit too, including when an author class also paints it: the block's inline declaration would otherwise mask the class rule's derivation. Other near shades (a background only a class paints, borders) stay with their class rules in the theme stylesheet, which carry the derivation. Theme.json styles keep the literal too, since they have no fallback slot.
- Opaque colours within CIE76 ΔE 2.3 (one just-noticeable difference) group together for ranking.
- Colours are ranked by prominence: the mean of their share of the document's text and background area and their share of its coloured runs (text runs and painted elements). A colour reached through an authored custom property (`color:var(--cyan)`) counts like a literal. An accent on many small elements (bullets, eyebrow labels) therefore ranks beside a grey on a few long paragraphs, though it covers far less area.
- The palette holds at most 12 colours and the type scale 8 sizes, whatever adds to them (`DesignSystem::withinOwnerScale()`): past that, `base`, `contrast`, `primary`, `secondary` and the body size always keep their place, values that blocks or theme-wide styles use come next, and values only stylesheets paint last, each by how much of the pages they cover. Derived tints and shades only take the room plain colours leave; a block that uses one uses the colour it follows. A value without room stays the exact literal on its block or in its stylesheet. A tint or shade of a palette colour moves to `settings.custom.color`, reported as `derived_colors`; the block reads `var(--wp--custom--color--<slug>)`, so it still follows its palette colour but does not appear in the colour picker.
- A group within ΔE 5 of a more prominent one joins it however much it is used, so a near-duplicate (`#1a1a1a` beside `#212121`, ΔE 3.5) does not compete with a distinct colour for a role. Roles (`base`, `contrast`, `primary`, `secondary`) take each group's heaviest colour, and other distinct groups take `accent-N` tokens by painted weight, heaviest first. A near shade in a group (`#ffffff` cards on a `#f7fafc` page, `#f6f8fa` sections beside a `#ffffff` card) does not get a token of its own: it keeps its exact source value, stylesheet rules derive it from its group's representative (above), and it is reported in the design-system report's `literal_colors` and `near_shades` (shade => representative). Omitted shades still reserve their `accent-N` slot, so surviving slugs are stable.
- Font sizes within 0.5px merge. The scale keeps the 8 heaviest steps.
- Spacing merges only identical pixel lengths and keeps 10 steps.
- Font stacks group by primary family, ignoring case and quotes, and keep the most used stack. Only families some rendered text uses as its primary become presets. A stack with a generic primary (`ui-monospace`) is not a token. A primary family that is declared but not rendered is reported as unused. Fallbacks and `@font-face` names are not reported.

Roles make the slugs stable:

| Group | Slugs |
| --- | --- |
| Colours | `base` is the root background every document renders, else the background covering most text (within 90% of the heaviest, the first that has a readable text colour). `contrast` is the main text colour on `base`: among text colours with at least 10% of the text weight on `base` (or of all text when none is on `base`), the root text colour when it has a WCAG contrast ratio of at least 4.5 against `base`, else the candidate with the highest ratio of at least 4.5. A candidate under 4.5 is only used when none reaches it, and never under 3. `primary` and `secondary` are call-to-action backgrounds, then chromatic colours. Every other colour is `accent-N`. |
| Fonts | `body` is the root family every document renders, else the heaviest body-text family. `heading` is the family every heading renders, else the heaviest heading family. Each route's headings share one route weight, and within a route a heading weighs 3 (`h1`), 2 (`h2`) or 1 (`h3`–`h6`) times its font size over the root size, per heading: a blog index of many small entry titles does not outvote the display `h1`/`h2` other routes open with. A family other than the body's or a system UI stack needs 25% of that weight. A heading family identical to the body family is emitted once. |
| Sizes | `medium` is the body size. Smaller steps are `small`, `x-small`, …; larger steps are `large`, `x-large`, `xx-large`, …. |
| Spacing | `20`, `30`, … from smallest to largest. Core's default palette, sizes and spacing are turned off. |

Global Styles also get:

- the root background, text colour and family, when every document renders them alike and no media query varies them;
- element styles (`styles.elements`) for what every element of a kind renders on every document, as preset references:
  - `link`: colour, and `:hover` colour;
  - `button`: text and background colour, family, size and weight, and `:hover` text and background colour;
  - `heading`: colour, family and weight; `h1`–`h6`: colour, family, size and weight where the level differs from `heading`.

  Colours must be a token's own value (within ΔE 2.3), families a preset's primary family, sizes a preset size. A `:hover` value is the one the most specific `:hover` rule matching the element gives (an `!important` tie or a non-colour leaves it out), and counts only when every element of the kind has the same token. A property a media query can change for any element of the kind, on it or an ancestor (`md:text-5xl`, a dark-mode colour), is left to the source: an element style would override the variant. Button values are only kept when every `core/button` carries that property itself before binding, so no button is restyled; their colours then replace a colour projected from an authored `button` rule. Weights count the user agent's bold for headings, `th`, `b` and `strong`;
- `contentSize` and `wideSize`, from centred containers when no `main` rule sets them.

Every value is a `var:preset|…` reference. Because the roles follow the root,
the root background is `base`, its text `contrast` and its family `body`.

`PresetBinding` rewrites block markup wherever it enters the plan. A literal
`style.color.text`, `style.color.background`, `style.typography.fontSize` or
`style.typography.fontFamily` that matches a token becomes `textColor`,
`backgroundColor`, `fontSize` or `fontFamily`. It gets the matching `has-*`
class, and the redundant inline declaration is removed. Padding, margin and
block gap values become `var:preset|spacing|…`. Root custom properties
(`:root`, `html`, `:host`, also inside `@layer`) defined once with one value
are resolved first.

A value set only by author classes is bound the same way, from the block's
author class list and `class_styles`. Every element with that class list must
render the same value. Paragraphs, headings, groups, lists, quotes and columns
can get colour, font size, family and padding. Buttons can get colour and
padding. The author class and its projected rule stay. The preset wins because
core's preset classes are `!important` and spacing presets are inline. The
projected native-button rules step aside for `.has-text-color` and
`.has-background`, as they do for inline values.

A value stays literal (or with its class) when binding could change the
cascade:

- the inline style is not exactly what the attributes serialize;
- an `!important` rule for the property could match the same element, unless it excludes the preset class (`:not(.has-text-color)`);
- a selector reads the inline style text (`[style*=…]`);
- a `:hover`, `:focus` or `:active` rule sets the property on the element (a preset class is `!important` and would mask it). A button whose literal colour is the `button` element style's token, with a `:hover` element value, drops the literal and its `has-text-color`/`has-background` class instead: it renders through the element style and its `:hover`;
- a media query (breakpoint, colour scheme) gives the property a value matching another token, or redefines a custom property it reads;
- elements with the same class list render different values.

Page content, template parts, shell parts and navigation are bound alike.

`PresetBinding::bindStylesheet()` then binds the stylesheets the plan ships
(author CSS, projected class rules, engine support CSS), so links, navigation
items, states (`:hover`) and buttons whose colour only a rule sets follow the
palette too. A declaration keeps its selector, place and `!important`; only
its value changes, to the preset variable with the source value as fallback
(`color:var(--wp--preset--color--primary,#3b82f6)`), so it renders the same
until the palette changes:

- `color`, `background-color`, a `background` that is one colour, and a custom property whose value is a colour bind within the palette tolerance;
- `font-size` and `font-family` bind only when equal to the preset, so no layout moves;
- a `var()` resolves as for block values. A fallback (`var(--tw-text-opacity, 1)`) stands for a property every rule sets to that same value. A property a scope (`.dark`) or media query redefines keeps the declaration literal;
- `@font-face`, `@keyframes`, values already reading a preset and every other property keep their bytes.

`theme.design_system` reports the tokens and `metrics`, which the editability
report repeats as `design_system`:

- `preset_share`: the share of block colour, size, family and spacing attribute values that are preset references (zero lengths, `auto` and CSS-wide keywords are not counted);
- `restyle_coverage`: of the text and background colours on rendered blocks, the share a palette edit changes, because they come from a preset through the block's attributes, its classes' rules, an ancestor or the root styles (`RestyleCoverage`). Template parts count once per page. `restyle_text_elements`, `restyle_text_preset`, `restyle_backgrounds` and `restyle_backgrounds_preset` are the counts;
- `palette_size`;
- `unused_font_families`: declared primary families no rendered text uses;
- `theme_css_bytes`: every stylesheet the theme ships (author projections, per-page copies, shared chrome, engine support) plus inline block `style` attribute bytes;
- `unique_source_css_bytes`: the author's stylesheets as captured, each counted once (compiled-site CSS assets other than engine support, deduplicated by `source_hash`, using their `source_bytes`);
- `engine_css_bytes`: what the conversion adds rather than projects, engine support CSS plus inline block style bytes;
- `generated_to_source_css_ratio`: `theme_css_bytes` over `unique_source_css_bytes`, so a stylesheet shipped as three per-page copies reads as about 3.

`composer test:design-system-restyle` (`tests/integration/design-system-restyle.sh`) checks the same in WordPress and
Chromium. For the `tailwind-v3`, `tailwind-v4` and multi-route
`tailwind-shell` fixtures, it installs the theme and pages in a disposable
site, records every text element's colour, gives each palette entry a new
value in the user's Global Styles, and requires at least 80% of the text
elements to change colour (`RESTYLE_MINIMUM`). It needs `RESTYLE_WP_CLI`,
`RESTYLE_EVIDENCE_DIR` and `PLAYWRIGHT_MODULE`, and wipes the site's content.

## Theme bootstrap units

`functions.php` registers a hook only when the plan contains something it acts
on: the navigation-submenu current-item pass needs a `core/navigation-submenu`,
the template asset resolver needs a referenced asset token (the template-part
renderer pass needs one in a template part), `body_class` needs a document
body class and `template_include` needs body attributes beyond classes.
`theme.bootstrap_units` lists every top-level hook registration in emitted
order as `{hook, feature}`, naming the plan feature it serves (for example
`navigation_submenus`, `template_assets`, `document_attributes`). ThemeBootstrap
collects feature units containing source and hook metadata; both the report and
`functions.php` are derived from that same list in one build. The report is
informational, not a validation constraint: consumers editing a plan and
regenerating its bootstrap may retain the original report. Validation still
checks the actual bootstrap source.

## Reporting

`reporting` is a compiler-output summary:

```php
array(
    'source_documents' => array(
        array(
            'source_path' => 'index.html',
            'kind' => 'html',
            'body_format' => 'blocks',
            'block_document' => true,
            'provenance' => array(),
        ),
    ),
    'metrics' => array(
        'source_document_count' => 1,
        'block_document_count' => 1,
        'native_block_count' => 0,
        'fallback_count' => 0,
    ),
    'diagnostic_codes' => array(),
)
```

It provides generic source-document identity, native/block and fallback metrics, provenance, and diagnostic linkage. It intentionally excludes destination IDs, filesystem locations, and consumer report paths. A consumer can project its own stable report from the resolved plan and a receipt that confirms every declared write and page reconciliation identity.
