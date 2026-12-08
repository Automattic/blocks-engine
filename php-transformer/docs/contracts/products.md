# Products collection

## Small and empty controlled listings

Page-owned sort, facet, or result-count controls are commerce evidence for a
qualifying product card, even below the image-only grid repetition threshold.
Uncontrolled image-only grids still require four qualifying cards.

An empty collection with recognized controls can declare a
`generic/product-grids/v1` entity without a `products` collection. Its `items`
is an empty array, its binding anchors the empty-state region, and
`item_template` is absent because there is no card to repeat. Nonempty grids
retain their existing item-template contract.

The corresponding `generic/product-listings/v1` entity keeps its existing
shape: `source_path`, `selector`, `grid_selector`, `controls`, and `bindings`.
`grid_selector` references the empty grid entity; its `items: []` is the empty
item set. The listing's first binding anchors the enclosing region and the
remaining bindings anchor each control. Checkbox facets use the additive
`shape: "checkboxes"` value, including single-option groups and when there are
no cards to partition. Facet keys use the group's own summary, legend, or
associated label, falling back to the final input-name segment; page ancestor
text is never a label. Same-named inputs in sibling device listings remain
separate groups.

Sort selects recognize ordering values independently of localized labels;
`sort`/`order`-named selects also qualify without card-order proof. Known
options retain normalized `order` values (including `oldest` for ascending
creation/date order); unknown options on explicitly named selects retain their
source value and label without inventing an order. Forms entirely owned by
listing controls are not also declared as generic provider forms.

Empty candidates require an empty-state signal, not checkbox controls alone.
They are suppressed when any populated product grid qualifies. Control lookup
includes the nearest landmark but does not cross it, so unrelated promoted
cards outside the collection's landmark do not veto an empty listing. Without
landmarks, the controls' common ancestor bounds the empty collection check.
Search drawers and search regions do not supply collection grids or controls.
A single opaque card block can be retained as a generic item-template field
when its individual product fields cannot be separated.

## Product rows

`generic/products/v1` is the provider-neutral `products` entity collection for
shop imports. Rows retain `name`, `slug`, `regular_price` and existing optional
`description`, `category`, `image`, `sale_price`, `attributes` and source/binding
metadata. Prices are decimal strings. Existing card fields win when JSON-LD
supplies evidence for the same slug; missing commerce fields are filled in.

Caller rows may also carry `categories`, every category name the product
belongs to (`category` is the single shopper-facing one), and `brands`, the
manufacturer or brand names the source publishes for it. Both are lists of
non-empty strings. `category_paths` places those categories in the source's
hierarchy: a list of root-to-leaf category-name trails, one per category the
product is listed in, so same-named categories under different parents stay
distinct.

A grid card that publishes no price ("Price on request") is a product only
when a qualifying priced card of the same grid has the same tag and classes
and the unpriced card shows a digit-free label where that sibling shows its
price, plus its own name, image and detail link. Such a row omits
`regular_price` and carries the captured label as `price_label`; it never
qualifies a grid on its own. A later price (for example from JSON-LD) wins and
consumers ignore the label.

