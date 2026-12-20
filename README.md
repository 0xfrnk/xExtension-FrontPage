# Front Page

An extension for [FreshRSS](https://github.com/FreshRSS/FreshRSS): a front page like
that of a newspaper, with the latest articles of each category, grouped by section.
Styled for the [FreshTiles](https://github.com/0xfrnk/freshtiles) theme.

<img src="screenshots/front-page-dark.webp" alt="Front page in the dark variant: a lead story across the full width, a section with one large and six small tiles, and a section with small tiles only" width="49%"> <img src="screenshots/front-page-light.webp" alt="The same front page in the light variant" width="49%">

The articles in the screenshots are made up.

## The page

The sections follow the order of the categories in the sidebar. Each category has one
of four appearances:

| Appearance | Content |
|---|---|
| Lead story | the first article across the full width, without a heading |
| Large | one large tile, the rest small (5 articles in total) |
| Small | small tiles only (4 articles, 3 if the grid has three columns) |
| Hidden | does not appear |

Categories are small unless you choose something else. For “Large” and “Small” you can
set a number of 1 to 20 articles per category. Empty categories are left out.

The large tile goes to the first article with an image among the first six. Images
that are less than 560 px wide according to the feed do not count. If an image only
turns out to be too small in the browser, it moves next to the text.

On a phone, everything is in one column:

<img src="screenshots/mobile-light.webp" alt="Front page on a phone: lead story with four headlines, below it the first section" width="300">

If the lead story is a summary of the
[Daily Digest](https://github.com/stdAri/xExtension-DailyDigest) extension, it shows
the first six headlines of the summary with the names of the feeds. This needs “Summary”
in the article header (*Configuration → Display*).

## Behaviour

- Filters and sorting work as in the main stream: without a choice in the toolbar, the
  settings under *Configuration → Reading* apply.
- Articles are marked as read as set under *Configuration → Reading*, also while
  scrolling. Scrolling does not load more.
- The button next to “Show all” refreshes the feeds of the category that are due and
  replaces the tiles of the section with the next unread articles. Tiles that are still
  unread stay so. If there are no more unread articles, the section starts over, as after
  a reload of the page.
- The button at the end of the page marks the tiles on the page as read and opens the
  front page anew. “Mark as read” in the toolbar applies to all categories, including
  articles that are not on the front page.
- The number next to the heading is the unread count of the main stream.
- Searching and choosing a feed lead to the normal view.

## Requirements

Tested with **FreshRSS 1.31.0** and FreshTiles, in Chrome on a desktop computer, with the
dark and the light variant. Narrow screens were only tested in an emulated window, not on
a phone. Turning the extension off is untested.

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
and tile sizes are missing. The pattern is `TILE_START` in
`Controllers/frontpageController.php`.

FreshRSS has no interface for entries in the sidebar, so `static/frontpage.js` adds the
one for the front page. The script also uses functions from `main.js`, listed at its top.

Some parts of FreshRSS only work in its own views. For the addresses of the feeds, the
search and the notice about new articles, the front page therefore passes for the main
stream (`normalAction()` and `decorate()` in the controller).

## License

[AGPL-3.0](LICENSE), like FreshRSS. Copyright © 2026 0xfrnk.
