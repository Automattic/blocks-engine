# Result Envelope Contract

Transformer APIs should return a stable result envelope instead of product-specific arrays.

Required top-level keys for successful transformations:

```json
{
  "schema": "blocks-engine/php-transformer/result/v1",
  "status": "success",
  "components": [],
  "block_types": [],
  "source_reports": {
    "conversion_report": {
      "schema": "blocks-engine/php-transformer/conversion-report/v1",
      "source_format": "html"
    }
  },
  "blocks": [],
  "serialized_blocks": "",
  "documents": [],
  "assets": [],
  "diagnostics": [],
  "fallbacks": [],
  "provenance": [],
  "coverage": [],
  "context": {},
  "metrics": {
    "input_bytes": 0,
    "block_count": 0,
    "fallback_count": 0,
    "diagnostic_count": 0,
    "transform_duration_ms": 0.0,
    "output_bytes": 0
  }
}
```

`status` is one of `success`, `success_with_warnings`, or `failed`. Artifact compiler callers should use `source_reports.artifact` for normalized input metadata such as entry path, accepted/rejected file counts, MIME/kind/role counts, and source HTML metrics.

Artifact compiler callers that need a compiled site view should read `source_reports.compiled_site`. It exposes a generic `blocks-engine/php-transformer/compiled-site/v1` report with normalized `pages`, per-page `metadata`, full page `block_markup`, `assets`, `template_parts`, `visual_repair`, and `theme` buckets for stylesheets, scripts, fonts, images, template parts, and generated block types. Product adapters should map from this report plus the top-level `documents` and `assets` arrays instead of depending on product-specific artifact semantics.

Artifact compiler callers that materialize WordPress output should read `source_reports.wordpress_site_plan` through `WordPressSitePlanView`. Its `assets` and `writes` are the complete destination-independent write contract, including canonical target paths, payloads, hashes, runtime loading facts, and asset-reference tokens. Downstream materializers own product-specific routing, upload, and receipt policy. Unsafe SVG text is withheld from writes and reported through diagnostics.

The materialization plan also includes product-neutral `routes`, `navigation_links`, and `menus` rows derived from compiled pages and navigation markup. These rows use source and target fields such as `source_path`, `target_path`, `target_slug`, `title`, `label`, `parent_source_path`, `source_relation`, `order`, and `kind`; they do not assign WordPress post IDs, terms, menu locations, or persistence policy. Product adapters remain responsible for deciding whether and how to create pages, menus, navigation entities, route rewrites, and imported assets.

Transformers may expose `source_reports.conversion_report` as a generic `blocks-engine/php-transformer/conversion-report/v1` projection over the same result envelope. It summarizes fallback diagnostics, source paths/selectors, artifact-local asset references, navigation candidates, presentation-gap signals, and metrics without applying product rewrite, import, routing, or visual-parity policy. For artifact compiles, `source_summary` mirrors canonical materialization counts such as `page_count`, `asset_count`, `route_count`, `navigation_link_count`, and `menu_count` so wrappers can validate report consistency without re-deriving write plans from product-specific assumptions.

`HtmlCompilation` produces a `BlockCompilationOutput` carried by `TransformerResult::blockCompilationOutput`. It owns generated companions, runtime requirements, stylesheet/script and responsive projections, shared-shell block data, source provenance and compiler ownership paths, and the editability/fallback policy inputs required for assembly. Every `HtmlTransformer` result, including an empty or failed result, carries this value; an empty output is distinct from an absent one.

This internal property is omitted from the canonical v1 `toArray()` envelope. `source_reports` remains its compatible serialized projection, while `ArtifactCompiler` reads the required data directly. Runtime DOM contracts and other diagnostic-only evidence remain in `source_reports` because they are not artifact compilation inputs. Optional report reduction is a separate follow-up; required compilation and policy data remain available.

Visual parity runners should exchange `blocks-engine/php-transformer/visual-parity-report/v1` reports and `blocks-engine/php-transformer/visual-parity-fixture/v1` configs. Those contracts are documented in [Visual Parity Report Contract](visual-parity-report.md) and describe source/target render metadata, viewports, screenshot paths, DOM matches, computed-style deltas, optional visual diff metrics, findings, selector evidence, and recommendations without baking in downstream product policy.

`components` contains inspectable component candidates discovered before materialization. `block_types` contains generated block type artifacts promoted from `block.json` roots. Canonical result envelopes must not expose `legacy_mapping`; consumer-owned migration mappers should derive compatibility data at their own boundary.

`blocks` is always a list-shaped array of parsed WordPress block arrays when exposed through `TransformerResult` or `FormatBridge::toBlocks()`. `fallbacks` entries should include stable generic metadata such as `type`, `reason`, `diagnostic_code`, `source_format`, and the preserved source fragment needed by callers to inspect or replay unsupported content.

### Form fallback fields

`html_form_fallback` entries retain `form` (submission metadata), `controls`, `readable_blocks`, preserved `html`, and `binding` plus stable reconciliation identities. The additive top-level `form_intent` field is a structural hint, not proof that a provider can materialize the form:

