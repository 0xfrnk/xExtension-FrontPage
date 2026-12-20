# Front Page

An extension for [FreshRSS](https://github.com/FreshRSS/FreshRSS): a front page like
that of a newspaper, with the latest articles of each category, grouped by section.
Styled for the [FreshTiles](https://github.com/0xfrnk/freshtiles) theme.

## The page

The sections follow the order of the categories in the sidebar. Each category has one
of four appearances:

| Appearance | Content |
|---|---|
| Lead story | the latest article across the full width, without a heading |
| Large | one large tile, the rest small (5 articles in total) |
| Small | small tiles only (4 articles, 3 if the grid has three columns) |
| Hidden | does not appear |

Categories are small unless you choose something else. For “Large” and “Small” you can
set a number of 1 to 20 articles per category. Empty categories are left out.

The large tile goes to the first of the six latest articles that has an image. Images
that are less than 560 px wide according to the feed do not count. If an image only
turns out to be too small in the browser, it moves next to the text.

If the lead story is a summary of the
[Daily Digest](https://github.com/stdAri/xExtension-DailyDigest) extension, it shows
the headlines of the summary with the names of the feeds. This needs “Summary” in the
article header (*Configuration → Display*).

## Behaviour

- Read articles stay on the page. The filters in the toolbar work here as well.
- Scrolling neither marks articles as read nor loads more. Opening an article marks it
  as read as usual.
- “Mark as read” in the toolbar applies to the whole main stream, including articles
  that are not on the front page.
- Searching, sorting and choosing a feed lead to the normal view.

## Requirements

Tested with **FreshRSS 1.31.0** and FreshTiles, in Chrome on a desktop computer with the
dark variant. Phones, the light variant and turning the extension off are untested.

FreshTiles has to be from 20 December 2026 or later. With an older version, the back
button can return to the front page but show the articles of another view.

The styles are only loaded with FreshTiles. Other themes are untested.

## Installation

The extension belongs in the `extensions` folder of your FreshRSS installation.

```sh
cd /path/to/FreshRSS/extensions
git clone https://github.com/0xfrnk/xExtension-FrontPage.git
```

With Docker, clone it anywhere and mount it into the container. The extensions folder
depends on the image:

```yaml
volumes:
  # freshrss/freshrss
  - ./xExtension-FrontPage:/var/www/FreshRSS/extensions/xExtension-FrontPage:ro
  # lscr.io/linuxserver/freshrss
  - ./xExtension-FrontPage:/config/www/freshrss/extensions/xExtension-FrontPage:ro
```

Then turn on “Front Page” under *Configuration → Extensions* and choose the appearance
and number of articles per category in its settings. To start with the front page, select
it as the default view under *Configuration → Reading*.

To remove the extension, turn it off first and then delete the folder. Turning it off
resets the default view to the normal one.

## After an update of FreshRSS

The extension uses the template `index/normal.phtml` of FreshRSS and adds to its output.
If the start of an article changes there (`<div class="flux…" id="flux_…">`), headings
and tile sizes are missing and scrolling marks articles as read again. The pattern is
`TILE_START` in `Controllers/frontpageController.php`.

FreshRSS has no interface for entries in the sidebar, so `static/frontpage.js` adds the
one for the front page.

## License

[AGPL-3.0](LICENSE), like FreshRSS. Copyright © 2026 0xfrnk.
