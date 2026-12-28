<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * Turns a listing page's repeated post cards into a core query loop.
 *
 * A listing page that renders one card per post (title, date, excerpt,
 * featured image, read-more link) becomes a `wp:query` whose post template is
 * the first card with each per-post value bound to its core post block. The
 * cards' own excerpts, featured images and literal fields move to the posts as
 * metadata, so the loop renders what the source showed.
 *
 * One instance serves one site plan run; it records the projected markup
 * around every listing or related-section loop for the stylesheet that
 * presents them.
 */
final class ListingQueryLoops
{
    private const GEOMETRY_CLASS = '/(?<![\w-])be-inline-geometry-[0-9a-f]{16}(?:-[0-9a-f]{16})?(?![\w-])/';

    /** Blocks a source can set a card's summary in. */
    private const SUMMARY_BLOCKS = array('paragraph', 'preformatted', 'code', 'verse');

    /** @var list<string> */
    private array $queryContainers = array();

    /** Where stylesheets place each card; none known until the shells are settled. */
    private ?ListingCardPlacement $cardPlacement = null;

    /** @var array<string,string> Authored card excerpts by post source path. */
    private array $authoredExcerpts = array();
    /** @var array<string,string> Card excerpts of posts shown only on numbered pages, by post source path. */
    private array $foldedExcerpts = array();
    /** @var array<string,string> Proven author names by post source path. */
    private array $authors = array();
    /** @var array<string,array<string,true>> Card texts each post shows on several listings, by post source path. */
    private array $listedSummaries = array();
    /** @var array<string,bool|string> What a listing's cards prove about each unlinked picture block, see learnCardPictures(). */
    private array $cardPictures = array();
    /** @var array<string,list<array{href:string,text:string}>> Listing anchors by markup hash. */
    private array $anchorsByMarkup = array();

    /** Date forms proven by the cards of the template being built. */
    private ?PostBylineDates $cardDates = null;

    /** Whether the card being templated prints its post's own summary. */
    private bool $cardShowsSummary = false;

    /** @var \WeakMap<\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex, array<string,true>> Every block of a post is compared with its leaves. */
    private \WeakMap $leafTextsByIndex;

    /**
     * @param string $sourceOrigin The source site's origin, so absolute links to it count as routes.
     * @param \Closure(string):string $chromeIdentity The site plan's shared chrome identity of a block.
     */
    public function __construct(private readonly string $sourceOrigin, private readonly \Closure $chromeIdentity, private readonly ?\Closure $recordFinding = null)
    {
        $this->leafTextsByIndex = new \WeakMap();
    }

    /** @var array<string,string> Asset token of the picture each class paints. */
    private array $classBackgrounds = array();

    /** @param array<string,string> $classBackgrounds */
    public function useClassBackgrounds(array $classBackgrounds): void
    {
        $this->classBackgrounds = $classBackgrounds;
    }

    /** @var array<string,string> Asset paths by token. */
    private array $assetPaths = array();

    /** @param array<int,array<string,mixed>> $assets */
    public function useAssetPaths(array $assets): void
    {
        $this->assetPaths = array_filter(array_column($assets, 'source_path', 'token'), is_string(...));
    }

    public function useCardPlacement(ListingCardPlacement $cardPlacement): void
    {
        $this->cardPlacement = $cardPlacement;
    }

    /**
     * Projected markup around each query loop materialized so far: the
     * query and the source container it replaced the cards in.
     *
     * @return list<string>
     */
    public function queryContainers(): array
    {
        return $this->queryContainers;
    }

