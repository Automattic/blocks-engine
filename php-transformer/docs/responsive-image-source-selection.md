# Authored image source selection

A plain `img` `srcset` outside `<picture>` describes one image at several
resolutions. When its rendered width is known, it lowers to native `core/image`
so the photo stays editable Media Library content. A definite, non-percentage
author height with an `auto` width also makes it known: the width follows the
height and the image's aspect ratio. A percentage height counts only when the
image's parent has a definite height: it states a length height, or it is
absolutely or fixed positioned with both top and bottom insets set. A descriptorless candidate
is the 1x candidate. A density (`x`) family whose `src` is its 1x candidate (or
that has no 1x candidate, so `src` becomes it) renders every density at the
src's own size, so it lowers without a known width. `sizes` without `srcset`
selects nothing, so that image lowers like any plain `img`. Mixed or unparseable
families and other families whose rendered width is unknown keep the existing `responsive-media` block and
`blocks-engine/responsive-media/v1` renderer. In that last case the intrinsic
size depends on the chosen candidate's descriptor (a `w` family renders at its
`sizes` slot, which the src-derived dimensions core adds would override).
For a plain width-descriptor family with different resources, complete
box-tree width observations can supply that otherwise unknown width. The
editable block restates the measured widths through a responsive CSS carrier
and leaves candidate generation to WordPress. It uses a captured `currentSrc`
when it identifies a candidate. Without that evidence, it keeps `src` if it
belongs to the family and no known candidate ratio contradicts it. Otherwise
it uses the largest candidate from a uniform-ratio family, or the largest
candidate matching the observed box ratio when the ratios differ. Missing
viewport or rendition evidence can leave the original `responsive-media`
fallback in place. This exception does not apply to `<picture>` source
selection. If the fallback and all width candidates resolve to one captured
file but candidates have distinct queries, the native image replays the
candidates instead of using observed widths. The queries stay on the resolved
asset URL so the browser can distinguish candidates without additional files.

Capture copies of one image, each tagged with the device it belongs to
(`device-only` / `device-hide`), lower to one native image per copy that carries
its own device visibility. Copies known only by the capture's variant id keep the
`responsive-media` block, because nothing on either image says when it shows.

Art direction in a raster or SVG `<picture>` now lowers natively too: ordered sources
replay the authored viewport switch, including crops, without needing pixel
measurements. Explicit source types must match the fallback image type;
format negotiation and custom-element hosts keep the companion boundary to
avoid changing their existing fallback/host behavior.

WordPress `core/image` serializes a fallback URL and attachment identity, but
not authored `srcset`/`sizes`. Attachment-generated candidates describe file
widths rather than authored descriptors, so the browser would decode different
bytes. The lowered block therefore records
`metadata.blocksEngineImageSelection` = `{src, srcset, sizes, loading}`.
For a picture it additionally records `sources` (ordered objects containing
`media`, `type`, `srcset`, `sizes` when authored), `picture` (the picture's
presentation attributes), and `image` (the leaf's class/style/id). Sources use
the same recursive srcset asset-token binding as the image selection. The
renderer restores `<picture><source …><img …></picture>` inside the saved
figure/link, keeping picture and image presentation on their own boxes.
The site plan installs a `render_block_core/image` filter that restores those
attributes only while the rendered `<img src>` still equals the selection's
`src`. Authored `loading` belongs to the selection: when candidates share a URL,
the first fetch fixes the image's density.

## Producer and consumer responsibilities

- The producer retains the source family, order, descriptors (including absent
  descriptors), `sizes`, authored dimensions, presentation, and URL identity in
  the responsive-media content attribute or the `core/image` selection
  metadata, except when observed widths replace candidate-derived sizing as
  described above. Existing source sanitization applies.
- Artifact asset analysis and plan canonicalization bind each URL through the
  existing asset reference/token mechanism. Fallback attachment metadata alone
  does not replace the family's independent source references.
- The consumer binds each authored raster candidate to its exact captured bytes,
  including the candidates in `core/image` selection metadata, and rebinds the
  selection's `src` together with the image.
  Its shared `SrcsetParser` distinguishes separator commas from URL commas.
  When intake maps a local width family with distinct queries to its own bare
  file path, the parser keeps the candidate queries so attachment binding does
  not collapse browser selection. Source-selection descriptors cannot be applied
  to a promoted larger rendition.
  Core's original-image URL carries the authored bytes when upload processing
  replaces attachment "full" with a scaled image.
- The consumer's existing `wp-image-{id}` editor control owns replacement. A new
  Media Library selection retires the old image/picture source family and `sizes`,
  preserves the authored presentation, and saves the replacement URL and ID. For
  `core/image`, a replaced `src` no longer matches the selection, so core's own
  candidates apply.
- Source asset content hashes and the existing attachment source-asset metadata
  establish exact byte provenance. Occurrence correspondence and independent
  pixel/geometry validation remain downstream responsibilities.

## WordPress/browser acceptance

The disposable Docker runner accepts read-only producer baseline and SSI source
paths. With a checksum-pinned WordPress 7.1 archive:

```sh
BE_EDITOR_WORDPRESS_CORE_ARCHIVE=/path/wordpress71-core.tar.gz \
BE_EDITOR_BASELINE_SOURCE=/path/baseline/php-transformer \
BE_EDITOR_SSI_SOURCE=/path/paired-ssi \
BE_EDITOR_EVIDENCE_DIR=/path/evidence \
bash tools/run-editor-image-acceptance.sh
```

The archive SHA-256 is
`a874a9c66927ba4e21f30dd88b31c1df12f5a25049e81efb4ceab856da43c27b`.
The baseline needs Composer dependencies identical to the candidate's lockfile.
The supplemental test compares source/baseline/candidate at 390, 768 and 1440px,
each at DPR 1 and 2. It records `currentSrc`, exact selected file hashes, decoded
pixel hashes, rendered image screenshots, natural dimensions and geometry for
width, density, descriptorless/comma-URL, image-service and 3840px original-image
families. It also
checks save/reopen, actual Media Library replacement, subsequent frontend
selection, and registered-block validity. Source-URL-to-attachment evidence is
derived from exact existing asset/attachment identities, without changing an
image oracle or perceptual threshold.

`BE_EDITOR_PLUGIN_SOURCE` optionally mounts a read-only baseline plugin while
using the same acceptance harness, to reproduce native editor failures against
the parent source independently of the candidate.