A caller catalog is also product evidence for card recognition. A grid card
that shows a product image and whose name links to a declared product (the
link's route equals a row's `source_route` or `url` path, case-insensitively
and ignoring a trailing `/`, `/index.html` or `.html`; a document-relative
link, or a row without a route, matches the row's slug as its last segment) is
a product card with or without a price or purchase control. Such a card is
strong evidence: a one-card grid qualifies, as with schema.org or a cart
control. Its finding carries `catalog_product: true`, a priceless detected
row omits `regular_price`, and the merged catalog row supplies it. The item
template has slots only for what the card shows. Without a caller catalog,
card recognition is unchanged.

Rows and variant rows may optionally carry `currency`, an uppercase ISO 4217
code matching `/^[A-Z]{3}$/` (for example `PEN`). JSON-LD product and variant
`offers.priceCurrency` maps to this field. Missing currency stays absent; no
currency is inferred from price symbols. Malformed values are dropped with a
`product_currency_invalid` warning diagnostic, leaving the rest of the row intact.

Caller catalogs declared as `entity_collection:products` with schema
`generic/products/v1` merge with detected products that share their source
route (`source_route` or `url` path, case-insensitive, ignoring a trailing `/`
or `/index.html`), falling back to `slug`; the detected row keeps its slug.
Detected rows sharing one source route collapse into one product, keeping the
slug not named from the route's last segment. Caller rows own
`name`, `regular_price`, `sale_price`, `currency`, `description`, `sku`, `image`, `images`, `tags`,
`variants`, `stock_status`, `category`, `categories`, `category_paths`, and `brands` when supplied; detection retains
bindings, compiled detail-page `source_path`/`url`, `whole_page_candidate`,
controls, and presentation graphs. Detected-only rows remain in the collection;
catalog-only rows without compiled evidence stay bindingless. Grids, listings,
carts, and the shop dependency continue to use the merged collection, under the
same runtime entity budgets.

A product can also carry source presentation, independently of its numeric
price and catalog images:

- `price_presentation`: optional `{prefix, suffix}` plain-text affixes around
  one recognized amount. Both strings are present (either may be empty), and
  spacing adjoining the live price is retained. The provider supplies the
  amount and currency. This is not a substitute for `price_label`.
- `gallery`: optional presentation of a recognized detail gallery.
  `images` is the source gallery's ordered list of `{src, alt}` slides, with
  equivalent renditions deduplicated; it does not reorder `image` or the
  catalog `images`. `class_name` and `identity_attributes` (inert `data-*`
  attributes, excluding `data-wp-*`) belong on the gallery root.
  `reset_outer_margin` requests removal of the provider's default outer
  margin. `main_aspect_ratio` is an optional CSS ratio for the main image.
  `thumbnail_hide_query` is an optional simple `(max-width: …px)` media
  condition under which the rail is hidden and the main viewport fills the
  gallery. Omitted facts do not request a provider override.

Repeatable `generic/product-grids/v1` entities carry `collection_layout`:
`wrapper_display: "contents"` and `wrapper_classes` keyed by `collection`,
`items`, and `item`. The adapter assigns these classes to the introduced
collection root (when inside the source grid), list and item boxes, not to the
source grid or repeated card. An inherited collection outside the source grid
keeps that outer box. The plan supplies wrapper CSS and replays source direct
child rules onto the card through either transport without removing markup or
its product classes and interactivity attributes.

Relative images named by a products collection's `image`, `images[].src`,
`gallery.images[].src`, or `variants[].image` are declaration references, even when no compiled HTML or CSS
references them. Like page markup, they resolve against the website root: the
entry document's directory (for example `website/` in a wrapped artifact), then
the artifact root. A catalog factored into a `runtime-entity-manifest/v1`
declaration resolves its rows through `runtime_entity_records` first. The WordPress site plan reuses the existing
asset and reference token and retains a `theme_asset` write (including when a
rendered block also consumes the image). Product rows keep their original paths
for provider resolution; remote URLs are unchanged. Missing, unsafe, non-image,
or otherwise unmaterializable local images produce a
`wordpress_site_plan_product_image_unavailable` diagnostic rather than failing
composition. No asset is invented for an unavailable image.

Schema.org `Product` and `ProductGroup` evidence can additionally supply:

- `translations`: up to eight document-language entries from deduped schema
  Product/ProductGroup pages. Keys are lowercased `<html lang>` tags, never
  inferred from routes or `hreflang`. Each entry retains only differing `name`,
  `description`, `source_path`, and `url`; canonical-language and unlabelled pages
  add no entry. Schema rows and their translations share UTF-8-safe byte limits:
  name/source path 256, description 4096, URL 2048. Selection follows the existing
  deterministic canonical-page ranking. This is evidence only; consumers choose
  how to render it.
- `sku`: URL-decoded merchant SKU. An unlabelled `productGroupID` is not a SKU;
  a group can explicitly publish `sku` or a `productGroupID` PropertyValue
  labelled `sku` by `propertyID` or `name`.
- `images`: ordered `{src, alt}` rows, group images first, then variant images,
  deduplicated by source URL. String and ImageObject images are accepted. Alt
  text uses caption/name, falling back to the product name. `image` remains the
  first schema image (an existing card image still wins on merge). A legacy
  single-image Product does not gain a redundant gallery field.
- `tags`: trimmed, deduplicated keywords from a comma string or list.
- `stock_status`: `instock` for InStock, LimitedAvailability, PreOrder, BackOrder;
  `outofstock` for OutOfStock, SoldOut, Discontinued. Bare names and schema.org
  HTTP/HTTPS URLs are accepted.
- `variants`: ordered `{sku?, regular_price, sale_price?, currency?, stock_status, image?,
  attributes}` rows from `hasVariant` Products. Unknown variant stock defaults
  to `instock`. Attributes use `{key, label, value, value_label}` with slug keys
  and values. Sources are additionalProperty PropertyValue name/value pairs,
  and size/color/material/pattern properties explicitly named in `variesBy`.
  Display names are never parsed as options.

An offer's StrikethroughPrice or ListPrice priceSpecification above its price
supplies `regular_price`, with the offer price in `sale_price`, for Products and
variants alike. A group uses the lowest variant regular price and retains its
own name, description and category.

Variants are emitted only if every child has usable price evidence and at least
one declared attribute, and all attribute combinations are distinct. Otherwise
the group stays a simple product, with the lowest price and gallery, but no
variant SKUs or variants field. A `product_variants_undeclared` warning names the
source path and slug. Child variants are not emitted as standalone products.