    /** Register projected markup containing a query and its source container. */
    public function registerQueryContainer(string $markup): void
    {
        $this->queryContainers[] = $markup;
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,list<string>> $foldedListingRoutes Captured numbered routes by owning source.
     * @param array<string,list<string>> $foldedListingMarkup Captured numbered pages' markup by owning source.
     * @param bool $postChromeSettled Whether shared shells and article chrome
     *        have been factored out, so post content is final.
     * @return array<int,array<string,mixed>>
     */
    public function materialize(array $pages, array $runtimeDeclarations = array(), array $taxonomyEntities = array(), bool $postChromeSettled = false, array $foldedListingRoutes = array(), array $foldedListingMarkup = array()): array
    {
        $postsByParent = array();
        $postsByArchive = array();
        $excerpts = array();
        $featuredImages = array();
        $postMeta = array();
        $bindingsBySource = array();
        foreach ($runtimeDeclarations as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
            $source = $binding['source_path'] ?? null;
            $search = $binding['search_block_markup'] ?? null;
            if (is_string($source) && is_string($search) && '' !== $search) $bindingsBySource[$source][] = $search;
        }
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || !is_string($page['route']['path'] ?? null)) {
                continue;
            }
            $postsByParent[PageRoute::parent($page['route']['path'])][] = $page;
        }
        $pagesBySource = array_column($pages, null, 'source_path');
        $sections = TaxonomyProjection::sections($pages, $taxonomyEntities, $this->sourceOrigin);
        // Native archives inherit their own query or stay as captured; they
        // are never a section's fixed listing.
        $archiveSources = array();
        $this->authors = array();
        foreach ($taxonomyEntities as $entity) {
            if ('author' === $entity['kind']) $this->authors += array_fill_keys($entity['membership_source_paths'], (string) $entity['name']);
            $source = $entity['archive']['source_path'] ?? null;
            if (null === $source) continue;
            $archiveSources[$source] = true;
            if ('date' === $entity['kind']) {
                $postsByArchive[$source] = array_values(array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null) && DateArchives::includesPost($entity['archive']['query'], $page)));
            } else {
                foreach ($entity['membership_source_paths'] as $sourcePath) if (isset($pagesBySource[$sourcePath])) $postsByArchive[$source][] = $pagesBySource[$sourcePath];
            }
        }
        $candidates = array();
        foreach ($pages as $index => $page) {
            if (isset($archiveSources[$page['source_path']]) || count($postsByParent) < 2) $candidates[] = array($index, null);
            else foreach ($sections as $route => $entity) $candidates[] = array($index, $route);
        }
        $this->collectListedSummaries($pages, array_merge(...array_values($postsByParent)));
        foreach ($candidates as [$index, $sectionRoute]) {
            $page = &$pages[$index];
            if ('page' !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || !is_string($page['route']['path'] ?? null)) {
                continue;
            }
            $posts = $postsByArchive[$page['source_path']] ?? ($postsByParent[$sectionRoute ?? $page['route']['path']] ?? array());
            // A listing can page through posts that live in another folder
            // (`/journal/` listing `/notes/...`). It lists every post when it
            // and its numbered captures, if any, show each post exactly once.
            if (array() === $posts && null === $sectionRoute && is_string($page['canonical_block_markup'] ?? null)) {
                $posts = $this->pagedPostsListing($page['canonical_block_markup'], $foldedListingMarkup[$page['source_path']] ?? array(), array_merge(...array_values($postsByParent)));
            }
            $isArchive = isset($postsByArchive[$page['source_path']]);
            $minimumCards = $isArchive ? 1 : 2;
            if (count($posts) < $minimumCards || !is_string($page['canonical_block_markup'] ?? null) || (null === $sectionRoute && str_contains($page['canonical_block_markup'], '<!-- wp:query'))) {
                continue;
            }
            $sourceListingMarkup = $page['canonical_block_markup'];
            $fields = array();
            $listingIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($sourceListingMarkup);
            $matchedCards = $this->cardRanges($listingIndex, $posts, $minimumCards);
            // The loop also renders the posts that only a numbered page lists.
            $captures = array(array($sourceListingMarkup, $matchedCards ?? array()));
            foreach ($foldedListingMarkup[$page['source_path']] ?? array() as $capture) $captures[] = array($capture, $this->cardRanges(new BlockMarkupIndex($capture), $posts, 1) ?? array());
            $this->learnCardPictures($captures);
            $decline = function (string $reason) use ($page, $isArchive, $matchedCards, $postChromeSettled): void {
                if (!$postChromeSettled || (!$isArchive && null === $matchedCards) || null === $this->recordFinding) return;
                ($this->recordFinding)(array('code' => 'wordpress_site_plan_listing_query_declined', 'source_path' => $page['source_path'], 'reason_code' => $reason, 'message' => 'Listing query declined: ' . $reason . '.'));
            };
            if (null !== $sectionRoute) {
                $cards = $matchedCards;
                if (null === $cards || count($cards) !== count($posts)) { $decline('incomplete_section_cards'); continue; }
                $previous = null;
                foreach ($cards as $cardIndex => $card) {
                    if ($cardIndex > 0) {
                        $last = $cards[$cardIndex - 1];
                        $gap = substr($sourceListingMarkup, $last['offset'] + $last['length'], $card['offset'] - $last['offset'] - $last['length']);
                        // Do not consume an interleaved curated card or other live content.
                        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($gap))->topLevel() as $range) if (!in_array(PostBlocks::sourceBlockName(substr($gap, $range['offset'], $range['length'])), array('separator', 'spacer'), true)) { $decline('interleaved_content'); continue 3; }
                    }
                    $date = $card['post']['publication_timestamp'] ?? null;
                    if (!is_string($date) || (null !== $previous && $date > $previous)) { $decline('unproven_date_order'); continue 2; }
                    $previous = $date;
                }
            }
            $consumedMenus = array();
            $showsAll = null === $sectionRoute && '/' !== $page['route']['path'];
            $failure = null;
            $foldedCards = null === $matchedCards || null !== $sectionRoute ? array() : $this->foldedCards($listingIndex, $matchedCards, $posts, $foldedListingMarkup[$page['source_path']] ?? array());
            $replaced = $this->replaceMarkup($sourceListingMarkup, $posts, $fields, $isArchive, null !== $sectionRoute ? $sections[$sectionRoute]['slug'] : null, $foldedListingRoutes[$page['source_path']] ?? array(), $consumedMenus, failure: $failure, foldedCards: $foldedCards, showsAll: $showsAll);
            // A page can list the same posts again (a "most recent" scroller
            // beside the main list); each further list becomes its own loop.
            $listedTexts = array();
            foreach ($matchedCards ?? array() as $card) $listedTexts[$card['route']] = self::leafTextSet(substr($sourceListingMarkup, $card['offset'], $card['length']));
            for ($next = $replaced; null !== $next && null === $sectionRoute;) {
                $next = $this->replaceMarkup($next, $posts, $fields, $isArchive, null, $foldedListingRoutes[$page['source_path']] ?? array(), $consumedMenus, true, listed: $listedTexts, showsAll: $showsAll);
                if (null !== $next && $next !== $replaced) $replaced = $next; else break;
            }
            if (null === $replaced || $replaced === $sourceListingMarkup) {
                $decline('unsafe_card_template:' . ($failure ?? 'card_ranges'));
                continue;
            }
            // Replacing an archive widget is not evidence that the cards
            // converted. Keep the widget improvement but report the decline.
            if ($isArchive && !str_contains($replaced, '<!-- wp:query ')) {
                $decline('unsafe_card_template:' . ($failure ?? 'card_ranges'));
            }
            // A card that renders post content repeats whatever chrome the posts
            // still own. When a post still carries a block the listing page
            // already renders around its cards (a banner, sidebar or comment
            // form that could not move to the single template), every listing
            // item would repeat it, so the listing stays as captured.
            if ($postChromeSettled && substr_count($replaced, '<!-- wp:post-content') > substr_count($sourceListingMarkup, '<!-- wp:post-content')
                && $this->postsRepeatChrome($listingIndex, $posts, $matchedCards ?? array())
            ) {
                $decline('repeated_post_chrome');
                continue;
            }
            // A template cannot replace a source region that owns a live entity.
            foreach ($bindingsBySource[$page['source_path']] ?? array() as $anchor) {
                if (substr_count($replaced, $anchor) !== substr_count($page['canonical_block_markup'], $anchor)) { $decline('live_entity_binding'); continue 2; }
            }
            // The query loop repeats the first card. A card menu the loop does
            // not render would be lost, so the listing stays as captured.
            if (array() !== array_diff_key(NavigationEntityProjection::renderedMenus($page['canonical_block_markup']), NavigationEntityProjection::renderedMenus($replaced), $consumedMenus)) { $decline('card_menu_loss'); continue; }
            $page['canonical_block_markup'] = $replaced;
            $page['content_hash'] = WordPressSitePlan::contentHash($replaced);
            $cards = $matchedCards ?? array();
            $this->registerQueryContainer($replaced);
            if (str_contains($replaced, '<!-- wp:post-featured-image')) {
                foreach ($captures as $position => [$capture, $captureCards]) foreach ($captureCards as $card) {
                    $image = $this->cardFeaturedImage(substr($capture, $card['offset'], $card['length']), $card['post'], $card['route']);
                    if (null === $image) continue;
                    $image = $this->wholePicture($image, $card['post']);
                    if (0 === $position) $featuredImages[$card['post']['source_path']] = $image;
                    else $featuredImages[$card['post']['source_path']] ??= $image;
                }
            }
            foreach ($fields as $source => $values) $postMeta[$source] = ($postMeta[$source] ?? array()) + $values;
            foreach (array_merge($cards, $foldedCards) as $card) {
                $cardMarkup = $card['markup'] ?? substr($sourceListingMarkup, $card['offset'], $card['length']);
                $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup);
                if (str_contains($replaced, 'blocks-engine-listing-background')) {
                    foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']))->ranges() as $leadRange) {
                        $lead = substr($card['post']['canonical_block_markup'], $leadRange['offset'], $leadRange['length']);
                        if ('image' !== PostBlocks::sourceBlockName($lead)) continue;
                        $image = PostBlocks::leadImage($lead);
                        if (null !== $image) $featuredImages[$card['post']['source_path']] = $image;
                        break;
                    }
                }
                $description = ListingExcerptProjection::description($card['post']);
                if (null === $description) continue;
                foreach ($cardIndex->ranges() as $leaf) {
                    $slice = substr($cardMarkup, $leaf['offset'], $leaf['length']);
                    if ('paragraph' === PostBlocks::sourceBlockName($slice) && ListingExcerptProjection::matches($slice, $card['post'])) { $excerpts[$card['post']['source_path']] = $description; break; }
                }
            }
        }
        unset($page);
        $excerpts = $this->authoredExcerpts + $this->foldedExcerpts + $excerpts;
        foreach (array_diff_key($this->foldedExcerpts, $this->authoredExcerpts) as $source => $text) {
            if ($text !== (ListingExcerptProjection::declaredDescription($pagesBySource[$source]) ?? ListingExcerptProjection::description($pagesBySource[$source]))) $postMeta[$source][ListingExcerptProjection::META_KEY] = $text;
        }
        foreach ($pages as &$page) if (isset($excerpts[$page['source_path']])) $page['metadata']['excerpt'] = $excerpts[$page['source_path']];
        unset($page);
        foreach ($pages as &$page) if (isset($featuredImages[$page['source_path']]) && !isset($page['metadata']['featured_image'])) $page['metadata']['featured_image'] = $featuredImages[$page['source_path']];
        unset($page);
        foreach ($pages as &$page) if (isset($postMeta[$page['source_path']])) $page['metadata']['post_meta'] = ($page['metadata']['post_meta'] ?? array()) + $postMeta[$page['source_path']];
        unset($page);
        return $pages;
    }

    /**
     * Unlinked card text that a post shows on more than one page is that
     * post's own: a summary written for its listings even when the post page
     * never shows it (two posts may share one). Any page that renders the
     * post's card counts, whether or not it becomes a listing itself.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $posts
     */
    private function collectListedSummaries(array $pages, array $posts): void
    {
        $shown = array();
        foreach (array() === $posts ? array() : $pages as $page) {
            if ('page' !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || !is_string($page['canonical_block_markup'] ?? null)) continue;
            $markup = $page['canonical_block_markup'];
            foreach ($this->cardRanges(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), $posts, 1) ?? array() as $card) {
                $cardMarkup = substr($markup, $card['offset'], $card['length']);
                $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup);
                foreach ($cardIndex->ranges() as $range) {
                    if (array() !== $cardIndex->children($range)) continue;
                    $leaf = substr($cardMarkup, $range['offset'], $range['length']);
                    $text = ListingExcerptProjection::text($leaf);
                    if ('' !== $text && array() === $this->anchors($leaf)) $shown[$text][$card['post']['source_path']][$page['source_path']] = true;
                }
            }
        }
        foreach ($shown as $text => $shownBy) foreach ($shownBy as $source => $shownOn) {
            if (count($shownOn) > 1) $this->listedSummaries[(string) $source][(string) $text] = true;
        }
    }

    /**
     * The cards on a listing's numbered pages of posts its first page does not
     * show: the blocks of the first page's card kind that link to one listed
     * post only. A wrapper of a lone card can qualify beside the card itself;
     * the card template's alignment tells them apart.
     *
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     * @param array<int,array<string,mixed>> $posts
     * @param list<string> $captures
     * @return list<array{markup:string,offset:int,length:int,route:string,post:array<string,mixed>}>
     */
    private function foldedCards(BlockMarkupIndex $index, array $cards, array $posts, array $captures): array
    {
        if (array() === $captures) return array();
        $kind = static fn(string $slice): array => array(PostBlocks::sourceBlockName($slice), PostBlocks::sourceAttributes($slice)['tagName'] ?? null);
        $roots = array_map(static fn(array $card): string => substr($index->markup, $card['offset'], $card['length']), $cards);
        $classes = 1 === count($roots) ? array() : array_filter(array_intersect(...array_map(self::blockClasses(...), $roots)), static fn(string $class): bool => !preg_match('/^(?:blocks-engine-|be-)/', $class));
        $routes = array();
        foreach ($posts as $post) if (is_string($post['route']['path'] ?? null)) $routes[$post['route']['path']] = $post;
        $shown = array_fill_keys(array_column($cards, 'route'), true);
        $cardKind = $kind($roots[0]);
        $folded = array();
        foreach ($captures as $capture) {
            foreach ((new BlockMarkupIndex($capture))->ranges() as $range) {
                $slice = substr($capture, $range['offset'], $range['length']);
                if ($kind($slice) !== $cardKind || array_diff($classes, self::blockClasses($slice))) continue;
                $linked = array();
                foreach ($this->anchors($slice) as $anchor) $linked += array_intersect_key(array_flip(self::routeKeys($anchor['href'])), $routes);
                $route = (string) array_key_first($linked);
                if (1 !== count($linked) || isset($shown[$route])) continue;
                $folded[] = array('markup' => $slice, 'offset' => 0, 'length' => $range['length'], 'route' => $route, 'post' => $routes[$route]);
            }
        }
        return $folded;
    }

    /**
     * All posts when a listing and its numbered captures, a full page each but
     * the last, show every post exactly once; else none.
     *
     * @param list<string> $captures
     * @param array<int,array<string,mixed>> $posts
     * @return array<int,array<string,mixed>>
     */
    private function pagedPostsListing(string $markup, array $captures, array $posts): array
    {
        $listed = array();
        foreach (array_merge(array($markup), $captures) as $pageMarkup) {
            $cards = $this->cardRanges(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($pageMarkup), $posts, 1);
            if (null === $cards) return array();
            $listed[] = array_column($cards, 'route');
        }
        $perPage = count($listed[0]);
        $routes = array_merge(...$listed);
        $sizes = array_map('count', $listed);
        sort($sizes);
        if ($perPage < 2 || count($routes) !== count($posts) || count(array_unique($routes)) !== count($posts) || $sizes[0] !== count($posts) - $perPage * (count($listed) - 1) || max($sizes) !== $perPage) return array();
        return $posts;
    }

    /**
     * Extract the authored image for a card projected as core/post-featured-image.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>|null
     */
    public function cardFeaturedImage(string $markup, array $post, string $route): ?array
    {
        $slice = $this->cardFeaturedImageSlice($markup, $post, $route);
        if (null !== $slice) return PostBlocks::leadImage($slice);
        $picture = $this->pictureBox($markup);
        return null === $picture ? null : array('asset_token' => $picture['asset_token'], 'alt' => '');
    }

    /**
     * Tell the thumbnail from decoration by what the cards show together at
     * the same place; one card alone cannot tell. Records, by image block:
     * true for the thumbnail, the block to repeat for a picture every card
     * shares, and false for any other picture beside a proven thumbnail.
     *
     * The thumbnail is the place where most cards show a picture of their
     * own (posts may reuse one) and more so than at any other place. A card
     * that links a picture to its post already names its thumbnail.
     *
     * @param list<array{string,array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}>}> $captures
     */
    private function learnCardPictures(array $captures): void
    {
        $places = array();
        $linked = false;
        foreach ($captures as [$markup, $cards]) foreach ($cards as $card) {
            $slice = substr($markup, $card['offset'], $card['length']);
            // Every image of a card that is one link is already its post's.
            if (str_contains($slice, '"tagName":"a"') || self::isStretchedLinkCard((string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''))) return;
            $index = new BlockMarkupIndex($slice);
            $alike = array();
            foreach ($index->ranges() as $range) {
                $leaf = substr($slice, $range['offset'], $range['length']);
                if (array() !== $index->children($range) || (!self::isResponsiveMedia($leaf) && 'image' !== PostBlocks::sourceBlockName($leaf)) || null === ($image = PostBlocks::leadImage($leaf))) continue;
                if (array() !== $this->anchors($leaf)) {
                    $linked = $linked || $this->linksOnlyToRoute($leaf, $card['route']);
                    continue;
                }
                // Numbered, lazy-loading and engine classes differ between cards of one design.
                $place = implode(' ', preg_grep('/^(?:$|blocks-engine-|be-|has-|is-)|lazy|-\d+$/i', self::blockClasses($leaf), PREG_GREP_INVERT) ?: array());
                $alike[$place] = ($alike[$place] ?? 0) + 1;
                $places[$place . '#' . $alike[$place]][] = array('leaf' => $leaf, 'picture' => (string) PostBlocks::imageIdentity($image), 'alt' => $image['alt']);
            }
        }
        $known = $own = array();
        foreach ($places as $place => $shown) {
            if (count($shown) < 2) continue;
            $uses = array_count_values(array_column($shown, 'picture'));
            $own[$place] = count(array_keys($uses, 1, true)) / count($shown);
            // The page's first image alone states a loading priority; repeat a later one.
            if (1 === count($uses) && 1 === count(array_unique(array_column($shown, 'alt')))) $known += array_fill_keys(array_column($shown, 'leaf'), $shown[1]['leaf']);
        }
        arsort($own);
        $thumbnail = array_key_first($own);
        [$most, $next] = array_values($own) + array(0, 0);
        if (!$linked && $most > 0.5 && $most > $next) {
            $known += array_fill_keys(array_column($places[$thumbnail], 'leaf'), true);
            foreach ($places as $shown) $known += array_fill_keys(array_column($shown, 'leaf'), false);
        }
        $this->cardPictures = $known + $this->cardPictures;
    }

    private static function isResponsiveMedia(string $slice): bool
    {
        return 1 === preg_match('~^<!-- wp:[a-z0-9-]+/responsive-media\b~', $slice);
    }

    /**
     * Whether each card shows a picture no other card shows. A picture several
     * cards share is decoration, and one card alone cannot tell the two apart.
     *
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function showOwnPictures(string $markup, array $cards): bool
    {
        $pictures = array();
        foreach ($cards as $card) {
            $picture = $this->pictureBox(substr($markup, $card['offset'], $card['length']));
            if (null === $picture || isset($pictures[$picture['asset_token']])) return false;
            $pictures[$picture['asset_token']] = true;
        }
        return count($pictures) > 1;
    }

    /**
     * The card's one empty box that a class of its own paints with a picture,
     * and that box with the post's featured image in the picture's place.
     *
     * @return array{offset:int,asset_token:string,template:string}|null
     */
    private function pictureBox(string $card): ?array
    {
        if (array() === $this->classBackgrounds || preg_match('/<(?:img|video|picture|iframe)\b/i', $card)) return null;
        $index = new BlockMarkupIndex($card);
        $box = null;
        foreach ($index->ranges() as $range) {
            $slice = substr($card, $range['offset'], $range['length']);
            $classes = preg_split('/\s+/', (string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $painted = array_values(array_filter($classes, fn(string $class): bool => isset($this->classBackgrounds[$class])));
            if (array() === $painted) continue;
            if (null !== $box || 1 !== count($painted) || 'group' !== PostBlocks::sourceBlockName($slice) || array() !== $index->children($range)) return null;
            $attrs = PostBlocks::sourceAttributes($slice);
            $class = implode(' ', array_diff($classes, $painted)) . ' blocks-engine-listing-card';
            $attrs['className'] = trim($class);
            // Only the class differs from the saved box: keep its tag and styles.
            $open = strpos($slice, '-->') + 3;
            $html = preg_replace('/(?<![\w-])' . preg_quote($painted[0], '/') . '(?![\w-])/', 'blocks-engine-listing-card', substr($slice, $open)) ?? '';
            $close = strrpos($html, '</');
            if (false === $close) return null;
            $box = array(
                'offset' => $range['offset'],
                'asset_token' => $this->classBackgrounds[$painted[0]],
                'template' => '<!-- wp:group ' . BlockAttributes::encode($attrs) . ' -->' . substr($html, 0, $close) . '<!-- wp:post-featured-image {"className":"blocks-engine-listing-background"} /-->' . substr($html, $close),
            );
        }
        return $box;
    }

    /**
     * The card block projected as core/post-featured-image.
     *
     * @param array<string,mixed> $post
     */
    private function cardFeaturedImageSlice(string $markup, array $post, string $route): ?string
    {
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($post['canonical_block_markup']);
        foreach ($index->ranges() as $leaf) {
            $slice = substr($markup, $leaf['offset'], $leaf['length']);
            if (array() === $index->children($leaf) && null !== $this->cardImageSlot($index, $leaf, $route)) return $slice;
            if ('featured-image' !== $this->classifyCardBlock($slice, $post, $route, $postIndex) && !('image' === PostBlocks::sourceBlockName($slice) && (str_contains($markup, '"wrappers"') || self::isStretchedLinkCard((string) (PostBlocks::sourceAttributes($markup)['className'] ?? ''))))) continue;
            return $slice;
        }
        return null;
    }

    /**
     * A captured single image, optionally inside a one-child presentation box.
     * A responsive image, an image linked to this post or the thumbnail the
     * listing's cards prove together can supply the slot; other media and
     * mixed-content boxes are not optional.
     *
     * @param array{offset:int,length:int} $range
     */
    private function cardImageSlot(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $range, string $route): ?string
    {
        $slice = substr($index->markup, $range['offset'], $range['length']);
        $children = $index->children($range);
        if (array() === $children) {
            $known = $this->cardPictures[$slice] ?? null;
            if (null !== $known && true !== $known) return null;
            $links = $this->anchors($slice);
            if (!self::isResponsiveMedia($slice) && ('image' !== PostBlocks::sourceBlockName($slice) || (array() === $links && true !== $known && !isset(PostBlocks::sourceAttributes($slice)['metadata']['blocksEngineImageSelection'])))) return null;
            if (!$this->linksOnlyToRoute($slice, $route)) return null;
            if (null === PostBlocks::leadImage($slice)) return null;
            return PostBlocks::featuredImage($slice, array() !== $links);
        }
        if (1 !== count($children) || 'group' !== PostBlocks::sourceBlockName($slice)) return null;
        $child = $children[0];
        $relative = $child['offset'] - $range['offset'];
        $box = substr_replace($slice, '', $relative, $child['length']);
        if ('' !== ListingExcerptProjection::text($box) || preg_match('/<(?:a|img|svg|video|audio|iframe|button|input)\b/i', $box)) return null;
        $image = $this->cardImageSlot($index, $child, $route);
        return null === $image ? null : substr_replace($slice, $image, $relative, $child['length']);
    }

    /**
     * What identifies a box holding one image and nothing else, linked
     * elsewhere than to the card's post (an author's photo): its image and
     * link. Null for anything else.
     */
    private function linkedPicture(string $slice, string $route): ?string
    {
        if (1 !== substr_count($slice, '<!-- wp:image ') || preg_match('/<!-- wp:(?!image |group )/', $slice) || '' !== ListingExcerptProjection::text($slice)) return null;
        $image = PostBlocks::leadImage($slice);
        $links = array_values(array_unique(array_column($this->anchors($slice), 'href')));
        if (null === $image || 1 !== count($links) || in_array($route, self::routeKeys($links[0]), true)) return null;
        return serialize(array($image['asset_token'] ?? $image['source_url'] ?? '', $links[0]));
    }

    /**
     * Every post renders its own image in the card box the source reserved.
     * When every card image states the same box ratio, the template's
     * featured image keeps that box and covers it; otherwise it is unchanged.
     *
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function withCardImageRatio(string $template, string $markup, array $cards): string
    {
        if (!str_contains($template, '<!-- wp:post-featured-image')) return $template;
        $ratio = null;
        foreach ($cards as $card) {
            $slice = $this->cardFeaturedImageSlice(substr($markup, $card['offset'], $card['length']), $card['post'], $card['route']);
            $cardRatio = null === $slice ? null : PostBlocks::intrinsicRatio($slice);
            if (null === $cardRatio || (null !== $ratio && $ratio !== $cardRatio)) return $template;
            $ratio = $cardRatio;
        }
        if (null === $ratio) return $template;
        return (string) preg_replace_callback('/<!-- wp:post-featured-image (\{.*?\}) \/-->/s', static function (array $match) use ($ratio): string {
            $attrs = BlockAttributes::decodeComment('wp:post-featured-image ' . $match[1]);
            if (!is_array($attrs) || isset($attrs['aspectRatio']) || isset($attrs['height'])) return $match[0];
            $attrs['aspectRatio'] = $ratio;
            $attrs['scale'] = 'cover';
            return '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->';
        }, $template);
    }

    /**
     * A block named after one card's post does not name the loop's block.
     *
     * @param list<array<string,mixed>> $cards
     */
    private static function withoutPostNames(string $template, string $markup, array $cards): string
    {
        $pattern = '/,?"name":"((?:[^"\\\\]|\\\\.)*)"/';
        $shared = null;
        foreach ($cards as $card) {
            preg_match_all($pattern, substr($markup, $card['offset'], $card['length']), $names);
            $shared = null === $shared ? array_flip($names[1]) : array_intersect_key($shared, array_flip($names[1]));
        }
        if (count($cards) < 2) return $template;
        return (string) preg_replace_callback('/<!-- wp:([a-z][a-z0-9_\/-]*) (\{.*?\})( \/)? -->/s', static function (array $match) use ($pattern, $shared): string {
            if (!str_contains($match[2], '"metadata":{') || !preg_match($pattern, $match[2], $name) || isset($shared[$name[1]])) return $match[0];
            $attrs = BlockAttributes::decodeComment('wp:' . $match[1] . ' ' . $match[2]);
            if (!is_string($attrs['metadata']['name'] ?? null)) return $match[0];
            unset($attrs['metadata']['name']);
            if (array() === $attrs['metadata']) unset($attrs['metadata']);
            return '<!-- wp:' . $match[1] . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . ($match[3] ?? '') . ' -->';
        }, $template);
    }

    /**
     * A list can space its cards with a class that its first or its last card
     * lacks. The loop repeats that class, and the card at that edge drops it.
     *
     * @param list<array<string,mixed>> $cards
     */
    private static function withEdgeCardClasses(string $template, string $markup, array $cards): string
    {
        // Two cards do not tell a class of the edge from one of the post.
        if (count($cards) < 3) return $template;
        $holders = array();
        foreach ($cards as $position => $card) foreach (self::blocksByPath(substr($markup, $card['offset'], $card['length'])) as $path => $block) {
            foreach ($block['classes'] as $class) $holders[$path . ' ' . $block['name']][$class][$position] = true;
        }
        $edits = array();
        foreach (self::blocksByPath($template) as $path => $block) {
            if ('' === $block['name'] || str_contains($block['name'], ':')) continue;
            $edges = array();
            foreach ($holders[$path . ' ' . $block['name']] ?? array() as $class => $positions) {
                $class = (string) $class;
                if (count($positions) !== count($cards) - 1 || str_starts_with($class, 'be-') || str_starts_with($class, 'blocks-engine-')) continue;
                $edge = !isset($positions[0]) ? 'first' : (!isset($positions[count($cards) - 1]) ? 'last' : null);
                if (null !== $edge) $edges[$class] = $edge;
            }
            // The same blocks stand at a path only while the cards share classes there.
            if (array() !== $edges && array() !== array_filter($holders[$path . ' ' . $block['name']], static fn(array $positions, int|string $class): bool => count($positions) === count($cards) && in_array((string) $class, $block['classes'], true), ARRAY_FILTER_USE_BOTH)) $edits[$block['offset']] = array($edges, $block['classes']);
        }
        krsort($edits);
        foreach ($edits as $offset => [$edges, $classes]) {
            $added = array_values(array_diff(array_map('strval', array_keys($edges)), $classes));
            $block = preg_replace_callback('/^(<!-- (wp:[a-z][a-z0-9_\/-]*) )(\{.*?\})( -->\s*<[a-z][^>]*? class=")([^"]*)/s', static function (array $match) use ($edges, $added): string {
                $attrs = BlockAttributes::decodeComment($match[2] . ' ' . $match[3]);
                if (!is_array($attrs)) return $match[0];
                $attrs['className'] = implode(' ', array(...preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array(), ...$added));
                $attrs['metadata']['blocksEngineEdgeCardClasses'] = $edges;
                return $match[1] . BlockAttributes::encode($attrs) . $match[4] . implode(' ', array($match[5], ...$added));
            }, substr($template, $offset)) ?? substr($template, $offset);
            $template = substr($template, 0, $offset) . $block;
        }
        return $template;
    }

    /** @return array<string,array{name:string,offset:int,classes:list<string>}> Blocks by their place in the tree. */
    private static function blocksByPath(string $markup): array
    {
        $index = new BlockMarkupIndex($markup);
        $paths = $children = $blocks = array();
        foreach ($index->ranges() as $range) {
            $parent = $index->parent($range);
            $parentPath = null === $parent ? '' : $paths[$parent['offset']];
            $children[$parentPath] = ($children[$parentPath] ?? -1) + 1;
            $path = $paths[$range['offset']] = $parentPath . '/' . $children[$parentPath];
            $slice = substr($markup, $range['offset'], $range['length']);
            $blocks[$path] = array('name' => (string) PostBlocks::sourceBlockName($slice), 'offset' => $range['offset'], 'classes' => array_values(array_filter(self::blockClasses($slice), static fn(string $class): bool => '' !== $class)));
        }
        return $blocks;
    }

    /**
     * Builders leave the year out of a post's date while that year lasts.
     * When the cards show both forms, so does the loop: one that repeats
     * either form alone would drop a year or add one.
     *
     * @param list<array<string,mixed>> $cards
     */
    private static function withEarlierYears(string $template, string $markup, array $cards): string
    {
        if (!str_contains($template, '<!-- wp:post-date ')) return $template;
        $formats = array();
        foreach ($cards as $card) {
            $published = (string) ($card['post']['publication_local_time'] ?? $card['post']['publication_timestamp'] ?? '');
            foreach (preg_split('/<[^>]*>/', $card['markup'] ?? substr($markup, $card['offset'], $card['length'])) ?: array() as $text) {
                $text = trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ('' === $text || strlen($text) > 60 || null === ($format = PublicationDate::ownFormat($text, $card['post']))) continue;
                $formats[$format][substr($published, 0, 4)] = true;
            }
        }
        foreach ($formats as $yearless => $years) foreach (array(' Y', ', Y') as $year) {
            $earlier = $formats[$yearless . $year] ?? array();
            if (1 !== count($years) || array() === $earlier || max(array_keys($earlier)) >= array_key_first($years)) continue;
            $template = (string) preg_replace_callback('/<!-- wp:post-date (\{.*?\}) \/-->/s', static function (array $match) use ($yearless, $year): string {
                $attrs = BlockAttributes::decodeComment('wp:post-date ' . $match[1]);
                if (!is_array($attrs) || !in_array($attrs['format'] ?? null, array($yearless, $yearless . $year), true)) return $match[0];
                $attrs['format'] = $yearless;
                $attrs['metadata']['blocksEngineEarlierYear'] = $year;
                return '<!-- wp:post-date ' . BlockAttributes::encode($attrs) . ' /-->';
            }, $template);
        }
        return $template;
    }

    /**
     * Cards of one width can give each picture the height of its own file.
     * The template states only one height, so each post keeps the ratio its
     * card showed and a post written later shows its picture's own.
     *
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     * @param list<array<string,mixed>> $foldedCards
     * @param array<string,array<string,string>> $fields
     */
    private function withCardImageHeights(string $template, string $markup, array $cards, array $foldedCards, array &$fields): string
    {
        if (1 !== preg_match_all('/<!-- wp:post-featured-image (\{.*?\}) \/-->/s', $template, $slots, PREG_SET_ORDER)) return $template;
        $attrs = BlockAttributes::decodeComment('wp:post-featured-image ' . $slots[0][1]);
        if (!is_array($attrs) || !isset($attrs['width'], $attrs['height'])) return $template;
        $ratios = $widths = $classes = array();
        foreach (array_merge($cards, $foldedCards) as $card) {
            $cardMarkup = $card['markup'] ?? substr($markup, $card['offset'], $card['length']);
            $slice = $this->cardFeaturedImageSlice($cardMarkup, $card['post'], $card['route']);
            if (null === $slice) continue;
            $image = PostBlocks::sourceAttributes($slice);
            $width = self::pixelLength($image['width'] ?? null);
            $height = self::pixelLength($image['height'] ?? null);
            if (null === $width || null === $height) return $template;
            $widths[$width] = true;
            $ratios[$card['post']['source_path']] = $width . '/' . $height;
            preg_match_all(self::GEOMETRY_CLASS, implode(' ', self::framingClasses($cardMarkup, $slice)), $matches);
            $classes[] = $matches[0];
        }
        if (1 !== count($widths) || 2 > count(array_unique($ratios))) return $template;
        $key = 'blocks_engine_listing_image_ratio_' . substr(hash('sha256', $slots[0][0]), 0, 12);
        foreach ($ratios as $source => $ratio) $fields[$source][$key] = $ratio;
        unset($attrs['height']);
        $attrs['metadata']['blocksEngineListingImageRatio'] = $key;
        $template = str_replace($slots[0][0], '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->', $template);
        // Frame classes some card lacks state the template card's own box.
        return UnreferencedEngineClasses::without($template, array_fill_keys(array_diff(array_merge(...$classes), array_intersect(...$classes)), true));
    }

    /** @return list<string> Classes of a block and of the boxes that hold it alone. */
    private static function framingClasses(string $markup, string $slice): array
    {
        $index = new BlockMarkupIndex($markup);
        $offset = strpos($markup, $slice);
        $classes = array();
        foreach ($index->ranges() as $range) {
            if ($range['offset'] !== $offset || $range['length'] !== strlen($slice)) continue;
            for ($box = $range; null !== $box && ($box === $range || 1 === count($index->children($box))); $box = $index->parent($box)) {
                array_push($classes, ...self::blockClasses(substr($markup, $box['offset'], $box['length'])));
            }
        }
        return $classes;
    }

    private static function pixelLength(mixed $value): ?string
    {
        return is_string($value) && 1 === preg_match('/^(\d+(?:\.\d+)?)(?:px)?$/D', $value, $match) && (float) $match[1] > 0 ? $match[1] : null;
    }

    /**
     * The post's own first use of a picture when a card shows a crop of the same file.
     * WordPress crops a featured image to each place's box, so it needs the
     * whole picture. A capture saves every size of a file under the file's
     * name; only a name that carries a long id tells those apart from the
     * numbered files of one album.
     *
     * @param array<string,mixed> $image
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    private function wholePicture(array $image, array $post): array
    {
        $id = $this->fileId($image);
        if (null === $id) return $image;
        $index = new BlockMarkupIndex((string) ($post['canonical_block_markup'] ?? ''));
        foreach ($index->ranges() as $range) {
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if ('image' !== PostBlocks::sourceBlockName($slice) || null === ($lead = PostBlocks::leadImage($slice))) continue;
            // Later uses (a related card, a thumbnail) can be crops again.
            if ($id === $this->fileId($lead)) return array('alt' => $image['alt']) + $lead;
        }
        return $image;
    }

    /** @param array<string,mixed> $image */
    private function fileId(array $image): ?string
    {
        $path = $this->assetPaths[$image['asset_token'] ?? ''] ?? null;
        if (null === $path) return null;
        $name = (string) preg_replace('/(?:[-~]mv2)?(?:-\d+)*\.[a-z0-9]+$/i', '', substr((string) strrchr('/' . $path, '/'), 1));
        return 1 === preg_match('/[0-9a-f]{20,}/i', $name) ? $name : null;
    }

    /**
     * Whether any post still owns a container block that the listing page
     * renders outside its cards.
     *
     * @param array<int,array<string,mixed>> $posts
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function postsRepeatChrome(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $markupIndex, array $posts, array $cards): bool
    {
        $markup = $markupIndex->markup;
        $chrome = array();
        foreach ($markupIndex->ranges() as $range) {
            $end = $range['offset'] + $range['length'];
            foreach ($cards as $card) {
                if ($range['offset'] < $card['offset'] + $card['length'] && $card['offset'] < $end) continue 2;
            }
            if (array() === $markupIndex->children($range)) continue;
            $identity = ($this->chromeIdentity)(substr($markup, $range['offset'], $range['length']));
            if ('' !== $identity) $chrome[$identity] = true;
        }
        if (array() === $chrome) return false;
        foreach ($posts as $post) {
            $postMarkup = (string) ($post['canonical_block_markup'] ?? '');
            $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($postMarkup);
            foreach ($postIndex->ranges() as $range) {
                if (array() === $postIndex->children($range)) continue;
                if (isset($chrome[($this->chromeIdentity)(substr($postMarkup, $range['offset'], $range['length']))])) return true;
            }
        }
        return false;
    }

    /** @param array<int,array<string,mixed>> $posts */
    private function replaceMarkup(string $markup, array $posts, array &$fields = array(), bool $inheritQuery = false, ?string $sectionSlug = null, array $foldedRoutes = array(), array &$consumedMenus = array(), bool $furtherList = false, ?string &$failure = null, array &$foldedCards = array(), array $listed = array(), bool $showsAll = false): ?string
    {
        $documentIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        // A further list repeats several of the listed posts; one remaining
        // post link (a sidebar archive entry) is not a list. A lone card that
        // shows what the listed card shows is that list again, for another device.
        $cards = $this->cardRanges($documentIndex, $posts, $inheritQuery ? 1 : 2);
        if (null === $cards || ($furtherList && 1 === count($cards) && !self::repeatsTexts($listed[$cards[0]['route']] ?? array(), self::leafTextSet(substr($markup, $cards[0]['offset'], $cards[0]['length']))))) {
            return $this->replaceArchives($markup, $posts);
        }
        // Nothing bounds a single card but its links, so it can include the
        // page's own controls. The loop drops ids, and a dialog outside it
        // finds its button by id.
        if (1 === count($cards) && $this->opensOutsideDialog($documentIndex, $cards[0])) {
            $failure ??= 'page_dialog_control';
            return $this->replaceArchives($markup, $posts);
        }
        $template = $this->cardTemplate($documentIndex, $cards, $fields, failure: $failure, foldedCards: $foldedCards);
        if (null === $template) {
            return $this->replaceArchives($markup, $posts);
        }
        $start = $cards[0]['offset'];
        $end = $cards[count($cards) - 1]['offset'] + $cards[count($cards) - 1]['length'];
        $pager = $this->sourcePagination($documentIndex, $foldedRoutes, $start, $end);
        // A list that shows every post without a pager would push its oldest
        // post off when one is added. The pager renders nothing until then.
        if ($showsAll && !$inheritQuery && '' === $pager['markup'] && count($cards) === count($posts) && (!$furtherList || self::repeatsTexts($listed[$cards[0]['route']] ?? array(), self::leafTextSet(substr($markup, $cards[0]['offset'], $cards[0]['length']))))) $pager['markup'] = PostBlocks::PAGINATION;
        foreach ($pager['replacements'] as $replacement) $consumedMenus += NavigationEntityProjection::renderedMenus(substr($markup, $replacement['offset'], $replacement['length']));
        $query = PostBlocks::query(count($cards), $template, $inheritQuery, $sectionSlug, $pager['markup'], order: $inheritQuery ? 'desc' : self::sourceDateOrder($cards), grid: $this->cardPlacement?->grid($documentIndex, array_values($cards)));
        $parent = $documentIndex->parent($cards[0]);
        if (is_array($parent) && 'columns' === PostBlocks::sourceBlockName(substr($markup, $parent['offset'], $parent['length']))) {
            $query = '<!-- wp:column --><div class="wp-block-column">' . $query . '</div><!-- /wp:column -->';
        }
        $replacements = $pager['replacements'];
        $replacements[] = array('offset' => $start, 'length' => $end - $start, 'markup' => $query);
        usort($replacements, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
        $replaced = $markup;
        foreach ($replacements as $replacement) $replaced = substr_replace($replaced, $replacement['markup'], $replacement['offset'], $replacement['length']);
        return $this->replaceArchives($replaced, $posts);
    }

    /** @var array<string,array<string,true>> metadataRowTexts() by post markup. */
    private array $metadataRows = array();

    /**
     * The texts beside the post's own date, in groups that hold only short
     * lines: its author, its reading time.
     *
     * @param array<string,mixed> $post
     * @return array<string,true>
     */
    private function metadataRowTexts(BlockMarkupIndex $index, array $post): array
    {
        $key = hash('sha256', $index->markup);
        if (isset($this->metadataRows[$key])) return $this->metadataRows[$key];
        $texts = array();
        foreach ($index->ranges() as $range) {
            if (array() === $index->children($range)) continue;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if (str_contains($slice, '<!-- wp:heading') || mb_strlen(ListingExcerptProjection::text($slice)) > 160) continue;
            $row = self::leafTextSet($slice);
            foreach (array_keys($row) as $text) if (null !== PublicationDate::ownFormat((string) $text, $post)) { $texts += $row; break; }
        }
        return $this->metadataRows[$key] = $texts;
    }

    /** @return array<string,true> The visible texts of a card's leaf blocks. */
    private static function leafTextSet(string $markup): array
    {
        $index = new BlockMarkupIndex($markup);
        $texts = array();
        foreach ($index->ranges() as $range) if (array() === $index->children($range)) $texts[ListingExcerptProjection::text(substr($markup, $range['offset'], $range['length']))] = true;
        unset($texts['']);
        return $texts;
    }

    /**
     * Whether one card shows everything the other does, and more than a title
     * and a date. Device copies of a card can order it differently.
     *
     * @param array<string,true> $one
     * @param array<string,true> $other
     */
    private static function repeatsTexts(array $one, array $other): bool
    {
        return count(array_intersect_key($one, $other)) === min(count($one), count($other)) && min(count($one), count($other)) > 2;
    }

    /**
     * Whether a single card holds a button of the page: one that opens a
     * dialog outside the card and stands beside a block with all the links to
     * the post. A button among those links, or in a row with the post's own
     * date or author, is the post's ("more actions") and repeats with it.
     *
     * @param array{offset:int,length:int,route:string,post:array<string,mixed>} $card
     */
    private function opensOutsideDialog(BlockMarkupIndex $index, array $card): bool
    {
        $end = $card['offset'] + $card['length'];
        $ids = self::instanceIds(substr($index->markup, $card['offset'], $card['length']));
        if (array() === $ids) return false;
        $within = $leaves = $opened = array();
        foreach ($index->ranges() as $range) {
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if ($range['offset'] < $card['offset'] || $range['offset'] >= $end) $opened = array_merge($opened, array_intersect($ids, ShellCandidateDiscovery::dialogTriggerIds($slice)));
            elseif ($range['length'] < $card['length']) {
                $within[] = $slice;
                if (array() === $index->children($range)) $leaves[] = $slice;
            }
        }
        if (array() === $opened) return false;
        $links = fn(string $markup): int => count(array_filter($this->anchors($markup), static fn(array $anchor): bool => in_array($card['route'], self::routeKeys($anchor['href']), true)));
        $all = $links(substr($index->markup, $card['offset'], $card['length']));
        $author = $this->authors[$card['post']['source_path'] ?? ''] ?? '';
        $names = static function (string $leaf) use ($card, $author): bool {
            $text = ListingExcerptProjection::text($leaf);
            return null !== PublicationDate::ownFormat($text, $card['post']) || ('' !== $author && str_contains($text, $author));
        };
        $facts = array_values(array_filter($leaves, $names));
        foreach (array_unique($opened) as $id) {
            $beside = $own = false;
            foreach ($within as $slice) {
                $linked = $links($slice);
                if (!in_array($id, self::instanceIds($slice), true)) $beside = $beside || $linked === $all;
                elseif (0 === $linked) foreach ($facts as $fact) $own = $own || str_contains($slice, $fact);
            }
            if ($beside && !$own) return true;
        }
        return false;
    }

    /**
     * The date order the source listed its cards in: ascending when every card
     * is dated and the dates never fall, oldest strictly before newest; else
     * the newest-first default. An inherited query follows the main query.
     *
     * @param array<int,array{post:array<string,mixed>}> $cards
     * @return 'asc'|'desc'
     */
    private static function sourceDateOrder(array $cards): string
    {
        $dates = array_map(static fn(array $card): mixed => $card['post']['publication_timestamp'] ?? null, $cards);
        if (array() !== array_filter($dates, static fn(mixed $date): bool => !is_string($date))) return 'desc';
        $sorted = $dates;
        sort($sorted, SORT_STRING);
        return $sorted === $dates && $dates[0] < $dates[count($dates) - 1] ? 'asc' : 'desc';
    }

    /**
     * Consume only pager-only regions, and only alongside a native replacement.
     *
     * @param list<string> $foldedRoutes
     * @return array{markup:string,replacements:list<array{offset:int,length:int,markup:string}>}
     */
    private function sourcePagination(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $foldedRoutes, int $start, int $end): array
    {
        $replacements = array();
        $parts = array();
        $labels = array();
        $presentation = array('paginationArrow' => 'arrow', 'layout' => array('type' => 'flex'));
        foreach ($index->ranges() as $range) {
            if (array() === $foldedRoutes || ($range['offset'] < $end && $range['offset'] + $range['length'] > $start)) continue;
            foreach ($replacements as $existing) if ($range['offset'] >= $existing['offset'] && $range['offset'] < $existing['offset'] + $existing['length']) continue 2;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            $source = PostBlocks::sourceAttributes($slice);
            $name = PostBlocks::sourceBlockName($slice);
            // Do not consume an arbitrary surrounding group with unrelated copy.
            if (!in_array($name, array('list', 'navigation', 'paragraph'), true) && 'nav' !== ($source['tagName'] ?? null)) continue;
            $anchors = $this->anchors($slice);
            $folded = false;
            foreach ($anchors as $anchor) {
                $matches = array_intersect(self::routeKeys($anchor['href']), $foldedRoutes);
                $parent = PageRoute::paginationParent($foldedRoutes[0]);
                if (array() === $matches && !in_array($parent, self::routeKeys($anchor['href']), true)) continue 2;
                $folded = $folded || array() !== $matches;
            }
            if (!$folded) continue;
            $text = implode(' ', array_column($anchors, 'text')) . ' ' . html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('/\b(?:previous|prev)\b|[«‹←]/iu', $text)) $parts['previous'] = true;
            if (preg_match('/\b[0-9]+\b/u', $text)) $parts['numbers'] = true;
            if (preg_match('/\bnext\b|[»›→]/iu', $text)) $parts['next'] = true;
            foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
                $rel = $node['attributes']['rel'] ?? '';
                if ('prev' === $rel) $parts['previous'] = true;
                if ('next' === $rel) $parts['next'] = true;
            }
            // The native control keeps the source's own previous/next wording.
            foreach ($anchors as $anchor) {
                $label = trim(preg_replace('/\s+/u', ' ', (string) $anchor['text']) ?? '');
                if ('' === $label || preg_match('/^[0-9]+$/', $label)) continue;
                if (preg_match('/\bnext\b|[»›→]/iu', $label)) $labels['next'] ??= $label;
                elseif (preg_match('/\b(?:previous|prev)\b|[«‹←]/iu', $label)) $labels['previous'] ??= $label;
            }
            foreach (array('className', 'style', 'layout', 'metadata') as $key) if (isset($source[$key])) $presentation[$key] = $source[$key];
            $replacements[] = array('offset' => $range['offset'], 'length' => $range['length'], 'markup' => '');
        }
        if (array() === $parts) return array('markup' => '', 'replacements' => array());
        $markup = '<!-- wp:query-pagination ' . BlockAttributes::encode($presentation) . ' -->';
        foreach (array('previous', 'numbers', 'next') as $part) if (isset($parts[$part])) $markup .= '<!-- wp:query-pagination-' . $part . (isset($labels[$part]) ? ' ' . BlockAttributes::encode(array('label' => $labels[$part])) : '') . ' /-->';
        return array('markup' => $markup . '<!-- /wp:query-pagination -->', 'replacements' => $replacements);
    }

    /**
     * @param array<int,array<string,mixed>> $posts
     * @return array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}>|null
     */
    public function cardRanges(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $documentIndex, array $posts, int $minimumCards = 2): ?array
    {
        $markup = $documentIndex->markup;
        $routes = array();
        foreach ($posts as $post) {
            if (is_string($post['route']['path'] ?? null)) {
                $routes[$post['route']['path']] = $post;
            }
        }
        $ranges = $documentIndex->ranges();
        $queryRanges = array_filter($ranges, static fn(array $range): bool => str_starts_with(substr($markup, $range['offset'], 15), '<!-- wp:query '));
        // A range's anchors do not depend on the route being matched.
        $rangeAnchors = array();
        foreach (array() === $routes ? array() : $ranges as $index => $range) {
            $slice = substr($markup, $range['offset'], $range['length']);
            // A single reciprocal card must not swallow the archive heading.
            if (1 === count($routes) && preg_match('/<h1\b/i', $slice)) continue;
            // A card is one post's teaser inside the page's content. A range
            // that also holds the main landmark or a search form is the page
            // (or a captured device copy of it) around the card. With a single
            // listed post nothing else bounds the card, so a range holding a
            // menu (the archive's own category menu) is not the card either.
            if (preg_match('/<main\b|<!-- wp:search\b/i', $slice) || (1 === count($routes) && str_contains($slice, '<!-- wp:navigation'))) continue;
            $anchors = $this->anchors($slice);
            // Nor is a range that links to the site's home page: a status
            // bar's "show all posts", a pager's home link or a breadcrumb sits
            // beside the card. A page without <main> has no other bound, and
            // that range would carry the sidebar beside it too.
            if (1 === count($routes) && array() !== array_filter($anchors, fn(array $anchor): bool => $this->linksHome($anchor['href']))) continue;
            // A materialized query loop, and everything in it, is not a card
            // of a further listing.
            if (str_contains($slice, '<!-- wp:query ') || array_filter($queryRanges, static fn(array $query): bool => $range['offset'] >= $query['offset'] && $range['offset'] < $query['offset'] + $query['length'])) continue;
            $rangeAnchors[$index] = $anchors;
        }
        // A range is a card for a route when every anchor that addresses any
        // listed route addresses that route. Resolve each anchor to the routes
        // it addresses once, so a listing of N posts costs one pass over its
        // ranges instead of N passes that each rescan every route.
        $candidates = array();
        foreach ($rangeAnchors as $index => $anchors) {
            $shared = null;
            foreach ($anchors as $anchor) {
                $addressed = array_intersect_key(array_flip(self::routeKeys($anchor['href'])), $routes);
                if (array() === $addressed) continue;
                $shared = null === $shared ? $addressed : array_intersect_key($shared, $addressed);
            }
            foreach (null === $shared ? array() : array_keys($shared) as $route) $candidates[$route][] = $ranges[$index];
        }
        // A card is the outermost such range. A page can render the same
        // posts in several lists (a "most recent" scroller beside the main
        // list, or a mobile copy); the fullest list sharing one parent is the
        // listing, and a later pass takes the next.
        $lists = array();
        foreach ($candidates as $route => $list) {
            foreach ($list as $range) {
                foreach ($list as $outer) if ($outer['length'] > $range['length'] && $outer['offset'] <= $range['offset'] && $outer['offset'] + $outer['length'] >= $range['offset'] + $range['length']) continue 2;
                $parent = $documentIndex->parent($range);
                $key = null === $parent ? '' : $parent['offset'] . ':' . $parent['length'];
                if (!isset($lists[$key][$route]) || $range['length'] > $lists[$key][$route]['length']) $lists[$key][$route] = array('offset' => $range['offset'], 'length' => $range['length'], 'route' => $route, 'post' => $routes[$route]);
            }
        }
        $size = static fn(array $list): array => array(count($list), array_sum(array_column($list, 'length')));
        uasort($lists, static fn(array $a, array $b): int => $size($b) <=> $size($a));
        $cards = array_values(array() === $lists ? array() : reset($lists));
        if (count($cards) < $minimumCards) {
            return null;
        }
        usort($cards, static fn(array $left, array $right): int => $left['offset'] <=> $right['offset']);
        $parent = $documentIndex->parent($cards[0]);
        for ($index = 0; $index < count($cards); ++$index) {
            if ($index > 0 && $cards[$index]['offset'] < $cards[$index - 1]['offset'] + $cards[$index - 1]['length']) {
                return null;
            }
            $cardParent = $documentIndex->parent($cards[$index]);
            if ((null === $parent) !== (null === $cardParent) || (is_array($parent) && is_array($cardParent) && ($parent['offset'] !== $cardParent['offset'] || $parent['length'] !== $cardParent['length']))) {
                return null;
            }
        }
        return $cards;
    }

    /**
     * The date forms every card proves together: one card's date may not tell.
     *
     * @param array<int,array{offset:int,length:int}> $cards
     */
    public static function cardDates(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $cards): PostBylineDates
    {
        $dates = new PostBylineDates();
        foreach ($index->ranges() as $range) {
            if (array() !== $index->children($range)) continue;
            foreach ($cards as $card) {
                if ($range['offset'] < $card['offset'] || $range['offset'] + $range['length'] > $card['offset'] + $card['length']) continue;
                $dates->observe(substr($index->markup, $range['offset'], $range['length']));
                break;
            }
        }
        return $dates;
    }

    /**
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     * @param list<array<string,mixed>> $foldedCards Cards from foldedCards(). They supply their posts' values, never a
     *        reason to decline; those that do not match the template are dropped.
     */
    public function cardTemplate(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $documentIndex, array $cards, array &$fields, array $boundGroups = array(), ?string &$failure = null, array &$foldedCards = array()): ?string
    {
        $markup = $documentIndex->markup;
        $this->cardDates = self::cardDates($documentIndex, $cards);
        // A hidden empty binding may have been dropped during lowering. Use
        // the fullest card as the template so its optional slot still exists.
        $blocks = static fn(array $card): int => count(array_filter($documentIndex->ranges(), static fn(array $range): bool => $range['offset'] >= $card['offset'] && $range['offset'] + $range['length'] <= $card['offset'] + $card['length']));
        $templateCards = $cards;
        usort($templateCards, static fn(array $a, array $b): int => $blocks($b) <=> $blocks($a));
        $first = $templateCards[0];
        // Backgrounds are per-post only with evidence from every card, not
        // merely because the template card happens to use its lead image.
        foreach ($cards as $card) {
            $cardMarkup = substr($markup, $card['offset'], $card['length']);
            foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup))->ranges() as $range) {
                foreach (PostBlocks::sourceAttributes(substr($cardMarkup, $range['offset'], $range['length']))['wrappers'] ?? array() as $wrapper) {
                    $image = self::backgroundImage($wrapper);
                    if (null !== $image && !self::postHasLeadImage($card['post'], $image)) {
                        $failure = 'background_image';
                        return null;
                    }
                }
            }
        }
        if ($this->showOwnPictures($markup, $cards)) {
            $picture = $this->pictureBox(substr($markup, $first['offset'], $first['length']));
            $boundGroups[$first['offset'] + $picture['offset']] = $picture['template'];
        }
        $groups = $this->linkedMetadataGroups($documentIndex, $first);
        $groupKeys = array();
        foreach ($groups as $index => $group) {
            $key = 'blocks_engine_listing_labels_' . substr(hash('sha256', $group['markup']), 0, 12);
            $groupKeys[$index] = $key;
            $content = ListingFieldProjection::content($group['paragraphs']);
            $paragraph = ListingFieldProjection::paragraph($group['paragraphs'][0], PostBlocks::sourceAttributes($group['paragraphs'][0]), $key, $content);
            $bound = $group['markup'];
            foreach (array_reverse($group['ranges'], true) as $childIndex => $child) {
                $relative = $child['offset'] - $group['offset'];
                $bound = substr($bound, 0, $relative) . (0 === $childIndex ? $paragraph : '') . substr($bound, $relative + $child['length']);
            }
            $boundGroups[$group['offset']] = $bound;
            foreach ($cards as $card) {
                $row = $this->linkedMetadataGroups($documentIndex, $card)[$index] ?? null;
                $fields[$card['post']['source_path']][$key] = null === $row ? '' : ListingFieldProjection::content($row['paragraphs']);
            }
        }
        $bodySlots = array();
        foreach ($templateCards as $card) {
            $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex(substr($markup, $card['offset'], $card['length']));
            $bodySlots[$card['offset']] = $this->postBodyRanges($cardIndex, $card['post'], $card['route']);
        }
        $sharedText = null;
        foreach ($cards as $card) {
            $texts = array();
            $cardMarkup = substr($markup, $card['offset'], $card['length']);
            $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup);
            // A card's rendering of its own post body is never chrome shared
            // by the cards, even when one card is all the evidence there is.
            $bodies = $bodySlots[$card['offset']];
            $bodyEnd = -1;
            foreach ($cardIndex->ranges() as $leaf) {
                if (isset($bodies[$leaf['offset']])) $bodyEnd = max($bodyEnd, $leaf['offset'] + $leaf['length']);
                if (array() !== $cardIndex->children($leaf)) continue;
                $slice = substr($cardMarkup, $leaf['offset'], $leaf['length']);
                if ($leaf['offset'] < $bodyEnd && '' !== ListingExcerptProjection::text($slice)) continue;
                $texts[self::leafIdentity($slice)] = true;
            }
            $sharedText = null === $sharedText ? $texts : array_intersect_key($sharedText, $texts);
        }
        $authored = $this->authoredExcerpts($markup, $cards, $sharedText ?? array());
        // Only summaries the listing or their ellipsis proves need the opaque slot. Existing
        // description and clipped-text bindings still respect full-content cards.
        $excerptLeaves = ($authored['opaque'] ?? false) ? $authored['leaves'] : array();
        if (array() !== $excerptLeaves) {
            $adjusted = $this->withoutExcerptBodySlots($documentIndex, $bodySlots, $excerptLeaves);
            if (null === $adjusted) {
                $authored = null;
                $excerptLeaves = array();
            } else {
                $bodySlots = $adjusted;
            }
        }
        // Folded cards follow the document, so every card reads by offset.
        $evidence = $markup;
        foreach ($foldedCards as &$card) {
            $card['offset'] = strlen($evidence);
            $evidence .= $card['markup'];
            $bodySlots[$card['offset']] = $this->postBodyRanges(new BlockMarkupIndex($card['markup']), $card['post'], $card['route']);
        }
        unset($card);
        $literalFields = $this->literalFields($evidence, $templateCards, $fields, $bodySlots, $excerptLeaves, $foldedCards);
        if (null === $literalFields) {
            $failure = 'card_structure';
            $foldedCards = array();
            return $this->fullArticleTemplate($documentIndex, $cards);
        }
        $boundGroups += $literalFields;
        foreach (array() === $groupKeys ? array() : $foldedCards as $card) {
            $rows = $this->linkedMetadataGroups(new BlockMarkupIndex($card['markup']), array('offset' => 0) + $card);
            foreach ($groupKeys as $index => $key) $fields[$card['post']['source_path']][$key] = ListingFieldProjection::content($rows[$index]['paragraphs'] ?? array());
        }
        $excerptOverrides = array();
        if (null !== $authored) {
            foreach ($cards as $card) {
                $source = $card['post']['source_path'];
                $description = ListingExcerptProjection::declaredDescription($card['post']) ?? ListingExcerptProjection::description($card['post']);
                if ($authored['excerpts'][$source] !== $description) $excerptOverrides[$source] = $authored['excerpts'][$source];
            }
            $withExcerpt = static function (array $card) use ($authored): array {
                $card['post']['metadata']['excerpt'] = $authored['excerpts'][$card['post']['source_path']];
                return $card;
            };
            $cards = array_map($withExcerpt, $cards);
            $templateCards = array_map($withExcerpt, $templateCards);
            $first = $templateCards[0];
            if (isset($excerptLeaves[$first['offset']])) {
                $leaf = $first['offset'] + $excerptLeaves[$first['offset']];
                foreach ($documentIndex->ranges() as $range) {
                    if ($range['offset'] !== $leaf) continue;
                    $boundGroups[$leaf] = self::excerptBlock(substr($markup, $leaf, $range['length']), ListingExcerptProjection::length($cards));
                    break;
                }
            }
        }
        $this->cardShowsSummary = self::showsSummary($documentIndex, $first);
        $compact = !array_filter($cards, fn(array $card): bool => !$this->isExcerptCard($markup, $card, $sharedText ?? array()));
        $bodyOffsets = array();
        foreach ($bodySlots[$first['offset']] as $offset => $slot) $bodyOffsets[$first['offset'] + $offset] = $slot;
        $transformed = $this->transformRange($documentIndex, new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($first['post']['canonical_block_markup']), $first, $first['post'], $first['route'], $compact ? ListingExcerptProjection::length($cards) : 0, $boundGroups, false, $sharedText ?? array(), $bodyOffsets, $failure);
        if (null === $transformed || !$transformed['title'] || '' === $transformed['markup']) {
            $failure ??= 'title';
            return $this->fullArticleTemplate($documentIndex, $cards);
        }
        $template = UnreferencedEngineClasses::without($transformed['markup'], self::perCardPlacement($markup, $cards));
        if (null !== $authored && str_contains($template, 'blocksEngineListingExcerpt')) {
            $this->authoredExcerpts += $authored['excerpts'];
            foreach ($excerptOverrides as $source => $text) $fields[$source][ListingExcerptProjection::META_KEY] = $text;
            foreach ($foldedCards as $card) {
                $text = ListingExcerptProjection::text($card['leaves'][$first['offset'] + $authored['leaves'][$first['offset']]] ?? '');
                if ('' !== $text) $this->foldedExcerpts[$card['post']['source_path']] ??= $text;
            }
        }
        // An id that some card lacks names the template card's own instance
        // (a per-card menu button); the loop repeats the template per post.
        $cardIds = array_map(static fn(array $card): array => self::instanceIds(substr($markup, $card['offset'], $card['length'])), $cards);
        $firstIds = self::instanceIds(substr($markup, $first['offset'], $first['length']));
        $template = self::withoutInstanceIds($template, 1 === count($cards) ? $firstIds : array_diff($firstIds, array_intersect(...$cardIds)));
        $gaps = array();
        for ($index = 1; $index < count($cards); ++$index) {
            $gaps[] = substr($markup, $cards[$index - 1]['offset'] + $cards[$index - 1]['length'], $cards[$index]['offset'] - ($cards[$index - 1]['offset'] + $cards[$index - 1]['length']));
        }
        $uniqueGaps = array_unique($gaps);
        if (1 === count($uniqueGaps) && '' !== trim($uniqueGaps[0]) && !str_contains($uniqueGaps[0], '<!-- wp:')) {
            $template .= $uniqueGaps[0];
        } elseif (1 === count($uniqueGaps) && 1 === preg_match('/^<!-- wp:(?:separator|spacer)\b/', trim($uniqueGaps[0]))) {
            $template .= $uniqueGaps[0];
        }
        $template = self::withEdgeCardClasses(self::withoutPostNames($template, $markup, $cards), $markup, $cards);
        $template = self::withEarlierYears($template, $markup, array_merge($cards, $foldedCards));
        return $this->withCardImageRatio($this->withCardImageHeights($template, $markup, $cards, $foldedCards, $fields), $markup, $cards);
    }

    /**
     * A summary can repeat a whole body paragraph. Drop its enclosing body
     * slot only if that slot has no other article content.
     *
     * @param array<int,array<int,true>> $bodySlots
     * @param array<int,int> $excerptLeaves
     * @return array<int,array<int,true>>|null
     */
    private function withoutExcerptBodySlots(BlockMarkupIndex $index, array $bodySlots, array $excerptLeaves): ?array
    {
        $ranges = array_column($index->ranges(), null, 'offset');
        foreach ($excerptLeaves as $card => $leaf) {
            $offset = $card + $leaf;
            $range = $ranges[$offset];
            for ($owner = $range; null !== $owner && $owner['offset'] >= $card; $owner = $index->parent($owner)) {
                $relative = $owner['offset'] - $card;
                if (!isset($bodySlots[$card][$relative])) continue;
                $end = $owner['offset'] + $owner['length'];
                foreach ($ranges as $other) {
                    if ($other['offset'] <= $owner['offset'] || $other['offset'] >= $end || $other['offset'] === $offset || array() !== $index->children($other)) continue;
                    $slice = substr($index->markup, $other['offset'], $other['length']);
                    if ('' !== ListingExcerptProjection::text($slice) || preg_match('/<(?:img|video|picture|audio|iframe)\b/i', $slice)) return null;
                }
                unset($bodySlots[$card][$relative]);
            }
        }
        return $bodySlots;
    }

    /**
     * When Blogger's dated article rows differ in footer or widget shape,
     * fall back to the proven article slots rather than repeat one post's
     * labels, admin controls, or ad placeholders.
     *
     * @param list<array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function fullArticleTemplate(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $cards): ?string
    {
        $template = null;
        foreach ($cards as $card) {
            $markup = substr($index->markup, $card['offset'], $card['length']);
            $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
            $classes = self::blockClasses($markup);
            if (!in_array('date-outer', $classes, true)) return null;
            if (!str_contains($markup, 'date-posts')) return null;
            $body = self::articleBody($cardIndex);
            if (null === $body || !isset($this->postBodyRanges($cardIndex, $card['post'], $card['route'])[$body['offset']])) return null;
            $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']);
            $title = null;
            $date = null;
            foreach ($cardIndex->ranges() as $range) {
                if ($range['offset'] >= $body['offset']) break;
                if (array() !== $cardIndex->children($range)) continue;
                $slice = substr($markup, $range['offset'], $range['length']);
                $classes = self::blockClasses($slice);
                if (in_array('entry-title', $classes, true) && 'title' === $this->classifyCardBlock($slice, $card['post'], $card['route'], $postIndex)) $title = PostBlocks::title($slice);
                if (in_array('date-header', $classes, true) && 'date' === $this->classifyCardBlock($slice, $card['post'], $card['route'], $postIndex)) $date = PostBlocks::date($slice, listingCard: true, post: $card['post']);
            }
            if (null === $title || null === $date) return null;
            $template ??= $date . $title . '<!-- wp:post-content /-->';
        }
        return $template;
    }

    /** @return list<string> */
    private static function blockClasses(string $slice): array
    {
        return preg_split('/\s+/', trim((string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''))) ?: array();
    }

    /**
     * Bind short, plain paragraph literals only at corresponding structural slots.
     * Empty labels are values too; they must not freeze the first card's label.
     *
     * @param list<array<string,mixed>> $cards
     * @param array<string,array<string,string>> $fields
     * @param array<int,array<int,true>> $bodySlots Body offsets by card offset.
     * @param array<int,int> $excerptLeaves Each card's excerpt leaf offset by card offset.
     * @param list<array<string,mixed>> $foldedCards Reduced to one aligned card per post, each with its
     *        `leaves`: its own leaf markup by the template card's leaf offset.
     * @return array<int,string>|null Null when rows cannot be safely aligned.
     */
    private function literalFields(string $markup, array $cards, array &$fields, array $bodySlots, array $excerptLeaves = array(), array &$foldedCards = array()): ?array
    {
        $rows = array();
        $trees = array();
        $slotted = array();
        $linkedPictures = array();
        foreach (array_merge($cards, $foldedCards) as $card) {
            $row = array();
            $slice = substr($markup, $card['offset'], $card['length']);
            $sliceIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
            $postBodies = $bodySlots[$card['offset']];
            $slotted[] = array() !== $postBodies;
            // Count bindable thumbnails, not every image leaf. A lowered
            // disclosure can contain a decorative image (its trigger icon).
            $singleImage = 1 === count(array_filter($sliceIndex->ranges(), fn(array $range): bool => array() === $sliceIndex->children($range) && null !== $this->cardImageSlot($sliceIndex, $range, $card['route'])));
            foreach ($sliceIndex->ranges() as $range) {
                // The card's rendering of its own post body is one opaque
                // post-content slot: bodies of different posts never share a
                // shape, and only the chrome around them must correspond.
                if (isset($postBodies[$range['offset']])) {
                    $row[$range['offset']] = array('markup' => '<!-- wp:post-content /-->', 'offset' => $card['offset'] + $range['offset'], 'children' => array(), 'name' => 'post-content', 'short' => false);
                    continue;
                }
                // So is the card's excerpt, whatever element each card set it in.
                if (($excerptLeaves[$card['offset']] ?? null) === $range['offset']) {
                    $row[$range['offset']] = array('markup' => '<!-- wp:post-excerpt /-->', 'offset' => $card['offset'] + $range['offset'], 'children' => array(), 'name' => 'post-excerpt', 'short' => false);
                    continue;
                }
                $leaf = substr($slice, $range['offset'], $range['length']);
                $children = $sliceIndex->children($range);
                // An author's photo can be drawn differently from the next
                // author's (an upload or a placeholder): only its place corresponds.
                $picture = $this->linkedPicture($leaf, $card['route']);
                if (null !== $picture) {
                    $linkedPictures[$leaf] = $picture;
                    $row[$range['offset']] = array('markup' => $leaf, 'offset' => $card['offset'] + $range['offset'], 'children' => array(), 'name' => 'linked-picture', 'short' => false);
                    continue;
                }
                // HTML lowering represents an empty source div as a group,
                // but its text-bearing counterpart as a synthetic paragraph.
                $attrs = PostBlocks::sourceAttributes($leaf);
                if (array() === $children && 'group' === PostBlocks::sourceBlockName($leaf) && str_contains((string) ($attrs['className'] ?? ''), 'blocks-engine-empty-visual-group') && '' === ListingExcerptProjection::text($leaf)) {
                    $attrs['className'] = trim(str_replace('blocks-engine-empty-visual-group', 'blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph', $attrs['className']));
                    $leaf = '<!-- wp:paragraph ' . BlockAttributes::encode($attrs) . ' --><p class="' . htmlspecialchars($attrs['className'], ENT_QUOTES, 'UTF-8') . '"></p><!-- /wp:paragraph -->';
                }
                // Name and skippable-label test are per node, not per alignment visit.
                $name = PostBlocks::sourceBlockName($leaf);
                $short = array() === $children && 'paragraph' === $name && preg_match('~<p\\b[^>]*>[^<]*</p>~s', $leaf) && mb_strlen(ListingExcerptProjection::text($leaf)) <= 160;
                $share = self::shareDisclosure($leaf);
                if (null !== $share) {
                    $row[$range['offset']] = array('markup' => $share, 'offset' => $card['offset'] + $range['offset'], 'children' => array(), 'name' => 'share-control', 'short' => false);
                    continue;
                }
                $image = $singleImage ? $this->cardImageSlot($sliceIndex, $range, $card['route']) : null;
                $row[$range['offset']] = array('markup' => $leaf, 'offset' => $card['offset'] + $range['offset'], 'children' => null === $image ? array_column($children, 'offset') : array(), 'name' => null === $image ? $name : 'featured-image', 'short' => $short, 'image' => $image);
            }
            // Lowering can merge nested source groups when the surrounding
            // box has no other child. Align the same children through that
            // redundant group; keep the fullest card's markup for rendering.
            foreach ($sliceIndex->ranges() as $range) {
                $offset = $range['offset'];
                if ('group' !== $row[$offset]['name'] || array() === $row[$offset]['children']) continue;
                $parent = $sliceIndex->parent($range);
                if (null === $parent || !in_array($offset, $row[$parent['offset']]['children'], true)) continue;
                $siblings = array_map(static fn(int $child): string => $row[$child]['name'], $row[$parent['offset']]['children']);
                if (!in_array('featured-image', $siblings, true)) continue;
                $attrs = PostBlocks::sourceAttributes($row[$offset]['markup']);
                if (array_diff_key($attrs, array('className' => true))) continue;
                $class = array_diff(self::blockClasses($row[$offset]['markup']), self::blockClasses($row[$parent['offset']]['markup']));
                if (array() === $class || !self::hasMergedCardGroup($row[$parent['offset']]['markup'], $cards, $markup, $class, $card['offset'])) continue;
                $siblings = &$row[$parent['offset']]['children'];
                array_splice($siblings, (int) array_search($offset, $siblings, true), 1, $row[$offset]['children']);
                unset($siblings);
            }
            $trees[] = $row;
        }
        // Align siblings, never a flat leaf sequence: an omitted label must
        // occupy the same position under the same corresponding parent.
        // Both offset lists are always suffixes of one children list (or the
        // root), so first offset plus count identifies each. Memoized per
        // tree: skipping short labels otherwise branches exponentially.
        $memo = array();
        $align = function (array $expected, array $actual, array $template, array $tree) use (&$align, &$memo): ?array {
            if (array() === $expected) return array() === $actual ? array() : null;
            $key = $expected[0] . ':' . count($expected) . '|' . ($actual[0] ?? '') . ':' . count($actual);
            if (array_key_exists($key, $memo)) return $memo[$key];
            $node = $template[$expected[0]];
            $matches = array();
            if (array() !== $actual) {
                $other = $tree[$actual[0]];
                // A numbered page's summary is told by its place, not proven on its own.
                $sameName = $node['name'] === $other['name'] || ('post-excerpt' === $node['name'] && in_array($other['name'], self::SUMMARY_BLOCKS, true));
                if ($sameName && (array() === $node['children']) === (array() === $other['children'])) {
                    $children = $align($node['children'], $other['children'], $template, $tree);
                    $rest = $align(array_slice($expected, 1), array_slice($actual, 1), $template, $tree);
                    if (null !== $children && null !== $rest) {
                        $matches[] = array_merge(array() === $node['children'] ? array($other) : $children, $rest);
                    }
                }
            }
            if ($node['short'] || 'featured-image' === $node['name']) {
                $rest = $align(array_slice($expected, 1), $actual, $template, $tree);
                if (null !== $rest) $matches[] = array_merge(array(null), $rest);
            }
            // Ambiguous omissions are not evidence of a corresponding slot.
            return $memo[$key] = 1 === count($matches) ? $matches[0] : null;
        };
        $aligned = array();
        foreach ($trees as $treeIndex => $tree) {
            $memo = array();
            $card = $foldedCards[$treeIndex - count($cards)] ?? null;
            if (null !== $card && isset($aligned[$card['post']['source_path']])) continue;
            $row = $align(array(array_key_first($trees[0])), array(array_key_first($tree)), $trees[0], $tree);
            if (null !== $card) {
                if (null === $row) continue;
                $card['leaves'] = array();
                foreach ($row as $index => $leaf) $card['leaves'][$rows[0][$index]['offset']] = $leaf['markup'] ?? null;
                $aligned[$card['post']['source_path']] = $card;
                continue;
            }
            if (null === $row) return null;
            $rows[] = $row;
        }
        $foldedCards = array_values($aligned);
        $bound = array();
        $bodyTexts = array();
        foreach ($rows[0] as $index => $first) {
            $optional = in_array(null, array_column($rows, $index), true);
            if ('share-control' === $first['name']) {
                $identity = self::shareIdentity($first['markup']);
                if (array_filter($rows, static fn(array $row): bool => self::shareIdentity($row[$index]['markup']) !== $identity)) return null;
                $bound[$first['offset']] = $first['markup'];
                continue;
            }
            if ('linked-picture' === $first['name']) {
                $variants = array();
                $shown = array();
                foreach ($rows as $cardIndex => $row) $shown[$cards[$cardIndex]['post']['source_path']] = $row[$index]['markup'];
                foreach ($foldedCards as $card) if (null !== $card['leaves'][$first['offset']]) $shown[$card['post']['source_path']] = $card['leaves'][$first['offset']];
                foreach ($shown as $picture) $variants[$linkedPictures[$picture]] ??= $picture;
                if (count($variants) < 2) continue;
                $key = 'blocks_engine_listing_picture_' . substr(hash('sha256', $first['markup'] . ':' . $index), 0, 12);
                $bound[$first['offset']] = '';
                foreach ($variants as $identity => $picture) $bound[$first['offset']] .= ListingFieldProjection::variant($picture, $key, substr(hash('sha256', $identity), 0, 12));
                foreach ($shown as $source => $picture) $fields[$source][$key] = substr(hash('sha256', $linkedPictures[$picture]), 0, 12);
                continue;
            }
            if ('featured-image' === $first['name']) {
                $bound[$first['offset']] = $first['image'];
                if ($optional) {
                    $presence = array();
                    foreach ($rows as $cardIndex => $row) $presence[$cards[$cardIndex]['post']['source_path']] = null === $row[$index] ? '0' : '1';
                    ksort($presence);
                    $key = 'blocks_engine_listing_image_' . substr(hash('sha256', $first['image'] . serialize($presence)), 0, 12);
                    $bound[$first['offset']] = ListingFieldProjection::optional($first['image'], $key);
                    foreach ($foldedCards as $card) $presence[$card['post']['source_path']] = null === $card['leaves'][$first['offset']] ? '0' : '1';
                    foreach ($presence as $source => $value) $fields[$source][$key] = $value;
                }
                continue;
            }
            $line = $optional ? null : $this->datedOrBylineRow($markup, $cards, array_column($rows, $index), $foldedCards, $fields);
            if (null !== $line) {
                $bound[$first['offset']] = $line;
                continue;
            }
            $values = array();
            $signature = null;
            foreach ($rows as $cardIndex => $row) {
                if (null === $row[$index]) {
                    $values[] = '';
                    continue;
                }
                $leaf = $row[$index]['markup'];
                $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($cards[$cardIndex]['post']['canonical_block_markup'] ?? ''));
                // A metadata line ("May 2 · 3 min read") keeps its inline
                // markup when each of its parts repeats a line of the post.
                if ('paragraph' !== PostBlocks::sourceBlockName($leaf) || !preg_match('~<p\\b([^>]*)>(.*)</p>~s', $leaf, $match)) {
                    if ($optional) return null;
                    continue 2;
                }
                $metadataLine = str_contains($match[2], '<');
                // Its reading time, alone in the line, is told by standing beside the post's date.
                $text = ListingExcerptProjection::text($leaf);
                $ownRow = !preg_match('/<(?:a|img|svg|video|audio|iframe|input|button|select|textarea)\b/i', $match[2]) && isset($this->metadataRowTexts($postIndex, $cards[$cardIndex]['post'])[$text]);
                if ($metadataLine && !$ownRow && !ListingFieldProjection::isPostMetadataLine($leaf, $this->leafTexts($postIndex))) {
                    if ($optional) return null;
                    continue 2;
                }
                if (mb_strlen($text) > 160 || ListingExcerptProjection::matches($leaf, $cards[$cardIndex]['post'])
                    || ListingExcerptProjection::isFlattenedBodyPrefix($text, $bodyTexts[$cardIndex] ??= self::bodyTexts($postIndex, $cards[$cardIndex]['post']))) {
                    if ($optional) return null;
                    continue 2;
                }
                $kind = $this->classifyCardBlock($leaf, $cards[$cardIndex]['post'], $cards[$cardIndex]['route'], $postIndex);
                if (!in_array($kind, array('unbound', 'chrome', 'body'), true) || $this->isLinkedCardTitle($markup, $cards[$cardIndex], $row[$index]['offset'])) {
                    if ($optional) return null;
                    continue 2;
                }
                // Do not turn an actual article paragraph into listing metadata.
                // When the article is already slotted, matching text outside
                // it can be chrome, even if the post document repeats that line.
                // So can a line of the post's own metadata row (its reading time).
                foreach ($slotted[$cardIndex] || $ownRow ? array() : $postIndex->ranges() as $bodyRange) {
                    // A metadata line may repeat the post's metadata row as a whole.
                    if ($metadataLine && array() !== $postIndex->children($bodyRange)) continue;
                    $body = substr($postIndex->markup, $bodyRange['offset'], $bodyRange['length']);
                    if ('' !== $text && $text === ListingExcerptProjection::text($body)) {
                        if ($optional) return null;
                        continue 3;
                    }
                }
                $shape = array(PostBlocks::sourceAttributes($leaf), $match[1]);
                if (null !== $signature && $signature !== $shape) {
                    if ($optional) return null;
                    continue 2;
                }
                $signature = $shape;
                $values[] = $match[2];
            }
            $foldedValues = array();
            foreach ($foldedCards as $card) $foldedValues[$card['post']['source_path']] = ListingFieldProjection::content(array((string) $card['leaves'][$first['offset']]));
            $foldedDiffers = array_filter($foldedValues, static fn(string $value): bool => ListingExcerptProjection::text($value) !== ListingExcerptProjection::text($values[0]));
            if (count(array_unique($values)) < 2 && array() === $foldedDiffers) continue;
            $key = 'blocks_engine_listing_labels_' . substr(hash('sha256', $first['markup'] . ':' . $index), 0, 12);
            $bound[$first['offset']] = ListingFieldProjection::paragraph($first['markup'], PostBlocks::sourceAttributes($first['markup']), $key, $values[0]);
            foreach ($cards as $cardIndex => $card) $fields[$card['post']['source_path']][$key] = $values[$cardIndex];
            foreach ($foldedValues as $source => $value) $fields[$source][$key] = $value;
        }
        return $bound;
    }

    /**
     * A card line around its post's author or date. The author's name is a
     * dynamic block when every card names its own post's proven author. Copy
     * beside the dynamic blocks that differs between cards (an author no
     * evidence proves) binds per post, so no post repeats another's.
     *
     * @param list<array<string,mixed>> $cards
     * @param list<array{markup:string,offset:int}> $leaves The line's leaf in each card.
     * @param list<array<string,mixed>> $foldedCards
     * @param array<string,array<string,string>> $fields
     * @return string|null Null when the line needs no binding of its own.
     */
    private function datedOrBylineRow(string $markup, array $cards, array $leaves, array $foldedCards, array &$fields): ?string
    {
        if ('paragraph' !== PostBlocks::sourceBlockName($leaves[0]['markup'])) return null;
        $lines = array();
        foreach ($cards as $cardIndex => $card) {
            if ($this->isLinkedCardTitle($markup, $card, $leaves[$cardIndex]['offset'])) return null;
            $lines[] = array($leaves[$cardIndex]['markup'], $card['post'], $card['route']);
        }
        foreach ($foldedCards as $card) if (null !== $card['leaves'][$leaves[0]['offset']]) $lines[] = array($card['leaves'][$leaves[0]['offset']], $card['post'], $card['route']);
        $rows = array_map(fn(array $line): ?array => self::rowParts($this->cardAuthor($line[0], $line[1])), $lines);
        $byline = !in_array(null, $rows, true) && 1 === count(array_unique(array_column($rows, 'blocks'), SORT_REGULAR));
        if (!$byline) {
            $dated = function (array $line): ?array {
                $postIndex = new BlockMarkupIndex((string) ($line[1]['canonical_block_markup'] ?? ''));
                return 'date' === $this->classifyCardBlock($line[0], $line[1], $line[2], $postIndex) ? self::rowParts($this->cardDate($line[0], $line[1], $line[2])) : null;
            };
            if (array() === ($dated($lines[0])['copy'] ?? array())) return null;
            $rows = array_map($dated, $lines);
        }
        $template = $rows[0]['markup'];
        $bound = false;
        foreach (array_reverse($rows[0]['copy'], true) as $slot => $copy) {
            $text = ListingExcerptProjection::text($copy['markup']);
            $values = array();
            $differs = false;
            foreach ($rows as $lineIndex => $row) {
                // A line whose own date is not proven still tells whether it shares this copy.
                $own = null === $row && str_contains(ListingExcerptProjection::text($lines[$lineIndex][0]), $text) ? $copy : ($row['copy'][$slot] ?? null);
                $values[$lines[$lineIndex][1]['source_path']] = null === $own ? '' : ListingFieldProjection::content(array($own['markup']));
                $differs = $differs || $text !== ListingExcerptProjection::text($own['markup'] ?? '');
            }
            if (!$differs) continue;
            $bound = true;
            $key = 'blocks_engine_listing_labels_' . substr(hash('sha256', $rows[0]['markup'] . ':' . $slot), 0, 12);
            $template = substr_replace($template, ListingFieldProjection::paragraph($copy['markup'], PostBlocks::sourceAttributes($copy['markup']), $key, ListingFieldProjection::content(array($copy['markup']))), $copy['offset'], strlen($copy['markup']));
            foreach ($values as $source => $value) $fields[$source][$key] = $value;
        }
        return $byline || $bound ? $template : null;
    }

    /**
     * A line split around its dynamic blocks: their names, and the copy
     * paragraph at each place before, between or after them.
     *
     * @return array{markup:string,blocks:list<string>,copy:array<int,array{markup:string,offset:int}>}|null
     */
    private static function rowParts(?string $markup): ?array
    {
        if (null === $markup) return null;
        $index = new BlockMarkupIndex($markup);
        $root = $index->ranges()[0];
        $blocks = array();
        $copy = array();
        foreach ($index->children($root) ?: array($root) as $range) {
            $slice = substr($markup, $range['offset'], $range['length']);
            if ('paragraph' === PostBlocks::sourceBlockName($slice)) $copy[count($blocks)] = array('markup' => $slice, 'offset' => $range['offset']);
            else $blocks[] = PostBlocks::sourceBlockName($slice);
        }
        return array('markup' => $markup, 'blocks' => $blocks, 'copy' => $copy);
    }

    /**
     * A card line naming its post's proven author, with the name and the
     * post's date as dynamic blocks.
     *
     * @param array<string,mixed> $post
     */
    private function cardAuthor(string $slice, array $post): ?string
    {
        $name = $this->authors[$post['source_path'] ?? ''] ?? '';
        if ('' === $name || !str_contains(ListingExcerptProjection::text($slice), $name)) return null;
        $format = $this->cardDates?->format($slice);
        if (in_array($name, array_map(ListingExcerptProjection::text(...), array_column($this->anchors($slice), 'text')), true)) {
            $author = PostBlocks::author($slice, $post, true, $format);
            return $slice === $author ? null : $author;
        }
        return PostBlocks::unlinkedAuthor($slice, $name, $post, true, $format);
    }

    /** @param array<string,mixed> $post */
    private function cardDate(string $slice, array $post, string $route): string
    {
        return PostBlocks::date($slice, listingCard: true, linkToPost: array() !== $this->anchors($slice) && $this->linksOnlyToRoute($slice, $route), format: $this->cardDates?->format($slice), post: $post);
    }

    /**
     * The outermost card containers that render only the card's own post body:
     * their article payload matches the post's own, or every leaf is proven
     * to be an article leaf by classifyCardBlock() and at least one has text.
     * transformRange() renders such a container as core/post-content.
     *
     * @param array<string,mixed> $post
     * @return array<int,true> Container offsets within the card.
     */
    private function postBodyRanges(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $cardIndex, array $post, string $route): array
    {
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($post['canonical_block_markup'] ?? ''));
        // A matching article boundary owns the entire payload, including
        // prose that resembles card metadata and empty layout blocks.
        $cardBody = self::articleBody($cardIndex);
        $postBody = self::articleBody($postIndex);
        if (null !== $cardBody && 0 !== $cardBody['offset']) {
            $payload = self::articlePayload($cardIndex, $cardBody);
            if (array() !== $payload && $payload === self::articlePayload($postIndex, $postBody)) return array($cardBody['offset'] => true);
        }
        $articleLeaves = array();
        $shareEnd = 0;
        foreach ($postIndex->ranges() as $range) {
            if ($range['offset'] < $shareEnd) continue;
            if (self::isShareControl(substr($postIndex->markup, $range['offset'], $range['length']))) {
                $shareEnd = $range['offset'] + $range['length'];
                continue;
            }
            if (null !== $postBody && ($range['offset'] <= $postBody['offset'] || $range['offset'] >= $postBody['offset'] + $postBody['length'])) continue;
            if (array() !== $postIndex->children($range)) continue;
            $articleLeaves[self::leafIdentity(substr($postIndex->markup, $range['offset'], $range['length']))] = true;
        }
        if (array() === $articleLeaves) return array();
        $ranges = $cardIndex->ranges();
        // Each leaf of the card: whether it is an article leaf, and whether it
        // proves so by visible text.
        $leaves = array();
        $shareEnd = 0;
        foreach ($ranges as $range) {
            if ($range['offset'] < $shareEnd) continue;
            if (self::isShareControl(substr($cardIndex->markup, $range['offset'], $range['length']))) {
                // A matching menu in the single post is not article prose.
                $shareEnd = $range['offset'] + $range['length'];
                $leaves[] = array('offset' => $range['offset'], 'body' => false, 'text' => true, 'excerpt' => false);
                continue;
            }
            if (array() !== $cardIndex->children($range)) continue;
            $leaf = substr($cardIndex->markup, $range['offset'], $range['length']);
            $identity = self::leafIdentity($leaf);
            $excerpt = 'paragraph' === PostBlocks::sourceBlockName($leaf) && ListingExcerptProjection::matches($leaf, $post);
            $leaves[] = array('offset' => $range['offset'], 'body' => !$this->isInlineMedia($leaf) && isset($articleLeaves[$identity]) && array() === $this->anchors($leaf) && 'body' === $this->classifyCardBlock($leaf, $post, $route, $postIndex), 'text' => '' !== ListingExcerptProjection::text($leaf), 'excerpt' => $excerpt);
        }
        $bodies = array();
        $end = -1;
        // The card root carries the title; only a container inside it can be the body.
        foreach (array_slice($ranges, 1) as $range) {
            if ($range['offset'] < $end || array() === $cardIndex->children($range)) continue;
            $text = false;
            foreach ($leaves as $leaf) {
                if ($leaf['offset'] < $range['offset'] || $leaf['offset'] >= $range['offset'] + $range['length']) continue;
                if (!$leaf['body']) continue 2;
                // A wrapper holding only the declared excerpt is not a body
                // slot, even if the excerpt is also the first body paragraph.
                $text = $text || ($leaf['text'] && !$leaf['excerpt']);
            }
            if (!$text) continue;
            $bodies[$range['offset']] = true;
            $end = $range['offset'] + $range['length'];
        }
        return $bodies;
    }

    /** @param array<string,mixed> $card @return list<array{offset:int,markup:string,paragraphs:list<string>}> */
    private function linkedMetadataGroups(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $card): array
    {
        $markup = $index->markup;
        $linked = array();
        foreach ($index->ranges() as $range) {
            if ($range['offset'] <= $card['offset'] || $range['offset'] + $range['length'] >= $card['offset'] + $card['length']) continue;
            $paragraph = substr($markup, $range['offset'], $range['length']);
            $anchors = $this->anchors($paragraph);
            if ('paragraph' === PostBlocks::sourceBlockName($paragraph) && ListingFieldProjection::isLinkedMetadata($paragraph) && array() !== $anchors && !ListingExcerptProjection::matches($paragraph, $card['post']) && !array_filter($anchors, static fn(array $anchor): bool => self::hrefMatchesRoute($anchor['href'], $card['route']))) $linked[$range['offset']] = $range;
        }
        $groups = array();
        $grouped = array();
        foreach ($index->ranges() as $range) {
            if ($range['offset'] <= $card['offset'] || $range['offset'] + $range['length'] >= $card['offset'] + $card['length']) continue;
            $slice = substr($markup, $range['offset'], $range['length']);
            if ('group' !== PostBlocks::sourceBlockName($slice)) continue;
            $children = $index->children($range);
            if (array() === $children || array_filter($children, static fn(array $child): bool => !isset($linked[$child['offset']]))) continue;
            $groups[$range['offset']] = array('offset' => $range['offset'], 'markup' => $slice, 'paragraphs' => array_map(static fn(array $child): string => substr($markup, $child['offset'], $child['length']), $children), 'ranges' => $children);
            foreach ($children as $child) $grouped[$child['offset']] = true;
        }
        // A linked label row beside other card fields (a category list next
        // to the date) binds on its own.
        foreach (array_diff_key($linked, $grouped) as $offset => $range) {
            $groups[$offset] = array('offset' => $offset, 'markup' => substr($markup, $offset, $range['length']), 'paragraphs' => array(substr($markup, $offset, $range['length'])), 'ranges' => array($range));
        }
        ksort($groups);
        return array_values($groups);
    }

    /**
     * A card's prose that links only to its own post is that post's excerpt as
     * the source authored it, often a truncation of the body or a summary the
     * body does not contain. It binds only when every card carries one: the
     * excerpt block would generate text for a post whose excerpt is empty.
     *
     * @param list<array<string,mixed>> $cards
     * @param array<string,bool> $sharedText
     * @return array{excerpts:array<string,string>,leaves:array<int,int>,opaque:bool}|null
     */
    private function authoredExcerpts(string $markup, array $cards, array $sharedText): ?array
    {
        // Own-link prose by card and by the wrapper it sits in; the title is
        // own-link prose too, so the excerpt is the slot no card titles.
        $slots = array();
        $titled = array();
        foreach ($cards as $cardIndex => $card) {
            $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']);
            $paragraphs = self::bodyTexts($postIndex, $card['post']);
            $slice = substr($markup, $card['offset'], $card['length']);
            $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
            foreach ($index->ranges() as $range) {
                if (array() !== $index->children($range)) continue;
                $leaf = substr($slice, $range['offset'], $range['length']);
                $text = ListingExcerptProjection::text($leaf);
                $anchors = $this->anchors($leaf);
                // A slot can mix declared descriptions, clipped body text,
                // and summaries shown only on listings (including code blocks).
                if (!in_array(PostBlocks::sourceBlockName($leaf), self::SUMMARY_BLOCKS, true)) continue;
                $cut = ListingExcerptProjection::matches($leaf, $card['post']) || (array() === $anchors && (ListingExcerptProjection::isFlattenedBodyPrefix($text, $paragraphs)
                    || ListingExcerptProjection::isCutSummary($text, $card['post'], $paragraphs)));
                $listed = array() === $anchors && isset($this->listedSummaries[$card['post']['source_path']][$text]) && !isset($this->metadataRowTexts($postIndex, $card['post'])[$text]);
                // The prose is the link itself, not text under a linked wrapper.
                if (!$cut && !$listed && ('' === $text || 1 !== preg_match('/<p\b[^>]*>\s*<a\b[^>]*>.*<\/a>\s*<\/p>/s', $leaf) || array_filter($anchors, static fn(array $anchor): bool => !self::hrefMatchesRoute($anchor['href'], $card['route'])))) continue;
                $parent = $index->parent($range);
                $slot = null === $parent ? '' : (string) (PostBlocks::sourceAttributes(substr($slice, $parent['offset'], $parent['length']))['className'] ?? '');
                $slot = trim(preg_replace('/(?:^|\s)blocks-engine-editor-anchor-\S+/', '', $slot) ?? $slot);
                // An optional sibling can prevent wrapper coalescing on some
                // cards. A proven summary's own authored class is more stable
                // than the resulting parent in that case.
                if ($cut) {
                    $classes = array_filter(self::blockClasses($leaf), static fn(string $class): bool => '' !== $class && !preg_match('/^(?:blocks-engine-|be-|has-|is-)/', $class));
                    if (array() !== $classes) $slot = implode(' ', $classes);
                }
                $kind = $this->classifyCardBlock($leaf, $card['post'], $card['route'], $postIndex, $sharedText);
                if ('title' === $kind) $titled[$slot] = true;
                // An excerpt may repeat a whole body paragraph verbatim.
                if ($cut || in_array($kind, array('unbound', 'body'), true)) {
                    $slots[$slot][$cardIndex][] = array('text' => $text, 'offset' => $range['offset'], 'opaque' => $cut ? !ListingExcerptProjection::matches($leaf, $card['post']) && ListingExcerptProjection::endsInEllipsis($text) : $listed);
                }
            }
        }
        $slots = array_filter(array_diff_key($slots, $titled), static fn(array $texts): bool => count($texts) === count($cards) && !array_filter($texts, static fn(array $found): bool => 1 !== count($found)));
        if (1 !== count($slots)) return null;
        $excerpts = array();
        $leaves = array();
        $opaque = false;
        foreach (reset($slots) as $cardIndex => [$found]) {
            $source = $cards[$cardIndex]['post']['source_path'];
            // A post shows one excerpt wherever it is listed.
            if ($found['text'] !== ($this->authoredExcerpts[$source] ?? $found['text'])) return null;
            $excerpts[$source] = $found['text'];
            $leaves[$cards[$cardIndex]['offset']] = $found['offset'];
            $opaque = $opaque || $found['opaque'];
        }
        return array('excerpts' => $excerpts, 'leaves' => $leaves, 'opaque' => $opaque);
    }

    /** @param array<string,mixed> $card */
    private function isExcerptCard(string $markup, array $card, array $sharedText = array()): bool
    {
        $description = false;
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']);
        $slice = substr($markup, $card['offset'], $card['length']);
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice))->ranges() as $range) {
            $paragraph = substr($slice, $range['offset'], $range['length']);
            if ('paragraph' !== PostBlocks::sourceBlockName($paragraph)) continue;
            if (ListingExcerptProjection::matches($paragraph, $card['post'])) { $description = true; continue; }
            if (isset($this->metadataRowTexts($postIndex, $card['post'])[ListingExcerptProjection::text($paragraph)])) continue;
            if ('' !== ListingExcerptProjection::text($paragraph) && !$this->isInlineMedia($paragraph) && 'body' === $this->classifyCardBlock($paragraph, $card['post'], $card['route'], $postIndex, $sharedText) && !ListingFieldProjection::isLinkedMetadata($paragraph)) return false;
        }
        return $description;
    }

    /**
     * @param array{offset:int,length:int} $range
     * @param array<string,mixed> $post
     * @param array<string,true> $sharedText
     * @param array<int,true> $bodyOffsets Proven body offsets in the document index.
     * @return array{markup:string,title:bool,content:bool}|null
     */
    private function transformRange(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex, array $range, array $post, string $route, int $excerptLength = 0, array $boundGroups = array(), bool $linkedContainer = false, array $sharedText = array(), array $bodyOffsets = array(), ?string &$failure = null): ?array
    {
        if (isset($bodyOffsets[$range['offset']])) return array('markup' => '<!-- wp:post-content /-->', 'title' => false, 'content' => true);
        $markup = $index->markup;
        $slice = substr($markup, $range['offset'], $range['length']);
        if (isset($boundGroups[$range['offset']])) return array('markup' => $boundGroups[$range['offset']], 'title' => false, 'content' => false);
        if (self::isShareControl($slice)) {
            // An unrecognized popup cannot safely repeat its captured IDs or links.
            $failure = 'share_control';
            return null;
        }
        $picture = $this->cardPictures[$slice] ?? null;
        if (is_string($picture)) return array('markup' => $picture, 'title' => false, 'content' => false);
        // Neither the thumbnail nor shared: repeating one post's picture, or
        // the article in its place, would be wrong for the other posts.
        if (false === $picture) {
            $failure = 'image_markup';
            return null;
        }
        $className = (string) (PostBlocks::sourceAttributes($slice)['className'] ?? '');
        if (preg_match('/\b(?:social|share-button|twitter-share)\b/', $className)) {
            return array('markup' => '', 'title' => false, 'content' => false);
        }
        if (preg_match('/\bseparator\b/', $className)) {
            return array('markup' => $slice, 'title' => false, 'content' => false);
        }
        $children = $index->children($range);
        if (isset(PostBlocks::sourceAttributes($slice)['wrappers'])) {
            foreach (PostBlocks::sourceAttributes($slice)['wrappers'] ?? array() as $wrapper) {
                if ('a' === ($wrapper['tagName'] ?? '') && self::hrefMatchesRoute((string) ($wrapper['attributes']['href'] ?? ''), $route)) $linkedContainer = true;
            }
        }
        // A stretched-link group is the source card link's box: its carrier
        // link to this post makes the whole card the link, as a wrapper does.
        if (self::isStretchedLinkCard($className) && array() !== array_filter($this->anchors($slice), static fn(array $anchor): bool => self::hrefMatchesRoute($anchor['href'], $route))) $linkedContainer = true;
        if (array() === $children) {
            if ('paragraph' === PostBlocks::sourceBlockName($slice) && '' === ListingExcerptProjection::text($slice)) {
                foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
                    $identity = $node['attributes'] ?? array();
                    if ('a' === ($node['name'] ?? '') && self::hrefMatchesRoute((string) ($identity['href'] ?? ''), $route) && 'true' === ($identity['aria-hidden'] ?? '') && '-1' === ($identity['tabindex'] ?? '')) {
                        $attrs = array('className' => trim((string) ($identity['class'] ?? '') . ' blocks-engine-listing-overlay'), 'content' => '<span aria-hidden="true"></span>');
                        return array('markup' => '<!-- wp:read-more ' . BlockAttributes::encode($attrs) . ' /-->', 'title' => false, 'content' => false);
                    }
                }
            }
            if ($excerptLength > 0 && 'paragraph' === PostBlocks::sourceBlockName($slice) && ListingExcerptProjection::matches($slice, $post)) {
                return array('markup' => self::excerptBlock($slice, $excerptLength), 'title' => false, 'content' => false);
            }
            $kind = $this->classifyCardBlock($slice, $post, $route, $postIndex, $sharedText);
            // An unbound media leaf cannot be replaced by post-content: the
            // card may own media which the article body does not render.
            if ('body' === $kind && $this->isInlineMedia($slice)) $kind = 'chrome';
            // Identical textless media across every card is decorative chrome.
            if ('body' === $kind && '' === ListingExcerptProjection::text($slice) && isset($sharedText[self::leafIdentity($slice)])) $kind = 'chrome';
            if ($linkedContainer && ('heading' === PostBlocks::sourceBlockName($slice) || self::printsTitle($slice, $post))) {
                $kind = 'title';
            } elseif ($linkedContainer && 'image' === PostBlocks::sourceBlockName($slice) && null !== PostBlocks::leadImage($slice)) {
                $kind = 'featured-image';
            }
            if ('title' === $kind) {
                return array('markup' => PostBlocks::title($slice), 'title' => true, 'content' => false);
            }
            if ('date' === $kind) {
                return array('markup' => $this->cardDate($slice, $post, $route), 'title' => false, 'content' => false);
            }
            if ('featured-image' === $kind) {
                return array('markup' => PostBlocks::featuredImage($slice), 'title' => false, 'content' => false);
            }
            if ('body' === $kind && '' !== ListingExcerptProjection::text($slice) && !$this->standsForPostBody($index, $range, $postIndex, $post)) $kind = 'unbound';
            if ('unbound' === $kind) {
                // Repeating an unbound per-post literal is no more truthful than
                // rendering the full article in its place. Decline the listing.
                if (!isset($sharedText[self::leafIdentity($slice)])) {
                    $failure = PostBlocks::sourceBlockName($slice) . '_text';
                    return null;
                }
                $kind = 'chrome';
            }
            // Media and other textless leaves carry no visible text to compare,
            // so they are shared only when every card renders the same markup.
            if ('chrome' === $kind && !isset($sharedText[self::leafIdentity($slice)])) {
                $failure = PostBlocks::sourceBlockName($slice) . '_markup';
                return null;
            }
            if ('permalink' === $kind) {
                $permalink = PostBlocks::permalink($slice);
                if (null !== $permalink) return array('markup' => $permalink, 'title' => false, 'content' => false);
                $kind = 'chrome';
            }
            if ('comments' === $kind || 'chrome' === $kind) {
                return array('markup' => $slice, 'title' => false, 'content' => false);
            }
            if ('skip' === $kind) {
                return array('markup' => '', 'title' => false, 'content' => false);
            }
            return array('markup' => '<!-- wp:post-content /-->', 'title' => false, 'content' => true);
        }
        $foundTitle = false;
        $emittedContent = false;
        $replacements = array();
        foreach ($children as $child) {
            $transformed = $this->transformRange($index, $postIndex, $child, $post, $route, $excerptLength, $boundGroups, $linkedContainer, $sharedText, $bodyOffsets, $failure);
            if (null === $transformed) return null;
            $foundTitle = $foundTitle || $transformed['title'];
            if ($transformed['content'] && $emittedContent) {
                $replacements[] = array('offset' => $child['offset'], 'length' => $child['length'], 'markup' => '');
                continue;
            }
            if ($transformed['content']) {
                $emittedContent = true;
            }
            $replacements[] = array('offset' => $child['offset'], 'length' => $child['length'], 'markup' => $transformed['markup']);
        }
        usort($replacements, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
        foreach ($replacements as $replacement) {
            $relative = $replacement['offset'] - $range['offset'];
            $slice = substr($slice, 0, $relative) . $replacement['markup'] . substr($slice, $relative + $replacement['length']);
        }
        // Native query slots own their per-post links. A retained source card
        // shell must not wrap them in the first post's static destination.
        $attrs = PostBlocks::sourceAttributes($slice);
        if (isset($attrs['wrappers'])) {
            $changed = false;
            $linkedWrappers = array();
            foreach ($attrs['wrappers'] as $index => &$wrapper) {
                if ('a' === ($wrapper['tagName'] ?? '') && self::hrefMatchesRoute((string) ($wrapper['attributes']['href'] ?? ''), $route)) {
                    $linkedWrappers[$index] = true;
                    $wrapper['tagName'] = 'div';
                    unset($wrapper['attributes']['href'], $wrapper['attributes']['target'], $wrapper['attributes']['rel']);
                    $changed = true;
                }
            }
            unset($wrapper);
            if ($changed) {
                // Rebuild from the declared wrappers and transformed children.
                // Replacing the first <a> with wrapper[0] duplicates outer boxes.
                $sliceIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
                $ranges = $sliceIndex->ranges();
                $inner = '';
                foreach ($sliceIndex->children($ranges[0]) as $child) $inner .= substr($slice, $child['offset'], $child['length']);
                preg_match('/^<!-- wp:([^ ]+)/', $slice, $name);
                foreach (array_reverse($attrs['wrappers'], true) as $index => $wrapper) {
                    $image = self::backgroundImage($wrapper);
                    if (null !== $image && self::postHasLeadImage($post, $image)) {
                        // Keep the authored box/styles on a shell. Core Cover's
                        // flex layout and minimum height would change this box.
                        // A native featured-image slot is positioned as its background.
                        $wrapper['attributes']['style'] = trim(preg_replace('/background-image\\s*:\\s*url\\(.*?\\)\\s*;?/i', '', $wrapper['attributes']['style']) ?? '');
                        $inner = '<!-- wp:post-featured-image {"className":"blocks-engine-listing-background"} /-->' . $inner;
                    }
                    if (isset($linkedWrappers[$index])) $wrapper['attributes']['class'] = trim((string) ($wrapper['attributes']['class'] ?? '') . ' blocks-engine-listing-card');
                    if (isset($linkedWrappers[$index])) $inner .= '<!-- wp:read-more {"className":"blocks-engine-listing-overlay","content":"<span aria-hidden=\\"true\\"></span>"} /-->';
                    // The card kept a shell only because a Group cannot save
                    // its <a>. Unlinked, a class-only <div> is a core Group.
                    if (isset($linkedWrappers[$index]) && array() === array_diff_key($wrapper['attributes'] ?? array(), array('class' => true))) {
                        $class = (string) ($wrapper['attributes']['class'] ?? '');
                        $inner = '<!-- wp:group ' . BlockAttributes::encode(array('className' => $class)) . ' --><div class="wp-block-group ' . htmlspecialchars($class, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $inner . '</div><!-- /wp:group -->';
                        continue;
                    }
                    $tag = $wrapper['tagName'];
                    $inner = '<!-- wp:' . $name[1] . ' ' . BlockAttributes::encode(array('wrappers' => array($wrapper))) . ' --><' . $tag . self::wrapperAttributes(array('wrappers' => array($wrapper))) . '>' . $inner . '</' . $tag . '><!-- /wp:' . $name[1] . ' -->';
                }
                $slice = $inner;
            }
        }
        return array('markup' => $slice, 'title' => $foundTitle, 'content' => $emittedContent && !$foundTitle);
    }

    /**
     * Whether a card leaf that repeats a line of the post stands for its body.
     * An event card's time row does not: beside the post's own summary, or in
     * a list that shows only part of the post, rendering the post there would
     * print the whole article inside the card.
     *
     * @param array{offset:int,length:int} $range
     * @param array<string,mixed> $post
     */
    private function standsForPostBody(BlockMarkupIndex $index, array $range, BlockMarkupIndex $postIndex, array $post): bool
    {
        $slice = substr($index->markup, $range['offset'], $range['length']);
        $inList = 'list-item' === PostBlocks::sourceBlockName($slice);
        if (!$inList && (!$this->cardShowsSummary || ListingExcerptProjection::matches($slice, $post))) return true;
        for ($shown = $range; $inList && null !== ($parent = $index->parent($shown)); $shown = $parent) {
            if (!in_array(PostBlocks::sourceBlockName(substr($index->markup, $parent['offset'], $parent['length'])), array('list', 'list-item'), true)) break;
        }
        $text = ListingExcerptProjection::text(substr($index->markup, $shown['offset'], $shown['length']));

        return 2 * mb_strlen($text) >= mb_strlen(implode(' ', self::bodyTexts($postIndex, $post)));
    }

    /** Whether a card prints its post's declared summary. */
    private static function showsSummary(BlockMarkupIndex $index, array $card): bool
    {
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $card['offset'] || $range['offset'] >= $card['offset'] + $card['length'] || array() !== $index->children($range)) continue;
            if (ListingExcerptProjection::matches(substr($index->markup, $range['offset'], $range['length']), $card['post'])) return true;
        }

        return false;
    }

    /** The card's summary leaf as a post-excerpt slot that keeps its presentation. */
    /** Whether a card group carries a stretched link over its whole box. */
    private static function isStretchedLinkCard(string $className): bool
    {
        return in_array('blocks-engine-stretched-link', preg_split('/\s+/', $className) ?: array(), true);
    }

    private static function excerptBlock(string $slice, int $excerptLength): string
    {
        $attrs = PostBlocks::sourceAttributes($slice);
        $blockVisibility = $attrs['metadata']['blockVisibility'] ?? null;
        unset($attrs['metadata']);
        if (null !== $blockVisibility) $attrs['metadata']['blockVisibility'] = $blockVisibility;
        $attrs['metadata']['blocksEngineListingExcerpt'] = true;
        $attrs['excerptLength'] = $excerptLength;
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' blocks-engine-authored-excerpt');
        return '<!-- wp:post-excerpt ' . BlockAttributes::encode($attrs) . ' /-->';
    }

    /**
     * @param list<array<string,mixed>> $cards
     * @param array<string> $childClasses
     */
    private static function hasMergedCardGroup(string $parent, array $cards, string $markup, array $childClasses, int $sourceOffset): bool
    {
        $classes = array_filter(self::blockClasses($parent), static fn(string $class): bool => !str_starts_with($class, 'blocks-engine-editor-anchor-'));
        if (array() === $classes) return false;
        foreach ($cards as $card) {
            if ($sourceOffset === $card['offset']) continue;
            $peer = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex(substr($markup, $card['offset'], $card['length']));
            foreach ($peer->ranges() as $range) {
                $slice = substr($peer->markup, $range['offset'], $range['length']);
                if ('group' === PostBlocks::sourceBlockName($slice) && !array_diff($classes, self::blockClasses($slice)) && !array_diff($childClasses, self::blockClasses($slice))) return true;
            }
        }
        return false;
    }

    private static function shareIdentity(string $markup): string
    {
        // A control box and a literal button can lower the same decorative
        // trigger icon with different spans and padding. Compare the icon
        // asset and accessible label, and still compare the complete menu.
        $markup = preg_replace_callback('~(<summary\b[^>]*>)(.*?)(</summary>)~s', static function (array $match): string {
            if ('' !== ListingExcerptProjection::text($match[2]) || !preg_match('~^(?:\s|</?span\b[^>]*>|<img\b[^>]*>)+$~', $match[2])) return $match[0];
            foreach (HtmlMarkupParser::htmlMarkupNodes($match[2]) as $node) {
                $allowed = 'img' === ($node['name'] ?? null) ? array('src', 'alt', 'class', 'style') : array('class', 'style');
                if (array_diff(array_keys($node['attributes'] ?? array()), $allowed)) return $match[0];
            }
            $icon = PostBlocks::leadImage($match[2]);
            if (null === $icon || '' !== $icon['alt']) return $match[0];
            return $match[1] . PostBlocks::imageIdentity($icon) . $match[3];
        }, $markup) ?? $markup;
        return ChromeIdentity::markup($markup);
    }

    /**
     * The share trigger's anchor identifies a control, not a permalink to the captured post.
     *
     * @param array{offset:int,length:int} $range
     */
    public static function isShareTrigger(string $slice, BlockMarkupIndex $index, array $range): bool
    {
        if (!in_array('sharing-button', self::blockClasses($slice), true) || null === self::shareSummary($slice, PostBlocks::sourceAttributes($slice))) return false;
        for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) {
            if (self::isShareControl(substr($index->markup, $parent['offset'], $parent['length']))) return true;
        }
        return false;
    }

    private static function isShareControl(string $slice): bool
    {
        return in_array('post-share-buttons', self::blockClasses($slice), true)
            && str_contains($slice, 'share-buttons-container') && str_contains($slice, 'sharing-button');
    }

    private static function shareDisclosure(string $slice): ?string
    {
        if (!self::isShareControl($slice)) return null;
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
        $trigger = $panel = $dialog = $panelDialog = $list = null;
        foreach ($index->ranges() as $range) {
            $block = substr($slice, $range['offset'], $range['length']);
            $classes = self::blockClasses($block);
            $attrs = PostBlocks::sourceAttributes($block);
            if (in_array('sharing-button', $classes, true)) {
                $candidate = self::shareSummary($block, $attrs);
                if (null === $candidate || null !== $trigger) return null;
                $trigger = $candidate;
            }
            $adopted = $attrs['metadata']['blocksEngineDialog'] ?? null;
            if (true === ($adopted['adopt'] ?? null) && 'dropdown' === ($adopted['attributes']['data-blocks-engine-presentation'] ?? null)) {
                if (null !== $dialog) return null;
                $dialog = $adopted['attributes'];
                $panelDialog = $range;
            }
            $wrapper = $attrs['wrappers'][0] ?? array();
            $nativeList = 'list' === PostBlocks::sourceBlockName($block) && empty($attrs['ordered']);
            if (!$nativeList && 'ul' !== ($attrs['tagName'] ?? $wrapper['tagName'] ?? null)) continue;
            $listClasses = preg_split('/\s+/', $wrapper['attributes']['class'] ?? implode(' ', $classes)) ?: array();
            if (!in_array('share-buttons', $listClasses, true)) continue;
            if (null !== $panel) return null;
            $list = $range;
            $items = '';
            foreach ($index->children($range) as $child) $items .= substr($slice, $child['offset'], $child['length']);
            if ('' === $items) return null;
            $panel = $nativeList
                ? '<!-- wp:list {"className":"share-buttons"} --><ul class="wp-block-list share-buttons">' . $items . '</ul><!-- /wp:list -->'
                : '<!-- wp:group {"tagName":"ul","className":"share-buttons"} --><ul class="wp-block-group share-buttons">' . $items . '</ul><!-- /wp:group -->';
        }
        if (null === $trigger || null === $panel) return null;
        // The list Group is the dialog itself, or sits directly in its shell.
        if (isset($trigger['target']) && (!in_array($panelDialog, array($list, $index->parent($list)), true) || $trigger['target'] !== ($dialog['id'] ?? null)
            || !in_array($trigger['id'], preg_split('/\s+/', (string) ($dialog['data-blocks-engine-triggers'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), true))) return null;
        // Details owns the toggle. Strip IDs and references from both halves,
        // including references to the discarded control and dialog envelopes.
        $ids = self::instanceIds($slice);
        $summary = self::withoutInstanceIds($trigger['content'], $ids);
        $panel = self::withoutInstanceIds($panel, $ids);
        $class = 'blocks-engine-listing-share ' . implode(' ', self::blockClasses($slice));
        return '<!-- wp:details ' . BlockAttributes::encode(array('className' => $class)) . ' --><details class="wp-block-details ' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"><summary aria-label="' . htmlspecialchars($trigger['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $summary . '</summary>' . $panel . '</details><!-- /wp:details -->';
    }

    /** @param array<string,mixed> $attrs @return array{label:string,content:string,target?:string,id?:string}|null */
    private static function shareSummary(string $block, array $attrs): ?array
    {
        $box = $attrs['metadata']['blocksEngineControlBox'] ?? null;
        if (!isset($box[CaptureEvidence::DIALOG_TRIGGER]) && preg_match('~<button\b([^>]*)>(.*?)</button>~s', $block, $match)) {
            $label = preg_match('/\s(?:aria-label|title)="([^"]+)"/', $match[1], $labelMatch) ? $labelMatch[1] : 'Share';
            return array('label' => html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'content' => $match[2]);
        }
        $target = $box[CaptureEvidence::DIALOG_TRIGGER] ?? '';
        $id = $box['id'] ?? '';
        if ('group' !== PostBlocks::sourceBlockName($block) || 'button' !== ($box['role'] ?? null)
            || !is_string($target) || '' === $target || $target !== ($box['aria-controls'] ?? null) || !is_string($id) || '' === $id) return null;
        // The group only supplies artwork here; the Details summary owns the
        // interaction. Keep inline artwork, not nested Group/Image blocks.
        $html = (string) preg_replace('/<!--.*?-->/s', '', $block);
        if (!preg_match('~^\s*<div\b[^>]*>(.*)</div>\s*$~s', $html, $match)) return null;
        $content = (string) preg_replace('~<(/?)(?:div|figure)(?=[\s>])~i', '<$1span', $match[1]);
        foreach (HtmlMarkupParser::htmlMarkupNodes($content) as $node) {
            if ('tag' === $node['kind'] && !in_array($node['name'], array('span', 'img'), true)) return null;
        }
        $label = (string) ($box['aria-label'] ?? $box[CaptureEvidence::DISCLOSURE_LABEL] ?? 'Share');
        return array('label' => $label, 'content' => $content, 'target' => $target, 'id' => $id);
    }

    private function isInlineMedia(string $slice): bool
    {
        return !in_array(PostBlocks::sourceBlockName($slice), array('image', 'gallery', 'video', 'audio', 'embed', 'media-text', 'cover'), true)
            && 1 === preg_match('/<(?:img|video|picture|audio)\b/i', $slice . (string) (PostBlocks::sourceAttributes($slice)['content'] ?? ''));
    }

    /** @param array<string,mixed> $wrapper */
    private static function backgroundImage(array $wrapper): ?string
    {
        $style = (string) ($wrapper['attributes']['style'] ?? '');
        if (!preg_match('/background-image\\s*:\\s*url\\(\\s*["\' ]?([^"\')]+)["\' ]?\\s*\\)/i', $style, $match)) return null;
        return trim($match[1]);
    }

    /** @param array<string,mixed> $post */
    private static function postHasLeadImage(array $post, string $image): bool
    {
        $names = static fn(?array $lead): bool => null !== $lead && $image === (isset($lead['asset_token']) ? WordPressSitePlan::TOKEN_PREFIX . $lead['asset_token'] . '}}' : $lead['source_url']);
        if ($names($post['metadata']['featured_image'] ?? null)) return true;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($post['canonical_block_markup'] ?? '')))->ranges() as $range) {
            $slice = substr($post['canonical_block_markup'], $range['offset'], $range['length']);
            if ('image' !== PostBlocks::sourceBlockName($slice)) continue;
            return $names(PostBlocks::leadImage($slice));
        }
        return false;
    }

    /**
     * Capture geometry on the card roots that differs between cards places
     * each card among its siblings (a runtime masonry or absolute layout).
     * One post template repeats one card for every post, so no card's
     * placement applies to all of them: the loop's cards flow instead.
     *
     * @param array<int,array{offset:int,length:int}> $cards @return array<string,true>
     */
    private static function perCardPlacement(string $markup, array $cards): array
    {
        $placements = array();
        foreach ($cards as $card) {
            $className = (string) (PostBlocks::sourceAttributes(substr($markup, $card['offset'], $card['length']))['className'] ?? '');
            preg_match_all(self::GEOMETRY_CLASS, $className, $matches);
            $geometry = $matches[0];
            sort($geometry);
            $placements[implode(' ', $geometry)] = $geometry;
        }
        if (2 > count($placements)) return array();
        return array_fill_keys(array_merge(...array_values($placements)), true);
    }

    /**
     * Visible texts of the post's leaf blocks.
     *
     * @return array<string,true>
     */
    private function leafTexts(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex): array
    {
        if (isset($this->leafTextsByIndex[$postIndex])) return $this->leafTextsByIndex[$postIndex];
        $texts = array();
        foreach ($postIndex->ranges() as $range) {
            if (array() === $postIndex->children($range)) $texts[ListingExcerptProjection::text(substr($postIndex->markup, $range['offset'], $range['length']))] = true;
        }
        unset($texts['']);
        return $this->leafTextsByIndex[$postIndex] = $texts;
    }

    /**
     * @param array<string,mixed> $post
     * @return list<string> Visible body leaves in order.
     */
    private static function bodyTexts(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $post): array
    {
        $body = self::articleBody($index);
        $texts = array();
        // A disclosure summary is visible inline markup in its parent block,
        // not a leaf block. Keep it in the same reading order as the leaves.
        $summaries = array();
        preg_match_all('~<summary\b[^>]*>(.*?)</summary>~is', $index->markup, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[1] as [$summary, $offset]) {
            if (null !== $body && ($offset <= $body['offset'] || $offset >= $body['offset'] + $body['length'])) continue;
            $summaries[$offset] = ListingExcerptProjection::text($summary);
        }
        foreach ($index->ranges() as $range) {
            if (null !== $body && ($range['offset'] <= $body['offset'] || $range['offset'] >= $body['offset'] + $body['length'])) continue;
            if (array() !== $index->children($range)) continue;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            $text = ListingExcerptProjection::text($slice);
            if (null === $body && 'heading' === PostBlocks::sourceBlockName($slice) && $text === ($post['title'] ?? null)) {
                $texts = array();
                continue;
            }
            // A lowered embed can expose a fallback URL that wasn't prose in
            // the source summary. It does not contribute a body text leaf.
            if ('embed' === PostBlocks::sourceBlockName($slice) && $text === (PostBlocks::sourceAttributes($slice)['url'] ?? null)) continue;
            $texts[$range['offset']] = $text;
        }
        if (array() !== $texts) $texts += array_filter($summaries, static fn(int $offset): bool => $offset >= array_key_first($texts), ARRAY_FILTER_USE_KEY);
        ksort($texts);
        return array_values($texts);
    }

    /** Visible text identifies a card leaf; a textless leaf is identified by its markup. */
    private static function leafIdentity(string $leaf): string
    {
        $text = ListingExcerptProjection::text($leaf);
        // Capture geometry is positional state, and an element id names one
        // instance (each card's own menu button); neither is card identity.
        if ('' === $text) {
            $leaf = preg_replace('/\s*be-inline-geometry-[0-9a-f]+/', '', $leaf) ?? $leaf;
            $leaf = self::withoutInstanceIds($leaf, self::instanceIds($leaf));
        }
        return '' !== $text ? $text : "\0" . $leaf;
    }

    /**
     * Element ids a block declares: HTML `id` attributes, its block `id` or
     * `anchor` attribute, and the authored id a capture keeps as a responsive
     * fragment beside a variant-specific id.
     *
     * @return list<string>
     */
    private static function instanceIds(string $markup): array
    {
        $fragment = preg_quote(\Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence::RESPONSIVE_FRAGMENT, '/');
        preg_match_all('/\s(?:id|' . $fragment . ')=(?:"|\\\\u0022)([^"\\\\]+)(?:"|\\\\u0022)|"name":"' . $fragment . '","value":"([^"\\\\]+)"/', $markup, $html);
        preg_match_all('/"(?:id|anchor)":("(?:[^"\\\\]|\\\\.)+")/', $markup, $block);
        return array_values(array_unique(array_merge(array_filter(array_merge($html[1], $html[2])), array_filter(array_map(static fn(string $json): mixed => json_decode($json), $block[1]), 'is_string'))));
    }

    /**
     * Drop the given ids and every attribute that refers to one of them (a
     * capture fragment, `aria-controls`), in block attributes and in HTML.
     *
     * @param array<string> $ids
     */
    private static function withoutInstanceIds(string $markup, array $ids): string
    {
        if (array() === $ids) return $markup;
        $quoted = implode('|', array_map(static fn(string $id): string => preg_quote($id, '/'), $ids));
        $withoutAnchorClass = static fn(string $value): string => preg_replace('/(?<![\w-])blocks-engine-editor-anchor-(?:' . $quoted . ')(?![\w-]) */', '', $value) ?? $value;
        $html = static function (string $value) use ($quoted, $withoutAnchorClass): string {
            $value = preg_replace('/\s[A-Za-z][\w:.-]*="(?:' . $quoted . ')"/', '', $value) ?? $value;
            return preg_replace_callback('/\sclass="[^"]*"/', static fn(array $match): string => $withoutAnchorClass($match[0]), $value) ?? $value;
        };
        $walk = static function (array $attrs) use (&$walk, $html, $ids, $withoutAnchorClass): array {
            $list = array_is_list($attrs);
            foreach ($attrs as $key => $value) {
                if (is_string($value) && in_array($value, $ids, true)) unset($attrs[$key]);
                elseif (is_array($value) && in_array($value['value'] ?? null, $ids, true)) unset($attrs[$key]);
                elseif (is_array($value)) $attrs[$key] = $walk($value);
                elseif (is_string($value)) $attrs[$key] = in_array($key, array('class', 'className'), true) ? $withoutAnchorClass($value) : $html($value);
            }
            return $list ? array_values($attrs) : $attrs;
        };
        $markup = preg_replace_callback('/<!--\s*wp:(\S+)\s+(\{.*?\})\s*(\/?)-->/s', static function (array $match) use ($walk): string {
            $attrs = json_decode($match[2], true);
            return is_array($attrs) ? '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($walk($attrs)) . ' ' . $match[3] . '-->' : $match[0];
        }, $markup) ?? $markup;
        return implode('', array_map(static fn(string $piece): string => str_starts_with($piece, '<!--') ? $piece : $html($piece), preg_split('/(<!--.*?-->)/s', $markup, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($markup)));
    }

    /** @param array<string,mixed> $attrs */
    private static function wrapperAttributes(array $attrs): string
    {
        $html = '';
        foreach ($attrs['wrappers'][0]['attributes'] ?? array() as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        return $html;
    }

    /** @param array<string,mixed> $post */
    public function classifyCardBlock(string $slice, array $post, string $route, \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex, array $sharedText = array()): string
    {
        $anchors = $this->anchors($slice);
        foreach ($anchors as $anchor) {
            if (str_contains(strtolower($anchor['href']), '#comment') || preg_match('/\bcomments?\b/i', $anchor['text'])) {
                return 'comments';
            }
        }
        $hasRouteLink = false;
        foreach ($anchors as $anchor) {
            if (self::hrefMatchesRoute($anchor['href'], $route)) {
                $hasRouteLink = true;
                break;
            }
        }
        $name = PostBlocks::sourceBlockName($slice);
        if ($hasRouteLink && (in_array($name, array('heading', 'post-title'), true) || (in_array($name, array('paragraph', 'list-item'), true) && self::isPostTitle(ListingExcerptProjection::text($slice), $post)))) {
            return 'title';
        }
        $timestamp = is_string($post['publication_timestamp'] ?? null) ? $post['publication_timestamp'] : null;
        // The entire visible leaf naming this post's publication date is
        // sufficient evidence, even when the date class lives on a surrounding group.
        if (PublicationDate::isPublication(ListingExcerptProjection::text($slice), $post)) {
            return 'date';
        }
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            if ('tag' !== ($node['kind'] ?? null) || !is_int($node['inner_offset'] ?? null)) {
                continue;
            }
            $attributes = ArrayField::array($node, 'attributes');
            $datedTime = null !== $timestamp && 'time' === ($node['name'] ?? '') && is_string($attributes['datetime'] ?? null);
            // A machine-readable datetime proves the slot even when the visible
            // text only carries the day of a timestamp that has a time of day.
            // The text must still be a date: post-date renders a date, so a
            // time of day stamped with the post's day (an event's start time)
            // stays authored content.
            if ($datedTime && PublicationDate::normalize((string) $attributes['datetime']) === $timestamp
                && null !== PublicationDate::fromVisibleText(HtmlMarkupParser::innerText($slice, 'time', $node['inner_offset']))) {
                return 'date';
            }
            if (!PublicationDate::isVisibleElement((string) ($node['name'] ?? ''), $attributes) && !$datedTime) {
                continue;
            }
            $visible = HtmlMarkupParser::innerText($slice, (string) $node['name'], $node['inner_offset']);
            if (null === $timestamp ? null !== PublicationDate::fromVisibleText($visible) : PublicationDate::isPublication($visible, $post)) {
                return 'date';
            }
        }
        if (preg_match('/<(?:iframe|fb:like)\b/i', $slice) || preg_match('/\b(?:blog-social|share-button|twitter-share)\b/', $slice)) {
            return 'skip';
        }
        if ('image' === $name && $hasRouteLink && null !== PostBlocks::leadImage($slice)) {
            return 'featured-image';
        }
        if (in_array($name, array('image', 'gallery', 'video', 'audio', 'embed', 'media-text', 'cover'), true) || preg_match('/<(?:img|video|picture|audio)\b/i', $slice . (string) (PostBlocks::sourceAttributes($slice)['content'] ?? ''))) {
            return 'body';
        }
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '', " \t\n\r\0\x0B\xC2\xA0");
        // A wordless, mediumless link to the card's own post renders nothing;
        // the title already carries the permalink.
        if ('' === $text && array() !== $anchors && !array_filter($anchors, static fn(array $anchor): bool => !self::hrefMatchesRoute($anchor['href'], $route))) {
            return 'skip';
        }
        // An empty named target (a `<a name>` bookmark carrying the post's
        // own id) renders nothing, and its id belongs to one post only.
        if ('' === $text && self::isBookmarkTarget($slice)) return 'skip';
        // A separator class marks a divider only while it renders no words;
        // Blogger also names authored text wrappers "separator".
        if ('' === $text || in_array($name, array('separator', 'spacer'), true) || (preg_match('/\bseparator\b/', (string) (PostBlocks::sourceAttributes($slice)['className'] ?? '')) && !preg_match('/[\p{L}\p{N}]/u', $text))) {
            return 'chrome';
        }
        // Identical card text is chrome, even when the post repeats it. When
        // it links only to the card's own post (a "Read more" button), its
        // link is the post's permalink, not the first card's literal URL.
        if (isset($sharedText[self::leafIdentity($slice)])) {
            return array() !== $anchors && !array_filter($anchors, static fn(array $anchor): bool => !self::hrefMatchesRoute($anchor['href'], $route)) ? 'permalink' : 'chrome';
        }
        // Recognize actual article leaves before considering unbound card text.
        if (isset($this->leafTexts($postIndex)[ListingExcerptProjection::text($slice)])) return 'body';
        // Keep the legacy content-listing contract for paragraphs without an
        // authored summary. Summary cards must never infer body ownership from
        // an otherwise unrecognized text leaf.
        return ListingExcerptProjection::matches($slice, $post) || ('paragraph' === $name && null === ListingExcerptProjection::description($post)) ? 'body' : 'unbound';
    }

    /** @param array<string,mixed> $post */
    private static function printsTitle(string $slice, array $post): bool
    {
        return 'paragraph' === PostBlocks::sourceBlockName($slice) && self::isPostTitle(ListingExcerptProjection::text($slice), $post);
    }

    /**
     * Whether the text is the title the post is imported with, or its
     * document title, which an SEO plugin may have rewritten.
     *
     * @param array<string,mixed> $post
     */
    private static function isPostTitle(string $text, array $post): bool
    {
        foreach (array($post['metadata']['title'] ?? null, $post['title'] ?? null) as $title) {
            if ('' !== $text && is_string($title) && $text === ListingExcerptProjection::text($title)) return true;
        }
        return false;
    }

    /**
     * Whether the leaf is the post's title set in a paragraph of a card that
     * is one link to the post. The link wraps the card, so the leaf has none.
     *
     * @param array{offset:int,length:int,route:string,post:array<string,mixed>} $card
     */
    public function isLinkedCardTitle(string $markup, array $card, int $offset): bool
    {
        $index = new BlockMarkupIndex(substr($markup, $card['offset'], $card['length']));
        $leaf = null;
        foreach ($index->ranges() as $range) if ($card['offset'] + $range['offset'] === $offset) $leaf = $range;
        if (null === $leaf || !self::printsTitle(substr($index->markup, $leaf['offset'], $leaf['length']), $card['post'])) return false;
        for ($owner = $index->parent($leaf); null !== $owner; $owner = $index->parent($owner)) {
            foreach (PostBlocks::sourceAttributes(substr($index->markup, $owner['offset'], $owner['length']))['wrappers'] ?? array() as $wrapper) {
                if ('a' === ($wrapper['tagName'] ?? '') && self::hrefMatchesRoute((string) ($wrapper['attributes']['href'] ?? ''), $card['route'])) return true;
            }
        }
        return false;
    }

    /** @return array{offset:int,length:int}|null A unique microformat article body. */
    public static function articleBody(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index): ?array
    {
        $bodies = self::articleBodies($index);
        return 1 === count($bodies) ? $bodies[0] : null;
    }

    /**
     * Every microformat article body in document order. An archive that prints
     * whole posts holds one per post.
     *
     * @return list<array{offset:int,length:int}>
     */
    public static function articleBodies(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index): array
    {
        $bodies = array();
        if (!str_contains($index->markup, 'entry-content')) return $bodies;
        foreach ($index->ranges() as $range) {
            if (array() === $index->children($range)) continue;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if (!in_array('entry-content', self::blockClasses($slice), true)) continue;
            // A generic entry-content wrapper alone is not an article boundary.
            for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) {
                if (in_array('hentry', self::blockClasses(substr($index->markup, $parent['offset'], $parent['length'])), true)) break;
            }
            if (null !== $parent) $bodies[] = $range;
        }
        return $bodies;
    }

    /** @param array{offset:int,length:int}|null $range @return list<string> */
    private static function articlePayload(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, ?array $range): array
    {
        $leaves = array();
        $hasText = false;
        foreach ($index->ranges() as $leaf) {
            if (null !== $range && ($leaf['offset'] <= $range['offset'] || $leaf['offset'] >= $range['offset'] + $range['length'])) continue;
            if (array() !== $index->children($leaf)) continue;
            $body = substr($index->markup, $leaf['offset'], $leaf['length']);
            $text = ListingExcerptProjection::text($body);
            $name = PostBlocks::sourceBlockName($body);
            if ('' === $text && in_array($name, array('spacer', 'separator'), true)) continue;
            $links = array();
            foreach (HtmlMarkupParser::htmlMarkupNodes($body) as $node) {
                if ('tag' !== ($node['kind'] ?? null)) continue;
                $tag = $node['name'] ?? '';
                $attrs = $node['attributes'] ?? array();
                if ('a' === $tag && isset($attrs['href'])) $links[] = array('a', $attrs['href']);
                if (in_array($tag, array('img', 'picture', 'video', 'audio', 'source', 'iframe'), true)) {
                    $links[] = array($tag, $attrs['src'] ?? '', $attrs['srcset'] ?? '', $attrs['poster'] ?? '');
                }
            }
            // The same HTML can lower into one paragraph or several (for
            // example, when whitespace styles split a run of line breaks).
            // Compare prose and ordered media/link targets, not capture CSS.
            if ('' === $text && array() === $links && in_array($name, array('group', 'paragraph'), true)
                && !preg_match('~<(?!/?(?:div|p|span|mark|em|strong|b|i|br)\b|!--)[a-z/]~i', $body)) continue;
            $hasText = $hasText || '' !== $text;
            if ('' !== $text) $leaves['text'][] = $text;
            foreach ($links as $link) $leaves['links'][] = $link;
            if ('' === $text && array() === $links) $leaves['other'][] = self::leafIdentity($body);
        }
        return $hasText ? array(implode(' ', $leaves['text']), serialize($leaves['links'] ?? array()), serialize($leaves['other'] ?? array())) : array();
    }

    /** An empty block that only names a fragment target: no box, no content. */
    private static function isBookmarkTarget(string $slice): bool
    {
        $attrs = PostBlocks::sourceAttributes($slice);
        if (!is_string($attrs['anchor'] ?? null) || '' === $attrs['anchor']) return false;
        $classes = preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array();
        if (array_diff(array_filter($classes), array('blocks-engine-empty-visual-group')) || array_diff(array_keys($attrs), array('anchor', 'className', 'metadata'))) return false;
        return 1 === preg_match('~^<!-- wp:group \{.*?\} --><div\b[^>]*></div><!-- /wp:group -->$~s', trim($slice));
    }

    /** @param array<int,array<string,mixed>> $posts */
    public function replaceArchives(string $markup, array $posts): string
    {
        $months = $this->postMonths($posts);
        if (array() === $months) {
            return $markup;
        }
        $best = null;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->ranges() as $range) {
            $slice = substr($markup, $range['offset'], $range['length']);
            if (str_contains($slice, '<!-- wp:query') || str_contains($slice, '<!-- wp:post-template') || str_contains($slice, '<!-- wp:archives')) {
                continue;
            }
            $labels = array();
            $other = false;
            foreach ($this->anchors($slice) as $anchor) {
                if (1 === preg_match('/^[A-Z][a-z]+ \d{4}$/', $anchor['text'])) {
                    $labels[$anchor['text']] = true;
                    continue;
                }
                $other = true;
            }
            ksort($labels);
            if ($other || $labels !== $months) {
                continue;
            }
            if (null === $best || $range['length'] < $best['length']) {
                $best = $range;
            }
        }
        if (null === $best) {
            return $markup;
        }
        return substr($markup, 0, $best['offset']) . '<!-- wp:archives /-->' . substr($markup, $best['offset'] + $best['length']);
    }

    /** @param array<int,array<string,mixed>> $posts @return array<string,true> */
    private function postMonths(array $posts): array
    {
        $months = array();
        foreach ($posts as $post) {
            if (!is_string($post['publication_timestamp'] ?? null)) {
                continue;
            }
            try {
                $date = new \DateTimeImmutable($post['publication_timestamp']);
            } catch (\Exception) {
                continue;
            }
            $months[$date->setTimezone(new \DateTimeZone('UTC'))->format('F Y')] = true;
        }
        ksort($months);
        return $months;
    }

    /** @return array<int,array{href:string,text:string}> */
    private function anchors(string $html): array
    {
        // Card matching asks for every block range's anchors once per post
        // route, and listing passes revisit the same slices.
        return $this->anchorsByMarkup[hash('xxh128', $html)] ??= self::parseAnchors($html);
    }

    /** @return list<array{href:string,text:string}> */
    private static function parseAnchors(string $html): array
    {
        $anchors = array();
        foreach (HtmlMarkupParser::htmlMarkupNodes($html) as $node) {
            if ('comment' === ($node['kind'] ?? null) && str_starts_with(trim((string) ($node['content'] ?? '')), 'wp:navigation-link ')) {
                $attrs = BlockAttributes::decodeComment((string) $node['content']);
                if (is_string($attrs['url'] ?? null)) $anchors[] = array('href' => $attrs['url'], 'text' => (string) ($attrs['label'] ?? ''));
            }
            if ('tag' !== ($node['kind'] ?? null) || 'a' !== ($node['name'] ?? null) || !is_string($node['attributes']['href'] ?? null)) {
                continue;
            }
            $href = html_entity_decode($node['attributes']['href'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = is_int($node['inner_offset'] ?? null) ? HtmlMarkupParser::innerText($html, 'a', $node['inner_offset']) : '';
            $anchors[] = array('href' => $href, 'text' => $text);
        }
        return $anchors;
    }

    /**
     * The term each post's related listing is scoped to, or null when no term
     * explains every post's cards (the listing then stays latest posts).
     *
     * A post's cards are explained by a term it belongs to when they are
     * distinct other members of it, and their count is min(perPage,
     * members - 1) for the largest card count perPage. Sources may shuffle
     * related cards on each load, so membership is the proof, not order: a
     * term's listings keep date order only when every card list is its
     * newest other members, newest first, with no tied timestamps among them.
     * Otherwise they are random, as the source showed. When several terms
     * explain a post, the smallest one is the closest description.
     *
     * @param array<string,list<?string>> $cardsByPost Card source paths each post lists, in order (null for an unmatched card).
     * @param array<int,array<string,mixed>> $posts Every site post, for publication timestamps.
     * @param array<int,array<string,mixed>> $terms The plan's taxonomy entities.
     * @param bool $uniform Whether every post renders one template, so they all need the same scope.
     * @return array<string,array{taxonomy:string,slug:string,order_by:string,per_page:int}>|null
     */
    public static function relatedTermScopes(array $cardsByPost, array $posts, array $terms, bool $uniform): ?array
    {
        if (array() === $cardsByPost) return null;
        $timestamps = array();
        foreach ($posts as $post) if (is_string($post['source_path'] ?? null) && is_string($post['publication_timestamp'] ?? null)) $timestamps[$post['source_path']] = $post['publication_timestamp'];
        $perPage = max(array_map('count', $cardsByPost));
        $choices = array();
        foreach ($cardsByPost as $source => $cards) {
            if (array() === $cards || in_array(null, $cards, true) || in_array($source, $cards, true) || count(array_unique($cards)) !== count($cards)) return null;
            $best = null;
            foreach ($terms as $term) {
                if ('taxonomy_term' !== ($term['kind'] ?? null) || !is_string($term['taxonomy'] ?? null) || !is_string($term['slug'] ?? null)) continue;
                $members = $term['membership_source_paths'] ?? array();
                if (!in_array($source, $members, true)) continue;
                $others = array_values(array_diff($members, array($source)));
                if (array() !== array_diff($cards, $others) || count($cards) !== min($perPage, count($others))) continue;
                if (null === $best || count($others) < count($best['others'])) $best = array('taxonomy' => $term['taxonomy'], 'slug' => $term['slug'], 'others' => $others);
            }
            if (null === $best) return null;
            $choices[$source] = $best;
        }
        $newestFirst = array();
        foreach ($choices as $source => $choice) {
            $key = $choice['taxonomy'] . ':' . $choice['slug'];
            $stamps = array_map(static fn(string $member): ?string => $timestamps[$member] ?? null, $choice['others']);
            $ordered = !in_array(null, $stamps, true) && count(array_unique($stamps)) === count($stamps);
            if ($ordered) {
                $newest = array_combine($choice['others'], $stamps);
                arsort($newest, SORT_STRING);
                $ordered = array_slice(array_keys($newest), 0, count($cardsByPost[$source])) === $cardsByPost[$source];
            }
            $newestFirst[$key] = ($newestFirst[$key] ?? true) && $ordered;
        }
        if ($uniform && count($newestFirst) > 1) return null;
        $scopes = array();
        foreach ($choices as $source => $choice) {
            $scopes[$source] = array('taxonomy' => $choice['taxonomy'], 'slug' => $choice['slug'], 'order_by' => $newestFirst[$choice['taxonomy'] . ':' . $choice['slug']] ? 'date' : 'rand', 'per_page' => $perPage);
        }
        return $scopes;
    }

    /** A stable set of linked routes, independent of slider state and geometry. */
    public function cardRouteIdentity(string $markup): string
    {
        $routes = array();
        foreach ($this->anchors($markup) as $anchor) {
            if ('' === $anchor['href'] || str_starts_with($anchor['href'], '#')) continue;
            foreach (self::routeKeys($anchor['href']) as $route) $routes[$route] = true;
        }
        $keys = array_keys($routes);
        sort($keys);
        return array() === $keys ? $markup : json_encode($keys);
    }

    /** @param array<int,string> $routes */
    /** Whether every link in a block addresses the given post route. */
    public function linksOnlyToRoute(string $slice, string $route): bool
    {
        foreach ($this->anchors($slice) as $anchor) if (!self::hrefMatchesRoute($anchor['href'], $route)) return false;
        return true;
    }

    private static function hrefMatchesRoute(string $href, string $route): bool
    {
        return in_array($route, self::routeKeys($href), true);
    }

    /** Whether a link addresses this site's home page. */
    private function linksHome(string $href): bool
    {
        $href = trim($href);
        if ('' === $href || str_starts_with($href, '#')) return false;
        $parts = parse_url($href);
        if (!is_array($parts)) return false;
        if (isset($parts['host']) || isset($parts['scheme'])) {
            $origin = parse_url($this->sourceOrigin);
            if (!isset($parts['host'], $origin['host']) || strtolower($parts['host']) !== strtolower($origin['host'])) return false;
        }
        $path = '/' . trim((string) ($parts['path'] ?? ''), '/');
        return '/' === $path || '/index.html' === $path;
    }

    /** @return list<string> The listing route paths an href addresses. */
    private static function routeKeys(string $href): array
    {
        $path = parse_url($href, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            $path = $href;
        }
        $path = '/' . trim($path, '/');
        return str_ends_with($path, '/index.html') ? array($path, substr($path, 0, -11)) : array($path);
    }
}
