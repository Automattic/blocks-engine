# Capture evidence

A capture tool renders a source site and records what it observed beside the
captured HTML: which copy of the page is the mobile document, which control
opens which panel, how a gallery cycles, which items a collection filter
shows, the rendered colour of an icon. Blocks Engine reads that evidence to
produce native, editable blocks instead of a frozen snapshot.

This page is Blocks Engine's **producer-neutral input contract** for that
evidence. Any capture tool may emit it. The names are published once in
[`CaptureEvidence`](../../src/Contract/CaptureEvidence.php); the transformer
never spells them anywhere else, and
`tests/contract/capture-evidence-vocabulary.php` keeps this page, the
constants and their use in `src/` identical.

## Interactive surface precedence

Dialog, listbox and carousel classification reads declared capture evidence,
then ARIA/native semantics and control bindings, then appearance only when
neither declares a kind. A declared kind cannot be reclassified by appearance.
The existing `source_reports.interaction_candidates` surface record includes
`classification_source`: `evidence`, `semantics`, or `inference`. This is an
output diagnostic field, not a new producer attribute. Dialogs retain the
existing diagnostic kind `modal`; listboxes and carousels use `listbox` and
`carousel`. Component-inventory kinds also take precedence over nested probe
markup. Hidden semantic slides remain slides rather than expanded dialogs.

## Namespace

- Every attribute, class, id suffix and probe token starts with
  `data-blocks-engine-capture-` (id suffixes with `--data-blocks-engine-capture-`).
  Classes use the same prefix as attributes on purpose: `blocks-engine-*`
  classes are the engine's own generated classes, which conversion strips or
  ignores as source styling, so capture classes must stay outside it.
- Sidecar schemas are `blocks-engine-capture/<name>/v<n>`.
- A producer that observes something this page does not list may still use
  the namespace; the transformer ignores names it does not read.
- Attribute values are case-sensitive and trimmed unless noted. A flag
  attribute is present-or-absent; its value is ignored.

## Names

Two audiences read this vocabulary:

- **Consumed by Blocks Engine**: the transformer reads (and, where marked,
  emits) these names.
- **Published for downstream importers**: Blocks Engine does not currently read
  these names. It publishes them so producers and importers such as Static Site
  Importer share one spelling, including for signals published ahead of engine
  reader support. They are flagged in `CaptureEvidence::PUBLISHED_FOR_DOWNSTREAM`,
  and the contract test fails if the transformer starts reading one without
  moving it to a consumed section.

### Prefixes

| Name | Kind | Meaning |
| ---- | ---- | ------- |
| `data-blocks-engine-capture-` | attribute prefix | Every capture attribute. Author selectors negating a capture attribute on `html`/`:root` are runtime document state and stay live. |
| `--data-blocks-engine-capture-` | id suffix prefix | A non-default document variant's copy of a shared source id: `<id>--data-blocks-engine-capture-mobile`, or `<id>--data-blocks-engine-capture-<variant>` for `site-document-variant-<variant>` and declared device documents. The transformer applies the same suffix and points variant-scoped author id selectors at it. |

