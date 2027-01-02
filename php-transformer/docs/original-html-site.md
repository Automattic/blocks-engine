# Original HTML site

`OriginalHtml\OriginalHtmlSite` compiles a static site into block content that keeps the site's own HTML. It is a separate path: the native conversion in `ArtifactCompiler` does not use it and is not changed by it.

```php
$site = (new OriginalHtmlSite())->compile(
    array('index.html' => $html, 'css/site.css' => $css, 'img/a.webp' => null), // null: a file that is only copied
    array(
        'asset_base' => '/wp-content/themes/imported/assets/',
        'page_base'  => '/',
        'slug'       => 'sanitize_title',
        'photo'      => fn (string $path): ?array => array('id' => 12, 'url' => '/wp-content/uploads/a.webp'),
    )
);
```

## Result: `blocks-engine/original-html-site/v1`

| Key | What it holds |
|---|---|
| `pages` | One row per HTML file, home page first: `source_path`, `path`, `parent`, `slug`, `title`, `name` (the title without the site's name), `description`, `article`, `content` (blocks) and `frame`. |
| `pages[].frame` | What the host prints around the blocks: attributes of `html` and `body`, the `main` tags, `viewport`, `head`, `head_scripts`, `foot_scripts`, the SVG `sprite`, `editor_styles`, and `part_attributes` (what this page has on tags of its shared parts). |
| `template_parts` | Shared headers, footers and menus: `slug`, `area`, `content`. |
| `files` | Every asset path. A string is new content; `null` means copy the source file as it is. |
| `counts` | Blocks made, by kind. `form` counts the forms marked for sending. |
| `icons` | The icon files the home page names. |
| `photo_alts` | What a photo shows, by asset path, when the site says it in one way only. |
| `diagnostics` | What works differently from the source, and what someone has to decide (see Open points). |

## Shared parts

A `header` with a menu, a `footer`, and a menu above the content that is in no header but on several pages, become template parts. Pages share one when its structure and words are the same and its links go to the same places. Classes and `aria-*` attributes may differ on any tag, because designs mark the page being viewed with them. `#menu` counts as the same place as the full address of that section, and as the address of the page itself where the other pages link to that. White space between tags does not count.

The shared part has what most pages have; inside a `nav` each way to write the menu counts once, so that twenty articles that mark one link do not decide. It never has `aria-current`. What a page has instead is in its `part_attributes`, which the host puts back:

| Key | What it holds |
|---|---|
| `slug` | The template part. |
| `tag`, `link`, `nth` | Which tag: its name, the `href` in the shared part of the link it is or comes before (empty for the part's own tag, and after the last link), and its number among those with the same name and link, from 0. |
| `set` | By attribute, the value in the shared part and the page's own. `null` is no attribute. A host leaves the attribute alone when the part no longer has the first. Spare spaces in a class do not count. |

`original_html_parts_differ` names the pages whose header or footer has other words, links or parts than most (`source_paths`, `area`).

## Articles

With an `article` option the compiler looks for articles and asks the host for the address of each: `fn (array $article): ?string`, with `source_path`, `slug`, `date`, `order` and `near`. The host answers with a path below the home page, such as `2026/03/otters`, or `null` to keep the page a page. Two pages never share an address: when one is taken the compiler asks again with another `slug`. Every link follows. Without the option nothing is looked for. `order` is the article's place among all, counted from the oldest, 0. An article without a date has `date` `null`, and in `near` a day that fits the articles listed around it, or `null` when the day of the import does. A host that gives each post its day plus `order` seconds keeps the order of the design's list.

`pages[].article` is `null` or holds `date` (`Y-m-d`, a UTC instant, or `null`), `author`, `categories` and `tags`. No words decide, neither names of sections nor of folders. A page is an article when:

- the site's RSS or Atom feed lists it (pass its text in `feeds`, by path; a feed is only read), or its structured data or metadata call it an article (`BlogPosting`, `Article`, `NewsArticle`, `og:type`), however short it is and also without a date; or
- its structure shows all of this: one main heading, one date, enough text, an `article` or `time` element, and a list that gives the same dates for it and for pages like it, newest first.

The smallest mark is one line in the head of each article, with `datePublished` only when the page shows a date:

```html
<script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting"}</script>
```

Only contradictions win over a mark: several articles on the page, structured data that also calls it something else, or pages below it. `og:type` alone counts for nothing when every page but the home page has it and the page gives no date, because tools for search engines write it everywhere.

Without a feed or structured data, a price, a time of day, a form, several dates, or one same label beside every date speak against it. `original_html_articles_by_structure` names those found by their structure alone; `original_html_article_unclear` names a page with some signs and the `reason` it is not one; `original_html_articles_undated` names pages that would be like articles but give a date only as `04/03/2026`, where day and month look alike, or without a year (`source_paths`); `original_html_article_author` names an author; `original_html_articles_without_date` names the articles without a date. Pages that are not marked, give no date, are made alike and stand side by side in a list stay pages: trips, services, projects and people look the same. One `original_html_pages_listed_alike` per list names them (`source_paths`) and the pages with the list (`listed_on`). It is not written when one of them has a price, a form, a time of day, pages below it or structured data of something else. The lists of articles stay as the source wrote them, and one `original_html_article_lists_fixed` names every page that has one (`source_paths`).

## The content

- Each section is one `core/html` block with the source's own markup.
- Inside it, headings, paragraphs, lists and photos are core blocks. Words in any other tag are a paragraph with the class `is-inline-text`; the host prints only its words.
- Items that repeat, such as cards and menu links, stand in a core group.
- `metadata.original` holds the attributes a core block cannot keep (`attrs`), an image's first address (`src`), and `outside` for a block that stands outside `main`.
- An element with an attribute the host does not print from a block's settings stays HTML. The host says so with `keeps`: `fn (string $tag, string $name, string $value): bool`. Without it that is every event handler. Anyone who may write a post can write a block's settings, so a host must filter what it prints from `metadata.original`.
- Markup whose tags are nested in an order a tree cannot keep is carried whole.

Three things are never in the content: scripts and styles, because WordPress changes characters such as `&&` there; and block comments the source wrote itself, which are written so that WordPress does not read them.

## Addresses

An address changes only when it names a file of the site. In `data-*` and `content` attributes, where a value may be any word, it must be the full name of a file. In scripts, only whole strings and `url()` values that start with a file or folder of the site change. They are read from the folder of the page, as a browser does, and then from the site's root. For a script file that is the folder of the pages that load it, when they all are in one.

## Forms

Marks the source wrote itself (`data-send`, `data-send-step`, `data-send-label`, `data-sent` on a form) are renamed to `data-source-…`, so a template cannot decide that a form is sent. A form that sends the site's owner something gets `data-send="wordpress"` and nothing else changes. Only its HTML and script decide, never what its words say. It is such a form when it asks for an email address or phone number (by the type of the field or its `autocomplete`), when it asks for a name (`autocomplete`) and has a `textarea`, or when its address or script goes to `mailto:`. Anything else stays with the design's own script, because taking it over would break more than a message not stored. An `original_html_form_left_alone` diagnostic names it with a `reason`: `own_script` (its script has another address in it), `kept_in_browser` (its script keeps it in the browser's storage), `field_not_received`, `private` (it asks for a password, a card or a sign-in), `no_send_button` (it asks for an email address, a phone number, or a name with a `textarea`, and its only button is `type="button"`) or `unclear`. `original_html_fields_without_form` names a part that asks for an email address or phone number and has a button, but no form around them, once for all the pages it is on (`source_paths`). A click on the button that sends the form counts as part of the form's script. `field_not_received` is an answer WordPress may not get: something to fill in that is no field, a field the script makes when the form is sent, or a hidden or read-only field while the script gives anything a value at that moment. Pop-up closers, searches, `method="get"` and forms another service receives are left alone without a word. `original_html_form_without_reply` names a sent form that asks for no way to answer. On a page in Spanish, French, German, Italian, Portuguese or Dutch the form gets a thank-you in that language in `data-sent`. The host decides who receives the message.

When the design's script answers a sent form by showing a part with buttons or links of its own, such as a summary to copy, the form also gets `data-send-step="review"`: the host is to let that happen and send from there (`original_html_form_sent_from_review`). On a page in another language than English `data-send-label` gives the words for the button. A script that opens the mail app gets no mark. One that shows only words, or a part that cannot be found, is named in `original_html_form_own_ending_left_out`.

With `forms_connected: true` the host says that the marked forms are received. Words near such a form that say nothing is sent are then no longer true. They are not changed: `original_html_form_notice_to_check` gives the short texts in the form, in the design's review and right beside them, word for word, in `texts`. Words that a script writes are not in it.

## Open points

A diagnostic with `advice` needs someone to decide. It has the `code`, `source_path`, for a form its `selector` and `excerpt` (the first words of it), a `message` that says what was done, and in `advice` one sentence on what to do. Rows about articles also say in `impact` what it means for visitors or the owner. The codes are `original_html_form_left_alone`, `original_html_form_with_upload_not_sent`, `original_html_form_notice_to_check`, `original_html_fields_without_form` (`source_paths`), `original_html_parts_differ` (`source_paths`), `original_html_articles_by_structure` (`source_paths`), `original_html_articles_undated` (`source_paths`), `original_html_articles_without_date` (`source_paths`), `original_html_pages_listed_alike` (`source_paths`), `original_html_article_unclear` and `original_html_page_drawn_by_script` (`source_paths`): pages with at most a few words, no heading, picture or field, and an empty place that a script fills.