- `commerce_add_to_cart`: a cart/add action path, hidden item identifier with quantity, or add-to-cart submit semantics.
- `login`: a password control.
- `donation`: a submit control whose text, value, `aria-label`, or `title` names a contribution (donate / donation / give / contribute / contribution), or an action path segment such as `/donate` or `/give`. Amount, fund, and frequency choices plus any custom-amount option stay in `controls` (select `options`, radio `value`/`label`); no separate donation payload is emitted.
- `search`: a GET/default-GET search control, query name, search role, or search action path.
- `filter_sort`: a GET/default-GET form with select controls, after search detection.
- `newsletter`: an email field with subscription submit semantics or action path.
- `contact`: email and message controls.
- `preference`: at least one select, radio, or checkbox choice, no other user-editable input, and no submit control, independent of method, after the existing intent checks. Submit controls are `<button>` elements with submit or missing type and `input[type=submit|image]`. Hidden inputs and ordinary button/reset controls do not disqualify the form. Custom stateful button widgets (`role=radio|checkbox|switch`) keep their existing provider composition and presentation metadata rather than entering this native-choice path. Submit controls disqualify the form even when hidden.
- `unknown`: no supported structural evidence (also the default for findings built without intent).

Preference forms lower to readable blocks plus a bounded runtime island without an `html_form_fallback`. Existing GET/default-GET search and filter/sort classification and native lowering take precedence. Choice-only forms with submit controls, and forms with free-text, email, or other non-choice inputs, retain their existing classification and fallback handling.

Classification uses source semantics, not platform, theme, or vendor class names. Commerce takes precedence, then login, donation, newsletter, contact, and search/filter, so a contact form with a `<select>` and no `method` stays `contact`, and a methodless choice-only donation form is `donation`, not `filter_sort`. Cart forms use the existing `shop` / `commerce_controls` / `commerce_cart_runtime` materialization target and commerce runtime repair metadata, including outside product grids; all other intents retain the legacy `form_provider` target when controls exist. Consumers should inspect intent before offering forms to a contact-form provider, and treat absent intent from older producers as `unknown`. Existing fields, bindings, and rendering remain unchanged; native forms that need no fallback do not acquire one.

A formless purchase region (an `html_commerce_controls_fallback` whose `binding.role` is `commerce_add_to_cart_form`, with no `<form>` owner) has no submission semantics: every `<button>` defaults to `type="submit"` and none submits. Its `controls[]` entry for the recognized cart action carries the additive `purchase_action: true`, so a consumer can tell the cart action apart from quantity stepper buttons and secondary actions (for example "Buy Now") without reading `type` or wording. Exactly one control carries it; older producers omit it.

A keyed cart button can supply a `purchase_action_key` on a grid product or a formless purchase finding. It is the SHA-256 digest of the trimmed `data-add-cart` or `data-add-to-cart` value. The compiler compares these keys across cards and detail pages. When recognition depends on the attribute, `purchase_action_heading` carries the sole page heading in the purchase region to check a product without a declared URL. A key alone does not authorize a purchase.

Native form conversions include search forms (`core/search`) and plain password sign-in forms (`core/loginout` with `displayLoginAsForm: true`). Sign-in admission requires exactly one password input, one text/email username input, an optional single remember-me checkbox, one submit control, and only hidden inputs otherwise. The destination WordPress owns authentication: source actions, field names, hidden submission data, and captured control state are dropped. Registration/sign-up submit semantics, additional passwords or free-text fields, selects, and textareas decline this conversion and retain existing form fallback handling. Surrounding content stays in ordinary blocks; converted sign-in forms emit no fallback or loss finding.

### Declared form copy (`generic/forms/v1`)

Native field labels remain in `controls[].label`. A positional field-wrapper label can name its sole fillable input, select or textarea even when an action button shares the wrapper. An unassociated label immediately preceding a wrapper containing only same-name radios names that choice group through the existing `control_topology.nodes[].group_role: radiogroup` and `group_label`, not through each option's label. A `fieldset` without a legend or role is an implicit `group`: a name it takes from `aria-labelledby` or `aria-label` is published as its `group_label` (`group_role: radiogroup` when it holds one radio question), and `fieldset_semantics` stays `plain_group`. The referenced caption leaves `unrepresented_context` only when the fieldset holds nothing but checkboxes or one radio question; around mixed controls it stays reported. An id repeated by copies of a form resolves inside the element's own form first.

Form copy uses `form.context_before` and `form.context_after`. A `context_after` item with the optional **`after_control_selector`** string is positioned immediately after the `controls[]` entry with that source selector, rather than after the entire form. This additive anchor is necessary for between-control prose; the existing unanchored arrays only express leading and trailing copy. Items retain their text, source selector, RichText and presentation metadata, in source order. `interleaved_context` still signals between-control copy, including successfully positioned copy; it alone is not evidence of loss. Genuinely ambiguous labels remain in `unrepresented_context` and produce `form_field_context_unrepresented`.

`context` contains normalized per-call behavior flags. The stable keys are `strict` and `allow_fallbacks`. Callers may pass these keys at the top level of the options array or under `context`.

`provenance` entries identify the transformer-owned operation and may include caller-supplied `source` and `scope` strings. These fields are generic metadata for wrappers and product integrations; canonical fixtures should avoid downstream package names.

`metrics` is a generic counters/timing envelope for wrappers and observability. Transformers should populate `input_bytes`, `block_count`, `fallback_count`, `diagnostic_count`, `transform_duration_ms`, and `output_bytes` when the values are available without changing conversion behavior. `block_count` counts parsed block arrays recursively when blocks are produced; artifact-only compilers may report `0` until they materialize parsed block arrays. Product-specific compatibility reports should map from this envelope instead of relying on package-specific events.

Callers may ignore keys they do not need. The package should keep these names stable enough for consumers to share contract fixtures while the draft API settles.