### Emoji runtime

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-runtime-emoji` | attribute on `<html>` | `wordpress` (exact) | Capture restored WordPress runtime emoji images to their alt text. If any compiled page carries this value, the generated theme keeps core's emoji runtime, including editor support. Otherwise native emoji is preserved as before. Texturization remains disabled in both cases. |

### Document variants

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-document-scope` | attribute (flag) | ignored | The element is a body-equivalent document root. With `device-document` it declares a device profile. |
| `data-blocks-engine-capture-device-document` | attribute | `[a-z][a-z0-9_-]{0,63}` | Profile id of a declared document scope. |
| `data-blocks-engine-capture-native-losses` | attribute on the document root | JSON list of `{target, reason}` | Native scroll animations the capture could not reproduce. A report about the capture that no rule or script reads, so a device document carrying it still becomes a `core/group`. Never emitted. |
| `data-blocks-engine-capture-device-unavailable` | attribute (flag) | ignored | Device-selection notice: capture-runtime chrome, not source content. The element and its subtree are omitted from compiled blocks regardless of visibility or selection state. |
| `data-blocks-engine-capture-device-only` | attribute | device profile id (for example `mobile`) | Folded device-specific subtree, rather than a separate document. Its host, attributes and classes survive compilation so capture visibility CSS can select it; the buttons recognizer does not replace a marked host. For width-selected captures, a part that becomes a core block carries core-named markers as core block visibility (`metadata.blockVisibility.viewport`). When the marked device-visibility stylesheet gates on `data-blocks-engine-capture-selected-document`, all profiles instead use `blocks-engine-device-only-<profile>` (or `blocks-engine-device-hide-<profile>`) with a selected-document rule in the engine support stylesheet; absent selection defaults to desktop. Profiles other than `mobile`, `tablet` or `desktop` always use these classes. Only width-gated sibling navigation with the same links, one for `mobile` and one hidden on `mobile`, becomes one block with `overlayMenu` set to `mobile`, hidden only where both copies were. Document-selected pairs stay separate. |
| `data-blocks-engine-capture-device-hide` | attribute | device profile id (for example `mobile`) | Subtree hidden on this device profile by capture visibility CSS; preserved on its emitted host like `device-only`. |
| `data-blocks-engine-capture-device-selection` | attribute (flag) on `<script>` | ignored | The capture's device-selection bootstrap in `<head>`. A document with `device-style` stylesheets but no such script (an importer dropped it) gets its default (`desktop`) device's sheets restored to their `source-media` and their device markers removed. Other devices' sheets stay inert. |
| `data-blocks-engine-capture-selected-document` | attribute on `<html>` | profile id | The device profile the selection runtime chose. Written at runtime, so author selectors on it stay live. The engine support rule for fallback device classes selects on it. |
| `data-blocks-engine-capture-device-visibility` | attribute (flag) on `<style>` | ignored | Capture runtime device-selection gates. Excluded whole from author presentation analysis so selected-device chrome cannot acquire a frozen hide gate. |
| `data-blocks-engine-capture-mobile-document` | class | — | Root of the mobile copy of a responsive capture. |
| `data-blocks-engine-capture-desktop-document` | class | — | Root of the desktop (default) copy of a responsive capture. |
| `data-blocks-engine-capture-desktop-only` | class | — | Island holding a route's whole desktop frame, beside its `mobile-only` island. Author visibility CSS hides it below the breakpoint. Shell extraction treats the pair like two device documents: shared chrome hoists with one variant per island, each kept inside its island's gate. |
| `data-blocks-engine-capture-mobile-only` | class | — | Island holding a route's whole phone frame, beside its `desktop-only` island; hidden above the breakpoint. |
| `data-blocks-engine-capture-responsive-` | class prefix | 12 lowercase hex digits | Hooks an id-less element's width-scoped style rules. On route chrome, a hook whose every rule restates the element's own inline declarations is removed from that chrome. |
| `data-blocks-engine-capture-responsive-class-` | class prefix | hash | Capture-sampled alias for a responsive dialog root class. |
| `data-blocks-engine-capture-responsive-counterpart-` | class prefix | 12 lowercase hex digits | Pairs an element in the default document with its counterpart in another variant. |
| `data-blocks-engine-capture-responsive-fragment` | attribute | authored fragment (without `#`) | Pairs responsive target copies, including named-anchor aliases. Preserved on native block roots; the theme runtime resolves incoming hashes and same-page clicks to the unique visible copy. Links stay authored and ids retain the `DocumentVariantIds` convention. No scroll override when zero or multiple copies are visible. |
| `data-blocks-engine-capture-responsive-fragments` | attribute | marker on `<script>` | The capture's own visible-copy resolver. Capture replay plumbing: excluded from author runtime evidence and never shipped, so marked targets lower natively. |
| `data-blocks-engine-capture-responsive-source` | attribute | source id | Source identity of a responsive counterpart; ignored when comparing shared chrome. |
| `data-blocks-engine-capture-width-class-` | class prefix | 12 lowercase hex digits | Width-scoped alias for a class token a source script toggles with the viewport; the capture copies every rule naming the token for the alias, so the name encodes the widths measured on its route. An alias no stylesheet names renders nothing and is removed before compilation. |
| `data-blocks-engine-capture-device-style` | attribute on `<style>`/`<link>` | space-separated profile ids | Device profiles that activate the stylesheet. Document occurrences and their projected slices retain these keys in generated frontend links. |
| `data-blocks-engine-capture-dialog-css` | attribute on `<style>` | `true` | Rules of the dialogs the capture opened on this page. A route without it still shares its header and footer. |
| `data-blocks-engine-capture-source-media` | attribute on `<style>`/`<link>` | media query | The authored media condition, independent of a serialized `media` that only records the inactive document's activation. |
| `blocks-engine-capture-width-gated` | query token on font `src` URLs | ignored | Marks a device variant of a linked stylesheet (for example a font service's mobile response). A `<style>` placed right after the default response's `<link>` gates it in with `@import url(variant) (<width condition>);` and the device's root font declarations. Which faces render belongs to the stylesheet URL, not the route, so a document the capture left without the gate receives the gate every other document links that stylesheet with, when they all agree. |
| `data-blocks-engine-capture-compat-mode` | attribute on `<html>` | `BackCompat` | The source rendered in quirks mode. A block whose text is one sized `<font>` run takes the run's size, so its standards-mode lines keep the source's tight line boxes. |
| `data-blocks-engine-capture-script-class` | attribute on `<html>` | class list | Classes the root only has because a startup script added them, when that script is not imported. Content that rules needing such a class hide (`.js .answer{display:none}`) stays readable, except in menus. |

### Embedded documents

| Name | Where | Value | Meaning |
| --- | --- | --- | --- |
| `data-blocks-engine-capture-embedded-document` | attribute on `<iframe>` | presence | `src` names an opaque captured document, not a page route. |
| `data-blocks-engine-capture-frame-html` | class | fixed | Root of a frame's document that the capture put in the frame's place. Its parent is the frame's box, whose capture classes scope the document's styles: those rules never reach an element outside, and the page's rule match table never covers one inside. |

Capture stores the original response bytes, including scripts, at
`website/embedded-documents/<sha256 of the bytes>.html` (lowercase hex, up to
10 MiB). Identical documents share one file. The frame uses
`src="/embedded-documents/<sha256>.html"` and
`sandbox="allow-scripts allow-forms allow-popups allow-downloads"`, retaining
its other source attributes. Never set `allow-same-origin`. The file has no
route in `capture-receipt.json` and is not included in page lists.

The reserved directory is excluded from page intake before HTML parsing.
Blocks Engine writes the referenced bytes unchanged to
`assets/embedded-documents/<sha256>.txt` in the theme: a plain text file, so
opening it runs nothing on the site's origin. The theme serves the document at
`/?blocks-engine-document=<sha256>` as HTML with a `Content-Security-Policy:
sandbox` header, which isolates it inside and outside the frame. The frame
becomes a `core/embed` with a theme asset reference and no capture marker. Missing files
and noncanonical frame paths are reported and do not produce a frame.

### Dialogs and dropdowns

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-dialog-trigger` | attribute | binding key | The control that opens a captured panel. |
| `data-blocks-engine-capture-dialog-panel` | attribute | binding key | The captured panel; equals its trigger's key. |
| `data-blocks-engine-capture-dialog-close` | attribute | binding key | A close control for that dialog. |
| `data-blocks-engine-capture-dialog-panel-state` | attribute on the trigger | JSON | Snapshot of the opened panel state. |
| `data-blocks-engine-capture-existing-panel` | attribute on an existing panel | JSON `{resting, opened}` snapshots | Preserves resting and opened `style`, `class`, and `hidden` values, and optionally resting `html`; consumers restore the resting values before static projection and after open/close replay. |
| `data-blocks-engine-capture-resting-panel` | attribute on an existing panel | presence | Replay has exposed the resting presentation. Together with a native navigation container and its resting class snapshot, proves that Core can replace the captured controls. |
| `data-blocks-engine-capture-dialog-trigger-state` | attribute on the trigger | JSON list of `{selector, tag, closed, opened, classTokensOnly: true}` | Relative selectors address the authored trigger's descendants (empty selector addresses the trigger). Replay only changed class tokens on open and close, preserving unrelated classes. |
| `data-blocks-engine-capture-dialog-trigger-label` | attribute on the trigger | JSON `{closed, opened}` | The trigger's own text at rest and while its panel is open, present only when they differ. The dialog runtime shows `opened` while the panel is open and restores the resting text on every close; a label edited since the import is left as written. |
| `data-blocks-engine-capture-dialog-ancestor-state` | attribute on the trigger | JSON list of `{selector, tag, depth, closed, opened}` | Ancestor attributes toggled with the panel. |
| `data-blocks-engine-capture-dialog-ancestor-unverified` | attribute | reason, e.g. `ancestor-limit` | Ancestor bindings could not be verified. Carried onto the native dialog block. |
| `data-blocks-engine-capture-dialog-anchor` | attribute on a dropdown panel | JSON `{x, y}` integers | Offset in CSS pixels of the open panel's top-left corner from its trigger's, when source script placed it there. The open dropdown is placed at that offset; the captured inline position holds only for the captured layout. |
| `data-blocks-engine-capture-observed-placement` | attribute (flag) | ignored | The dropdown panel was observed in place; the native dialog stays there. |
| `data-blocks-engine-capture-dropdown` | class | — | An in-place dropdown panel. |
| `data-blocks-engine-capture-generated-close` | class | — | The close control the capture adds for a panel that has none; not a difference between headers. |
| `data-blocks-engine-capture-dialog` | class | — | A captured dialog panel wrapper. |
| `data-blocks-engine-capture-disclosure` | class | — | A captured `<details>` disclosure wrapper. |

### Disclosures

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-disclosure-runtime` | attribute (flag) on `<script>` | ignored | The capture's disclosure interpreter. Retired only when its body is the recognized interpreter (below) and every binding is native-proven. |
| `data-blocks-engine-capture-disclosure-label` | attribute | text | Observed accessible label of a disclosure control. |
| `data-blocks-engine-capture-disclosure-open-` | attribute prefix | `<prefix><svg attribute>` = open-state value | SVG attribute value observed when open. |
| `data-blocks-engine-capture-disclosure-closed-` | attribute prefix | `<prefix><svg attribute>` = closed-state value | SVG attribute value observed when closed. |
| `data-blocks-engine-capture-local-disclosure` | attribute | `true` | The panel is driven by the capture's local disclosure shim. |
| `data-blocks-engine-capture-local-disclosure-runtime` | attribute (flag) on `<script>` | ignored | That shim; retired when every local disclosure is native. |
| `data-blocks-engine-capture-exclusive-disclosures` | attribute | `true` | Disclosures in the container are mutually exclusive. |

### Listboxes

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-listbox-trigger` | attribute on `<button>` | binding key | Opens a captured listbox. |
| `data-blocks-engine-capture-listbox-panel` | attribute | binding key | The option panel; equals its trigger's key. |
| `data-blocks-engine-capture-listbox-runtime` | attribute on `<script>` | `true` | The script that opens a captured listbox and picks from it. It drives no dialog wiring. |

### Slideshows and galleries

See [Captured image galleries](../captured-galleries.md).

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-captured-slide` | attribute | integer | Index of an observed slideshow slide. |
| `data-blocks-engine-capture-carousel-views` | attribute on the slide list | JSON list of `{width, framesPerView, start, states?}` | What a track carousel shows at rest from `width` px up to the next wider entry: how many slides, and the index of the first. `states` lists the slide classes in effect at that width that mark a slide by its place in the window. The slides carry them, the stylesheet limits each to its widths, and the carousel moves them with the window. |
| `data-blocks-engine-capture-gallery` | attribute (flag) | ignored | A captured gallery root. |
| `data-blocks-engine-capture-gallery-sequence` | attribute | JSON frame sequence | The observed frame cycle. |
| `data-blocks-engine-capture-gallery-slot` | attribute | integer | Image slot offset relative to the current frame. |
| `data-blocks-engine-capture-gallery-stage` | attribute (flag) | ignored | The gallery stage. |
| `data-blocks-engine-capture-resting-gallery` | internal attribute (flag) on the gallery root | ignored | Set by the transformer when the captured gallery has a stateful pager without slide bindings. Prevents later carousel recognition so the original stage lowers as plain blocks at rest. |
| `data-blocks-engine-capture-resting-gallery-pager` | internal attribute (flag) on a pager button | ignored | Set by the transformer in the same fallback. Keeps the button's authored markup and state hooks; the marker itself is excluded from the button's source attributes. |
| `data-blocks-engine-capture-gallery-frame` | attribute | integer | One captured frame inside the gallery stage; the gallery runtime toggles its `hidden` state. |
| `data-blocks-engine-capture-gallery-initial` | attribute | integer | Initial frame of a gallery list. |
| `data-blocks-engine-capture-gallery-display` | attribute | CSS `display` keyword | Observed display of a gallery item. |
| `data-blocks-engine-capture-gallery-direction` | attribute on `<button>` | `-1` or `1` | Previous or next control. |
| `data-blocks-engine-capture-scroll-direction` | attribute on a control inside a menu | `-1` or `1` | The control scrolls its horizontally scrolling menu left or right. Whether it shows is live state, so the captured visibility is ignored. |
| `data-blocks-engine-capture-gallery-index` | attribute (emitted) | integer | Source frame index the transformer carries on an emitted gallery item. |
| `data-blocks-engine-capture-gallery-source` | attribute | selector | Binds the root to its interaction evidence. |
| `data-blocks-engine-capture-gallery-capture-width` | attribute | integer px | Viewport width the root was captured at. |
| `data-blocks-engine-capture-gallery-runtime` | attribute (flag) on `<script>` | ignored | The capture's gallery helper. May coexist with a retired disclosure interpreter only when its body is the recognized helper (below). |

### Collections and filters

See [Verified editable collection filters](../collection-filters.md).

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-collection` | attribute | collection id | The item container. |
| `data-blocks-engine-capture-collection-field` | attribute | collection id | The search field. |
| `data-blocks-engine-capture-collection-category-control` | attribute | collection id | A category control. |
| `data-blocks-engine-capture-collection-index` | attribute | integer | Category index of a category control. |
| `data-blocks-engine-capture-collection-empty` | attribute | collection id | The empty state. |
| `data-blocks-engine-capture-collection-item` | attribute | item key | A collection item; must match the evidence key. |
| `data-blocks-engine-capture-collection-members` | attribute | JSON list of category indices | Category membership of an item. |
| `data-blocks-engine-capture-collection-status` | attribute | copy id | A status label. |
| `data-blocks-engine-capture-collection-runtime` | attribute (flag) on `<script>` | ignored | The capture's collection helper; retired once the collection is native. |
| `data-blocks-engine-capture-collection-visibility` | attribute (flag) on `<style>` | ignored | The capture's collection visibility rules; retired with the helper. |
| `data-blocks-engine-capture-status-template` | attribute (read and emitted) | text with `{count}`/`{query}` | Status label template. The native filter runtime writes the label from it. |
| `data-blocks-engine-capture-status-hide-zero` | attribute (flag) | ignored | The status label hides at a zero count. |
| `data-blocks-engine-capture-no-match` | probe token | — | A finite-bootstrap status template containing it is not projected. |
| `data-blocks-engine-capture-finite-probe` | probe token | — | A finite-bootstrap status template containing it is not projected. |

### Comment composers

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-comment-form` | attribute on the outermost composer box | `true` (exact) | A source comment composer, not its surrounding heading, divider or comments list. Mark every captured copy. On posts, a native comments area (`core/post-comments-form` and the comment list) in the single-post template replaces each captured box in its place; the theme renders one area and moves it to the copy the device shows. A box containing only a launch button keeps that button and reveals the form on activation. On other pages, the marked box is omitted. The marker is not emitted. |

### Choice groups and native controls

See [Native control state](../native-control-state.md).

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-choice-group` | attribute | integer | Config key of a choice group; its transitions are in the choice runtime. Stripped from projected markup. |
| `data-blocks-engine-capture-choice-index` | attribute | integer | Capture-internal option index; stripped from projected choice markup. |
| `data-blocks-engine-capture-choice-scroller` | attribute | integer | On a scroll container: config key of the choice group that moves it. `configs[key].scrollChildren[index]` in the choice runtime is the zero-based element child choice `index` scrolls it to; the interaction report repeats that list as `choiceGroup.scroller.children`, which applies when an importer drops the runtime. The container's content stays native. Stripped from projected markup. |
| `data-blocks-engine-capture-choice-effect` | attribute | JSON | On an element outside a choice group that its choices hide, show or relabel: `{group, hidden?, text?}`. `group` is the group's config key; `hidden` and `text` hold one value per choice: whether the element has the `hidden` attribute, and its text. The element's own block stays native and the theme's choice runtime replays the values. Stripped from projected markup. |
| `data-blocks-engine-capture-choice-runtime` | attribute (flag) on `<script>` | ignored | The capture's choice-group runtime. Its `configs[key].transitions[index]` is the group's markup after selecting choice `index`. Retired when its body is the recognized runtime (below) and every marked group projects. |
| `data-blocks-engine-capture-inert-control` | attribute on a control | `true` | Activation had no observable effect during capture. Treat as static markup, not lost behavior; stripped from output. Other values do not establish inertness. |
| `data-blocks-engine-capture-action` | attribute on `button` | `copy-page-address`, `print`, or `play-media` | Observed button press. Copies the visitor's current page address, opens the browser's print dialog, or starts the marked media. Unknown values are ignored; the attribute never reaches output. |
| `data-blocks-engine-capture-action-media` | attribute on a `play-media` button | nonempty media key | Identifies the media to play with sound on activation. The button and matching cover are hidden, native controls are shown, and focus moves to the player. Without a matching playable target the button lowers as usual. |
| `data-blocks-engine-capture-media-key` | attribute on `video` or `audio` | nonempty key, unique per player in the source document and shared across device documents | Identifies the target. Only a shown device copy is played. The published block carries the binding as a wrapper class, not an attribute on the media element. |
| `data-blocks-engine-capture-media-cover` | optional attribute on an ancestor or sibling of the button | the same media key | Identifies the cover that disappeared on activation. No cover is hidden at rest. These playback attributes are stripped after reading; source scripts are not needed. |
| `data-blocks-engine-capture-native-control-state` | attribute | JSON, version 1 | Observed native control state facts. Never reaches output. |
| `data-blocks-engine-capture-native-control-runtime` | attribute (flag) on `<script>` | ignored | The capture's native control helper. |

Published choice bindings replay `class`, `style`, `hidden`, `aria-*`,
non-engine `data-*`, and the control state attributes `disabled`, `checked`,
`selected`, and `tabindex`. Values are strings to set or `null` to remove.

### Author profiles

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-author-profile` | attribute on `<a>` | `true` | The link targets a generated author profile that is not imported. A name link in a byline also carries `rel="author"` to prove authorship. Links use the proven WordPress author archive, following the displayed post in templates and query cards. Without proof only the link's contents remain navigable as ordinary text or media, not as a link. The marker is never emitted. |

### Presentation and diagnostics

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-glyph-color` | attribute | `#rrggbb` (any case) | Rendered glyph colour of an icon; read and removed. See [Social icon glyph colour](../glyph-color.md). |
| `data-blocks-engine-capture-runtime-state-classes` | attribute | non-empty, space-separated list of case-sensitive HTML class tokens | Classes a script added after load. Chrome identity ignores only the named tokens on that element; rendered classes are unchanged. Without the observation, document chrome comparison keeps the legacy slide-state and unreferenced runtime-id heuristics. |
| `data-blocks-engine-capture-interaction-host` | attribute on a host element | space-separated list of source `data-*` attribute names, or empty | SVG beneath the marked host stays editable as an inline image. When the host lowers or folds onto a Group, its named source hooks and their existing values carry onto the surviving root. Without the marker the transformer keeps its legacy motion-host and interaction-attribute checks. |
| `data-blocks-engine-capture-original-src` | attribute on `<img>` | absolute or capture-relative URL, like `src` | The original media URL, not the displayed rendition. Preferred over inferring an original from the legacy fill URL when replaying a centered cover crop for a box whose shape can change. The signal describes `src`, not other responsive candidates. |
| `data-blocks-engine-capture-current-src` | attribute on a `<picture>`'s `<img>` | absolute or capture-relative URL, like `src` | The rendition the browser rendered at the capture viewport, recorded in device-only document copies. It resolves the picture's source selection: the picture lowers to native `core/image` with that rendition (resolved through the normal asset path) instead of raw responsive media. Without it, art-directed pictures are unchanged. Never emitted. |
| `data-blocks-engine-capture-anchor-unresolved` | attribute | text | An anchor the capture could not resolve; ignored when comparing render-equivalent markup. |
| `data-blocks-engine-capture-anchor-target` | attribute | fragment | On an empty placeholder: the fragment a route's link scrolls to. Inside route chrome it moves to just before the chrome landmark, so it stays with that route rather than the shared part. |
| `data-blocks-engine-capture-viewport-entrance` | attribute | JSON object; optional `customProperties` array of CSS custom property name strings | Recorded entrance states of an element the source reveals as it scrolls into view; layout shells carrying it are labelled "Scroll reveal". Shared source-shell identity ignores this evidence and attributes matching its recorded `after` states. The emitted shared part prefers a member with observed entrance evidence and retains it for replay. Native leaf blocks carry the evidence in render metadata so their saved markup remains Gutenberg-valid. One engine-owned front-end runtime replays the capture activator's attribute poses, observer options and repeat semantics; it is not loaded in the editor. Saved markup stays in its final state without JavaScript, with reduced motion, or without IntersectionObserver. |
| `data-blocks-engine-capture-viewport-entrances` | attribute | presence | Marks the capture's own entrance activator `<script>`. It addresses entrance evidence, not source behavior, so runtime-selector analysis excludes it. |
| `data-blocks-engine-capture-transform-toggle` | attribute | JSON object `{"poses": [resting, activated]}` of two CSS `transform` values | An element a press turns between two resting transforms, showing content that faced away (`backface-visibility: hidden`). It and both faces stay native blocks; the evidence is restored on the rendered block root, where one engine-owned front-end runtime sets the poses inline. The runtime is not loaded in the editor. |
| `data-blocks-engine-capture-transform-toggle-trigger` | attribute | presence | The element that is pressed: the toggled element itself or an ancestor of it. Its `role`, `tabindex` and ARIA name are restored on render. Pointer, Enter and Space turn it; links and controls inside keep their own activation. |
| `data-blocks-engine-capture-transform-toggle-runtime` | attribute | marker on `<script>` | The capture's own toggle script. Capture replay plumbing: excluded from author runtime evidence and never shipped. |
| `data-blocks-engine-capture-field-reveal` | attribute | JSON object `{"add": [tokens], "remove": [tokens]}` | An element around a button and a text field already in the page: the class tokens it gains and loses while a press shows that field. Restored on the rendered block root. The field is the first text field of the nearest marked element above the button. |
| `data-blocks-engine-capture-field-reveal-trigger` | attribute | presence | The button that shows and focuses the field. It stays a native button. One engine-owned front-end runtime replays the classes until focus or a press goes elsewhere; a second press leaves the field shown. The runtime is not loaded in the editor. |
| `data-blocks-engine-capture-field-reveal-runtime` | attribute | marker on `<script>` | The capture's own field script. Capture replay plumbing: excluded from author runtime evidence and never shipped. |
| `data-blocks-engine-capture-runtime-owner` | attribute | region id | On the root of a runtime-owned region: the id of its record in the `runtime-owned-regions` source evidence. The compiler hands that region to its site owner before form discovery and DOM conversion. |
| `data-blocks-engine-capture-source-evidence` | attribute on JSON `<script>` | sidecar name | Names the inline capture evidence the script carries (`runtime-owned-regions`). |

Viewport entrance poses replay `class`, `style`, `hidden`, `aria-*`, and
non-engine `data-*` only. Both `before` and `after` must be strings or `null`.

The optional `customProperties` field lists exact, case-sensitive CSS custom
property names, including their leading `--` (for example,
`"customProperties": ["--reveal-offset", "--reveal-duration"]`). List the
properties the entrance needs to retain inline, not their values or a prefix to
match. The declarations remain in the element's `style` or its recorded style
poses. When the field is absent, the transformer still preserves legacy
`--motion-` properties. An empty list does not activate that fallback.

### Component replay

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-tabs` | attribute (flag) | ignored | Captured semantic tablist, with observed lazy panels materialized beside it. |
| `data-blocks-engine-capture-component-runtime` | attribute on `<script>` | ignored | Portable tab replay helper; retired only when its exact recognized body is replaced by native tabs. |
| `data-blocks-engine-capture-component-carousel-runtime` | attribute on `<script>` | ignored | Component carousel replay helper, with state HTML and click transitions in its config. |

### Source-evidence keys

Source-evidence keys are values of `data-blocks-engine-capture-source-evidence`,
not attributes. Readers compose selectors from that attribute and the published
key; schemas use `blocks-engine-capture/<key>/v<n>`.

| Name | Kind | Meaning |
| ---- | ---- | ------- |
| `runtime-owned-regions` | source-evidence key | Selects inline `application/json` scripts carrying runtime-owned region evidence. The `regions` list contains records with an `id` matching a runtime-owner marker, `script` provenance (including an HTTP(S) origin), and optional `roots`. Matching roots become editable handoff notices with accepted reported-loss diagnostics; unmatched roots remain unchanged. |

### Sidecar schemas

| Name | Kind | Meaning |
| ---- | ---- | ------- |
| `blocks-engine-capture/captured-interactions/v2` | `interaction-states.json` `schema` | Legacy inline component-owned interaction states; still accepted. |
| `blocks-engine-capture/captured-interactions/v3` | `interaction-states.json` `schema` | Component-owned states with optional `sharedComponents` and ordered `{ "ref": "<id>" }` page entries. |

The v3 writer stores identical components appearing on two or more pages once in
`sharedComponents`, keyed by a stable canonical-content hash. Other components stay
inline. Page schema fields follow the report schema; totals retain their expanded
per-route meaning. `CapturedInteractionReport` accepts both versions, resolves refs
without rewriting the sidecar, and caches by report content. Missing references
are skipped with one structured warning, not a fatal error.
| `blocks-engine-capture/capture-receipt/v1` | capture receipt `schema` | Routes the report pages to captured documents. |
| `blocks-engine-capture/source-interactivity/v1` | receipt `sourceInteractivity.schema` | Source interactivity summary. |
| `blocks-engine-capture/finite-bootstrap/v1` | filter `finiteBootstrap.schema` | Finite collection bootstrap record. |
| `blocks-engine-capture/collection-status/v1` | filter `finiteBootstrap.status.schema` | Collection status labels. |
| `blocks-engine-capture/runtime-owned-regions/v1` | inline `runtime-owned-regions` source evidence `schema` | Capture-proven runtime regions, keyed by id, handed to site owners. |

### Runtime scripts

The disclosure body is the current DLA producer interpreter, including its authored
resting-CSS check for reused non-dropdown panels with concealed triggers. Such
panels can remain visible inline on desktop while opening as overlays on mobile.
Blocks Engine currently keeps that page's runtime and wiring unchanged and emits
`captured_disclosure_resting_inline_runtime_kept`: its native dialog replacement
does not reproduce this responsive presentation. This applies by capture evidence,
not by framework class names, including when the panel is hidden at capture width.


A capture may ship helper scripts that keep captured interactions working in
the static page. Blocks Engine replaces them with native blocks only when it
can prove it owns them, and a marker attribute alone never proves that. The
body has to be the exact published script.

Any other executable script on the page may drive a captured panel, so it stops
that replacement. The capture's own device-selection, device-body,
responsive-fragment, viewport-entrance, transform-toggle and field-reveal scripts do not, unless their body names
the dialog wiring.

**Producer requirement.** Emit each helper as one inline `<script>` that
carries its marker attribute, with the **exact** published body as its text
content. Write the body byte for byte from the fixture file. Do not minify,
reformat, template or concatenate it. Leading and trailing whitespace is
allowed.

| Name | Kind | Meaning |
| ---- | ---- | ------- |
| `5dd2db81c39f8f39c3756df8f8588fec6fe84e4a2ea2186fdf81b019f1aa2d6e` | sha256 of the disclosure interpreter with trigger-state replay | Exact producer output from `static-dialogs.ts` on `fix/issue-1194-data-liberation-agent`: [`tests/fixtures/capture-disclosure-trigger-runtime.js`](../../tests/fixtures/capture-disclosure-trigger-runtime.js). Both disclosure revisions remain recognized. |
| `086fc8248547e7c1109e0f6a28e691cea966f7057b3e36eaa8ccad177d2cf737` | sha256 of the disclosure interpreter | Body: [`tests/fixtures/capture-disclosure-runtime.js`](../../tests/fixtures/capture-disclosure-runtime.js), marker `data-blocks-engine-capture-disclosure-runtime` (value `true`), in `<head>`. |
| `456af76323601e51d851d3a4d6fe4ff6e3989c9969562f425fd72103c5c57c6b` | sha256 of the gallery helper | Body: [`tests/fixtures/capture-gallery-runtime.js`](../../tests/fixtures/capture-gallery-runtime.js), marker `data-blocks-engine-capture-gallery-runtime`, in `<head>`. |
| `82806634d813434b72ca5cbc9532c88f26aa4bd3cec880c2e6c12580dd6849eb` | sha256 of the choice-group runtime | Body: [`tests/fixtures/capture-choice-runtime.js`](../../tests/fixtures/capture-choice-runtime.js) with the JSON config list in place of its empty config list (`var configs=[];`); the digest covers the body with the empty list, marker `data-blocks-engine-capture-choice-runtime` (value `true`), in `<head>`. |

Blocks Engine recognizes one body per runtime: the producer's current one.
When the producer changes a body, Blocks Engine checks that its native
replacement does what the new body does, then publishes the new body and
digest in place of the old ones. An earlier body is no longer recognized: a
page that carries it keeps its captured runtime wherever recognition is
required (below).

What the native replacement reproduces:

- **Disclosure interpreter.** Opening and closing a dialog (including Escape
  and the trigger's `aria-expanded`), and the ancestor bindings in
  `data-blocks-engine-capture-dialog-ancestor-state`. A binding row may change
  `class`, `style`, `hidden`, `aria-*` and `data-*` attributes: the set the
  capture records and the interpreter replays. A `class` binding is replayed
  as tokens: tokens of the other state that the target state lacks are
  removed, the target state's tokens are added, and every other class on the
  ancestor is kept; an emptied `class` whose recorded value is null is
  removed. `hidden`, `aria-*` and `data-*` are set to the recorded value, or
  removed when it is null, on open, on close and, as the interpreter does on
  load, to their closed values when the page starts. The native dialog finds
  the ancestor by its tag and closed class tokens, preferring the one whose
  other recorded attributes hold their closed values.
  `tests/unit/capture-runtime-ancestor-parity-browser.mjs` (class rows) and
  `tests/unit/capture-runtime-attribute-parity-browser.mjs` (attribute-only
  rows) compare the two in Chromium.

  The replayable attributes are the shared allowlist
  `CapturedDialogBlockGenerator::ANCESTOR_ATTRIBUTE_PATTERN`, applied by the
  projector, the block converter and the view script alike. It never admits an
  event handler (`on*`) or a URL-bearing attribute (`href`, `src`, ...): the
  capture does not record them and the interpreter never replays them. It also
  excludes Blocks Engine's own `data-blocks-engine-*` namespace, which holds
  the native dialog's state and capture evidence rather than source state. A
  row naming any other attribute is dropped.

  A projected dialog stays a native dialog block even when its trigger has a
  text label and its panel has the shape of a source aria disclosure.
  `core/details` cannot close on Escape, keep `aria-expanded` or replay
  ancestor bindings, so it is chosen only for disclosures that no capture
  runtime drives, where it loses nothing.
  Existing dropdown panels with a resting `html` snapshot retain both observed
  content states as editable blocks. The native wrapper shows opened content
  while open and restores closed content, class and style on close. Reused
  non-dropdown inline panels still retain the capture runtime as noted above.
- **WordPress re-import.** The transformer intentionally recognizes its own
  WordPress output vocabulary, such as `wp-site-blocks` and
  `wp-block-template-part`, when importing that markup again. These are not
  capture signals.
- **Gallery helper.** Frame galleries become native carousels. A src-swap
  gallery (`data-blocks-engine-capture-gallery-sequence` with
  `data-blocks-engine-capture-gallery-slot` images) becomes a native src-swap
  carousel. It starts at index 0, wraps in both directions, sets each slot to
  the sequence image at the current index plus the slot's offset, and removes
  the slot's `srcset`.

**How Blocks Engine verifies them.** A script is a recognized runtime when
it carries a marker attribute and `sha256(trim(textContent))` equals the
published digest for that marker, where `trim` strips spaces, tabs, CR, LF,
NUL and vertical tab at both ends
(`CapturedDialogProjector::isRecognizedRuntimeScript()`). Every retirement
path uses that check: native dialogs projected from captured interactions,
wired dropdowns in a document scope, navigation submenus (with or without an
interaction report) and native galleries.

1. A page that carries a marked script whose body is not recognized keeps
   that runtime and the wiring it drives: Blocks Engine projects no native
   dialog, gallery or submenu replacement on it and retires nothing.
2. Otherwise only recognized scripts are retired, each with a recorded
   replacement proof (`native_runtime_replacements`, carrying the body
   digest).
3. Wired dropdowns in a declared document scope additionally require the
   recognized interpreter itself, and no other executable script (classic or
   module) apart from the native-control helper
   (`data-blocks-engine-capture-native-control-runtime`).

With a recognized interpreter and every trigger/panel binding proven local and
bounded, the disclosures become native dialog blocks and the interpreter is
retired with a recorded replacement. Any mismatch leaves the capture's script
and markup in place. That page then keeps working through the capture's own
runtime and loses no content; it just gets no native replacement.

To check a body, run `php -r 'echo hash("sha256", trim(file_get_contents($argv[1])));' <file>`.
`tests/contract/capture-evidence-vocabulary.php` holds the published
constants to these fixture digests.

### Interaction component contract

`interaction-states.json` has `schema` and `pages`. Each page retains `sourceUrl`,
`viewport`, `capturedAt` and optional route metadata, but carries **only** a
`components` inventory, never a flat interaction inventory. A component has:

- `selector`: source owner selector;
- `kind`: `tabs`, `disclosure`, `dialog`, `listbox`, `carousel`, `menu`, `filter`, `choice-group` or `unsupported`;
- `initial`: the initial observed state id;
- `states`: observed `{ id, html, evidence? }` nodes; probe replay facts belong to `evidence`;
- `transitions`: `{ from, to, trigger: { selector, action: "click" } }` edges;
- `status`: `captured`, `partial` or `unsupported`, with optional `reason`.

Projectors select component kinds and consume state-owned replay facts. They do
not read another trigger inventory. Semantic tabs use observed panel HTML; lazy
panels are sanitized before native tab projection. Semantic carousels use only
observed active slides. Native details retain their authored `open` state.
Unsupported components never materialize hidden content, even if they carry probe
evidence. Partial nodes grant no unobserved states or complete-coverage claim.

A report may hold 1,024 components, 64 per page and 16 MiB expanded. Past those
limits the reader drops components no projector reads (unsupported ones, and
disclosures without `evidence` whose control does not also reveal a captured
collection), then keeps whole pages in report order. Usable components it omits are reported as
`captured_interaction_report_limit_exceeded`. Components shared across identical
markup count too: each reaches every matching page or none, and omissions are
reported as `captured_interaction_shared_limit_exceeded`. Sharing never drops a
component its own page captured. A sidecar over 16 MiB or 500 pages is rejected
whole.

#### Box trees of opened states

A state may name an entry of the report's top-level `stateBoxTrees` table with
`boxTree.ref`. The entry is a box tree whose `source_hash` or
`scriptless_source_hash` digests the state's exact markup (`evidence.dialog.html`,
else the state's `html`), checked before node ids are removed or URLs rebased.
Its node ids are `state-<hash>:n<index>`. An entry with another hash, a page
document's ids, or another entry's id prefix is no evidence, and a table of more
than 1,024 entries is ignored. The output is then the same as without a table.

Verified dialog entries let a neutral wrapper inside the projected dialog fold
under the rules for page content. The dialog's content takes the state's ids
only where it is the same markup, so an unnumbered replay copy qualifies and a
changed one does not. The page's own sidecar names the viewports a proof must
cover: opened boxes count only at a viewport of the same name and size, and one
the state was not observed at is missing. Where the page shows part of the
dialog at rest, the page's observations stand. Without a page sidecar, state
trees have no effect.

This is a breaking, lockstep replacement of the retired flat interaction reader.
Refs Automattic/blocks-engine#3709. This change must ship together with
Automattic/data-liberation-agent#1039.

### Captured disclosure toggles

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-component-disclosure` | attribute on toggle | config index (including `0`), or `clipped-<n>` | Captured non-native disclosure binding. |

`clipped-<n>` marks a button that expands a visible, clipped panel in place. Several
copies share a value: its panel is the only element with the id in `aria-controls`
within their nearest shared ancestor. It stays a native button, and the theme replays
the class change on that panel.

A captured disclosure component with `container` (`add` and `remove` class lists) opens
a concealed panel through a class on the nearest element around the button and the panel.
The theme replays that change and shows the panel with its observed open `display`.

Its presence identifies a bounded disclosure, not
an application-shell runtime target. A single-item native accordion additionally
requires an author accordion container signal; the marker alone is insufficient.
Native details retain their authored open state.

### Device overlay ownership

| Name | Form | Treatment | Meaning |
| --- | --- | --- | --- |
| `data-blocks-engine-capture-device-body` | attribute (flag) on `<script>` | excluded from runtime evidence | Capture-owned device overlay. |
| `data-blocks-engine-capture-device-inline` | attribute (JSON) | retained in render metadata | Per-device inline styles. |
| `data-blocks-engine-capture-device-class` | attribute (JSON) | retained in render metadata | Per-device class tokens. |
| `data-blocks-engine-capture-device-sources` | attribute (flag) on `<picture>` | consumed | The capture wrote the picture's sources: each holds the files one device showed the image from. |

`data-blocks-engine-capture-device-body` marks the capture-owned device overlay
script. Blocks Engine excludes it from author runtime selector evidence; an
unmarked author script selecting the same elements remains runtime evidence.
`data-blocks-engine-capture-device-inline` holds per-device inline styles. Native
blocks retain this attribute through render metadata so the overlay still works.
An entry replaces the element's whole `style` on that device; a device without an
entry keeps it. When source headers and footers are compared across routes, an
entry that repeats the element's own `style` therefore counts as no entry.
`data-blocks-engine-capture-device-class` holds per-device class lists, keyed by
device; the overlay swaps the selected device's tokens in. Native blocks retain
it the same way, and the author rules for those tokens stay in the theme CSS.
A form's layout graph states grid tracks and gaps that those tokens change as
`var(--blocks-engine-device-…,<desktop value>)`; the author rule also declares
that property for its device, so a provider box inside the source box follows it.

`data-blocks-engine-capture-device-sources` marks a `<picture>` the capture put
around an image its devices show from files of their own. The source had a plain
image there, so the picture folds back into it before the page is read: the
image lowers to the same `core/image` as without the picture, also inside a
custom element, with the sources in its render metadata. The sources belong to the
image's `src`: a picture an owner puts in its place shows on every device.

The compiler checks the replayed cascade before lifting values into block styles
or presets. This includes selector matches changed by an ancestor's class swap,
inherited declarations, and reads of custom properties that change on replay.
The compiler carries the parent's resolved context forward for each device.
Values that change stay under source ownership; a descendant's independent
values can still bind to presets.

### Published for downstream importers

Blocks Engine does not read these names. They are available to downstream
importers or published for producers ahead of engine reader support.

| Name | Kind | Value | Meaning |
| ---- | ---- | ----- | ------- |
| `data-blocks-engine-capture-component-disclosure-runtime` | attribute on `<script>` | ignored | Portable non-native disclosure helper. |
| `data-blocks-engine-capture-document-unavailable` | attribute (flag) on `<html>` | ignored | Set at runtime when no captured document applies to the device. |
| `data-blocks-engine-capture-member-login` | attribute | provider `[a-z0-9_-]+` | The link leads to a member login with that provider. |
| `data-blocks-engine-capture-member-login-` | class prefix | `<prefix><provider>`, provider `[a-z0-9_-]+` | Class form of the member-login marker. It survives block conversion, which keeps classes. |

### Collection component nodes

| Attribute | Meaning |
| --- | --- |
| `data-blocks-engine-capture-unsupported` | Unsupported component function. |

The v2 `kind: collection` node carries `collection.members` (stable key, text,
optional URL and source member HTML), observed `states` (id, optional selector /
action / value trigger, ordered member keys), `controls`, `coverage`, `limits`,
and the producer's `replay` capability. The producer's `replay: unsupported`
does not prohibit consumer materialization from complete membership evidence.
`data-blocks-engine-capture-unsupported="collection"` remains an honest loss
marker unless the owning complete node can be projected.

Only captured, complete nodes are admitted. Partial/unsupported evidence and
bounded inventories retain their original tree and a loss finding. Source
member HTML becomes one editable native block tree in first-observed order.
Observed filter values select their exact recorded sets; empty/reset values
restore the union. Search samples do not prove a server predicate: the shared
collection filter runtime instead performs local normalized text search over
editable captured content. This is not a promise to search uncaptured records.
Membership evidence does not record what the source shows when nothing matches,
so no empty state is added: the list is then empty. Typed-search evidence that
captured an empty state (`emptyHtml`) keeps it.

Pagination is removed in favor of the complete captured list. Page probes
prove membership, not stable page boundaries across filter/search states;
therefore no source pagination behavior is invented. The obsolete portable
annotation-only collection filter projector is retired; existing verified
legacy typed-search evidence continues through the canonical collection
projector and the same editable runtime.
