<?php
// Neutral reductions from #3138 and its scroller follow-up.
$items = '';
foreach (array('NEWS ONE', 'BUSINESS TWO', 'ENTERTAINMENT THREE', 'SCIENCE FOUR', 'HEALTH FIVE', 'SPORT SIX', 'SHOP SEVEN') as $i => $label) {
    $items .= '<li><a href="/section-' . $i . '">' . $label . '</a></li>';
}
$scrollItems = '';
for ($i = 1; $i <= 20; ++$i) $scrollItems .= '<li><a href="/' . $i . '">Section number ' . $i . '</a></li>';
$rowItems = '';
for ($i = 1; $i <= 14; ++$i) $rowItems .= '<li><a href="/about-' . $i . '">About link ' . $i . '</a></li>';
$scrollingLandmark = static fn (string $css): string => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Nav scrolling landmark</title><style>.strip{width:100%;display:flex;overflow-x:scroll}.strip-list{display:flex;min-width:fit-content;list-style:none;margin:0;padding:0}.strip a{white-space:nowrap;padding:0 12px}.strip-list ul{display:none;position:absolute}.strip-list li:hover>ul{display:block}' . $css . '</style></head><body><nav class="strip"><ul class="strip-list">' . $scrollItems . '<li><a href="/more">More</a><ul><li><a href="/more/first">First</a></li></ul></li></ul></nav></body></html>';
return array(
    // #4762: webehappylife.com /accessories category sub-navigation.
    'category-separators' => '<!doctype html><html><head><style>
.nested-category-children{margin:10px 0;padding:0;display:flex;list-style:none}
.nested-category-children li{display:flex}
.breadcrumb-separator{display:block;margin:0 10px;color:#888}
</style></head><body><div class="product-list-category-subnav-container"><div class="product-list-nav"><ul class="nested-category-children"><li><a href="/accessories/dad-hat">Dad Hat</a><span class="breadcrumb-separator" aria-hidden="true">|</span></li><li><a href="/accessories/stickers">Stickers</a></li></ul></div></div></body></html>',
    'hidden' => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Nav hide</title><style>
.site-header .header-top .main-menu > ul{display:none;gap:24px;list-style:none;margin:0;padding:0}
@media (min-width:1279px){.site-header .header-top .main-menu > ul{display:flex}}
.main-menu a{white-space:nowrap;font-weight:700}
</style></head><body><header class="site-header"><div class="header-top"><div class="menu main-menu"><ul>' . $items . '</ul></div></div></header><main><h1>Home</h1><p>Body text.</p></main></body></html>',
    'scroller' => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Nav scroller</title><style>.strip > ul{display:flex;overflow-x:scroll;gap:24px;list-style:none;margin:0;padding:0}.strip a{white-space:nowrap}</style></head><body><nav class="strip"><ul>' . $scrollItems . '</ul></nav></body></html>',
    // The landmark scrolls; its list's own width is the content that overflows it.
    // A submenu must not release the landmark's overflow.
    'scrolling-landmark' => $scrollingLandmark(''),
    // The source positions the item, so its submenu is clipped there too.
    'scrolling-landmark-positioned-item' => $scrollingLandmark('.strip-list>li{position:relative}'),
    // The strip's own previous/next controls, hidden at rest until its script
    // finds more menu on that side.
    'scroll-controls' => '<!doctype html><html><head><style>.strip{display:flex;overflow-x:scroll}.strip-list{display:flex;min-width:fit-content;list-style:none;margin:0;padding:0}.strip a{white-space:nowrap;padding:0 12px}.controls{position:absolute;inset:0;display:flex;justify-content:space-between;pointer-events:none}.arrow{opacity:0;pointer-events:none;display:flex;align-items:center;background:#123456;padding:0 10px}.arrow.back{transform:scaleX(-1)}.arrow .icon{display:flex;width:16px;height:16px;fill:#eeddcc}</style></head><body><nav class="strip"><ul class="strip-list">' . $scrollItems . '</ul><div class="controls"><div class="arrow back" aria-hidden="true" data-blocks-engine-capture-scroll-direction="-1"><span class="icon"><svg viewBox="0 0 6 12"><path d="M6 6L0 0z"/></svg></span></div><div class="arrow" aria-hidden="true" data-blocks-engine-capture-scroll-direction="1"><span class="icon"><svg viewBox="0 0 6 12"><path d="M6 6L0 0z"/></svg></span></div></div></nav></body></html>',
    // A block list whose inline items flow in rows stays a native row.
    'inline-rows' => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Nav rows</title><style>.links{width:430px}.links > ul{display:block;list-style:none;margin:0;padding:0}.links li{display:inline-block;margin:0 12px 8px 0}</style></head><body><footer><nav class="links"><ul>' . $rowItems . '</ul></nav></footer></body></html>',
    // A block list that flows its items in columns (#3159): a general menu row
    // rule, then a more specific footer rule turning the list into 3 columns.
    'columns' => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Nav columns</title><style>.links{width:430px}.links ul{display:flex;list-style:none;margin:0;padding:0}footer .links ul{display:block;column-count:3;column-gap:16px}.links a{display:block}</style></head><body><footer><nav class="links"><ul>' . $rowItems . '</ul></nav></footer></body></html>',
    // The nav's own margin and padding, around a list that resets its own.
    'spaced-nav' => '<!doctype html><html><head><style>.bar{width:660px;margin:0 auto;padding:10px 30px}.bar ul{display:flex;list-style:none;margin:0;padding:0}</style></head><body><nav class="bar"><ul><li><a href="/">One</a></li><li><a href="/two">Two</a></li></ul></nav></body></html>',
);
