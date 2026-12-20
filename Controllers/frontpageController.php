<?php

declare(strict_types=1);

/**
 * Front page: the first articles of each category in the order of the sidebar.
 *
 * Uses the normal view of FreshRSS including its template and only supplies its own
 * selection of articles. That is why the action is called “normal” as well: the templates
 * and main.js of FreshRSS go by this name.
 */
final class FreshExtension_frontpage_Controller extends FreshRSS_index_Controller {
	/** Any of these parameters asks for a particular list of articles, not for the front page. */
	private const STREAM_PARAMS = ['get', 'search', 'cid', 'hours', 'nb', 'offset', 'id', 'ajax'];

	/** Of this many first articles, the first one with a usable image becomes the large tile. */
	private const LEAD_CANDIDATES = 6;

	/** From this width on, an image stays sharp as a large tile (same as in freshtiles.js). */
	private const MIN_LEAD_WIDTH = 560;

	/** The lead story shows at most this many headlines of a summary. */
	private const MAX_POINTS = 6;

	/**
	 * Start of an article in the template index/normal.phtml, possibly after a day
	 * separator. If the pattern no longer matches, the page appears without sections.
	 */
	private const TILE_START = '~\A(?:<div class="transition">.*?</div>)?<div class="flux([^"]*)" id="flux_(\d+)"~s';

	/** @var array<int|string,string> article ID => additional CSS classes */
	private array $classes = [];

	/** @var array<int|string,string> article ID => HTML in front of the tile */
	private array $headings = [];

	/** @var array<int|string,string> article ID => HTML that replaces the summary */
	private array $summaries = [];

	/**
	 * Shows the whole page, or with the parameter “section” only the category with this
	 * ID. frontpage.js refreshes a section that way.
	 */
	#[\Override]
	public function normalAction(): void {
		$section = Minz_Request::paramInt('section');
		$params = array_filter(Minz_Request::currentRequest()['params'], static fn(mixed $value): bool => $value !== '');
		if ($section === 0 && array_intersect_key($params, array_flip(self::STREAM_PARAMS)) !== []) {
			Minz_Request::forward(['c' => 'index', 'a' => 'normal']);
			return;
		}

		// FreshRSS has no name for the main stream; this one also ends up in the page title
		FreshRSS_Context::$name = _t('ext.front_page.title');
		parent::normalAction();
		if (!FreshRSS_Auth::hasAccess() && !FreshRSS_Auth::allowAnonymous()) {
			return;	// Already forwarded to the login
		}

		$entries = $this->selectEntries($section);
		if ($entries === [] && Minz_Request::paramInt('state') === 0 && FreshRSS_Context::userConf()->default_view === 'adaptive') {
			// “Adaptive” shows read articles if there are no unread ones. FreshRSS looks at the
			// main stream for that, but categories may be turned off here
			FreshRSS_Context::$state = FreshRSS_Entry::STATE_ALL;
			$entries = $this->selectEntries($section);
		}

		// In the head and the header of the page, FreshRSS only gives its own views the
		// addresses of the feeds and a search that keeps the filter. After the header, the
		// actual name is needed again, such as for the filters in the toolbar.
		Minz_Request::_controllerName('index');
		$callbackBeforeFeeds = $this->view->callbackBeforeFeeds;
		$this->view->callbackBeforeFeeds = static function (FreshRSS_View $view) use ($callbackBeforeFeeds): void {
			Minz_Request::_controllerName(FrontPageExtension::CONTROLLER);
			$callbackBeforeFeeds($view);
		};
		// For the links of tags, the template adds the search to this address
		$this->view->html_url = Minz_Url::display(['c' => 'index', 'a' => 'normal'], 'html', 'root');

		$this->view->_path('index/normal.phtml');
		$this->view->callbackBeforeEntries = function (FreshRSS_View $view) use ($entries): void {
			$view->entries = new ArrayIterator($entries);
			if ($entries === []) {
				ob_start($this->decorate(...));	// For the empty page: the template discards the buffer below
			}
			// The template flushes the buffer before each article: decorate() gets them one by one
			ob_start($this->decorate(...));
		};
		$this->view->callbackBeforePagination = static function (): void {
			FreshRSS_Context::$continuation_id = '0';	// Nothing more to load
			ob_end_flush();
		};
	}

	/**
	 * Selects the articles of all categories and remembers what their tiles look like.
	 *
	 * @param int $section ID of the only category to select, 0 for all
	 * @return list<FreshRSS_Entry>
	 */
	private function selectEntries(int $section): array {
		$extension = Minz_ExtensionManager::findExtension('Front Page');
		if (!($extension instanceof FrontPageExtension)) {
			return [];
		}
		$entryDAO = FreshRSS_Factory::createEntryDao();
		$skip = Minz_Request::paramString('skip');	// IDs of articles that were already shown
		$filter = preg_match('/\A\d+(?:,\d+)*\z/', $skip) === 1 ? new FreshRSS_BooleanSearch('-e:' . $skip) : null;
		$selected = [];
		foreach (FreshRSS_Context::categories() as $category) {
			$layout = $extension->layoutOf($category);
			if ($layout === 'off' || ($section !== 0 && $category->id() !== $section)) {
				continue;
			}
			$chosenCount = $extension->chosenCount($category->id());
			$count = $chosenCount ?? $extension->defaultCount($category);
			$entries = iterator_to_array(
				$entryDAO->listWhere('c', $category->id(), FreshRSS_Context::$state, $filter,
					sort: FreshRSS_Context::$sort, order: FreshRSS_Context::$order, limit: max(self::LEAD_CANDIDATES, $count),
					secondary_sort: FreshRSS_Context::$secondary_sort, secondary_sort_order: FreshRSS_Context::$secondary_sort_order),
				preserve_keys: false,
			);
			if ($entries === []) {
				continue;
			}
			$selected = array_merge($selected, match ($layout) {
				'hero' => $this->arrangeHero($entries[0]),
				'large' => $this->arrangeLarge($entries, $count, $category),
				'small' => $this->arrangeSmall(array_slice($entries, 0, $count), $category, fillRow: $chosenCount === null),
			});
		}
		return $selected;
	}

	/**
	 * Lead story: the first article across the full width, without a heading above it.
	 *
	 * @return list<FreshRSS_Entry>
	 */
	private function arrangeHero(FreshRSS_Entry $entry): array {
		$this->classes[$entry->id()] = 'frontpage-hero';
		$points = $this->digestPoints($entry);
		if ($points !== '') {
			$this->summaries[$entry->id()] = $points;
		}
		return [$entry];
	}

	/**
	 * Large section: one large tile with small ones next to it.
	 *
	 * @param non-empty-list<FreshRSS_Entry> $entries
	 * @return list<FreshRSS_Entry>
	 */
	private function arrangeLarge(array $entries, int $count, FreshRSS_Category $category): array {
		$lead = 0;
		foreach (array_slice($entries, 0, self::LEAD_CANDIDATES) as $i => $entry) {
			$thumbnail = $entry->thumbnail();
			if ($thumbnail !== null && ($thumbnail['width'] ?? self::MIN_LEAD_WIDTH) >= self::MIN_LEAD_WIDTH) {
				$lead = $i;
				break;
			}
		}
		$entries = [$entries[$lead], ...array_diff_key($entries, [$lead => true])];
		$entries = array_slice($entries, 0, $count);
		foreach ($entries as $i => $entry) {
			$this->classes[$entry->id()] = $i === 0 ? 'frontpage-lead' : 'frontpage-compact';
		}
		$this->headings[$entries[0]->id()] = $this->heading($category);
		return $entries;
	}

	/**
	 * Small section: small tiles only.
	 *
	 * @param non-empty-list<FreshRSS_Entry> $entries
	 * @param bool $fillRow whether the fourth tile may be left out if only three fit into a row
	 * @return list<FreshRSS_Entry>
	 */
	private function arrangeSmall(array $entries, FreshRSS_Category $category, bool $fillRow): array {
		foreach ($entries as $i => $entry) {
			$this->classes[$entry->id()] = 'frontpage-compact' . ($fillRow && $i === 3 ? ' frontpage-spare' : '');
		}
		// The empty element keeps FreshTiles from enlarging the first tile after the heading
		$this->headings[$entries[0]->id()] = $this->heading($category) . '<div hidden="hidden"></div>';
		return $entries;
	}

	/**
	 * Heading of a section, built like the day separators of FreshRSS, with a button to
	 * refresh it (see frontpage.js): one address is for unread articles, with a filter for
	 * favourites still applied, the other for the section as it is now.
	 */
	private function heading(FreshRSS_Category $category): string {
		$id = $category->id();
		$url = Minz_Url::display(['c' => 'index', 'a' => 'normal',
			'params' => ['get' => 'c_' . $id] + FrontPageExtension::chosenParams()]);
		$sectionUrl = static fn(int $state): string =>
			_url(FrontPageExtension::CONTROLLER, 'normal', 'section', $id, 'state', $state,
				'sort', FreshRSS_Context::$sort, 'order', FreshRSS_Context::$order, 'ajax', 1);
		$favorites = FreshRSS_Context::$state & (FreshRSS_Entry::STATE_FAVORITE | FreshRSS_Entry::STATE_NOT_FAVORITE);
		$feeds = array_map(static fn(FreshRSS_Feed $feed): int => $feed->id(), $category->feeds());
		$title = _t('ext.front_page.refresh');
		return '<div class="transition">' .
			'<span class="transition-value"><a href="' . $url . '">' . $category->name() . '</a></span>' .
			'<span class="name"><a href="' . $url . '">' . _t('ext.front_page.show_all') . '</a></span>' .
			'<button type="button" class="as-link frontpage-refresh" data-category="' . $id .
			'" data-feeds="' . implode(',', $feeds) .
			'" data-more-url="' . $sectionUrl(FreshRSS_Entry::STATE_NOT_READ | $favorites) .
			'" data-reload-url="' . $sectionUrl(FreshRSS_Context::$state) .
			'" data-none="' . _t('ext.front_page.none_left') . '" title="' . $title . '" aria-label="' . $title . '">' .
			_i('refresh') . '</button></div>';
	}

	/**
	 * Headlines and sources from a summary of the Daily Digest extension.
	 *
	 * @return string HTML list, empty for other articles
	 */
	private function digestPoints(FreshRSS_Entry $entry): string {
		$content = $entry->content(false);
		if (!str_contains($content, 'daily-digest')) {
			return '';
		}
		$doc = new DOMDocument();
		if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_NOERROR | LIBXML_NOWARNING)) {
			return '';
		}
		$xpath = new DOMXPath($doc);
		$digest = '//div[contains(concat(" ", normalize-space(@class), " "), " daily-digest ")]';

		// The citations in the text are only numbered; the feed name is above the list of sources at the end
		$feeds = [];
		foreach ($xpath->query($digest . '//details//ul//a[@href]') ?: [] as $link) {
			$feeds[$link->getAttribute('href')] =
				$xpath->evaluate('string(ancestor::ul[1]/preceding-sibling::*[1]//strong)', $link);
		}

		$items = '';
		$points = '(' . $digest . '/ul/li[strong])[position() <= ' . self::MAX_POINTS . ']';
		foreach ($xpath->query($points) ?: [] as $item) {
			$sources = [];
			foreach ($xpath->query('.//sup//a[@href]', $item) ?: [] as $link) {
				$sources[] = $feeds[$link->getAttribute('href')] ?? '';
			}
			$sources = implode(' · ', array_unique(array_filter($sources)));
			$items .= '<li>' . Minz_Helper::htmlspecialchars_utf8(rtrim($xpath->evaluate('string(strong)', $item), ': ')) .
				($sources === '' ? '' : '<small>' . Minz_Helper::htmlspecialchars_utf8($sources) . '</small>') . '</li>';
		}
		return $items === '' ? '' : '<ul class="frontpage-points">' . $items . '</ul>';
	}

	/**
	 * Adds headings and CSS classes to the output of the template. Runs as an output
	 * buffer callback, where ob_start() is not allowed.
	 *
	 * The hidden element has the classes of the active entry “Main stream”. By them, main.js
	 * recognises a view to which all new articles belong: it then announces them and updates
	 * the number in the title. The entry itself is not active here (see frontpage.js).
	 */
	private function decorate(string $html): string {
		$id = '';
		$result = preg_replace_callback(self::TILE_START, function (array $match) use (&$id): string {
			$id = $match[2];
			return ($this->headings[$id] ?? '') .
				'<div class="flux' . $match[1] . ' ' . ($this->classes[$id] ?? '') . '" id="flux_' . $id . '"';
		}, $html);
		if ($id === '') {
			return preg_replace('~<main id="stream" class="normal([^"]*)">~', '<main id="stream" class="normal frontpage$1">' .
				'<div class="category all active" hidden="hidden" data-marked-read="' . _t('feedback.sub.articles.marked_read') .
				'" data-marked-unread="' . _t('feedback.sub.articles.marked_unread') . '"></div>', $html) ?? $html;
		}
		if (isset($this->summaries[$id])) {
			$result = preg_replace_callback('~<div class="summary">.*?</div>~s',
				fn(): string => $this->summaries[$id], $result ?? $html, 1);
		}
		return $result ?? $html;
	}
}
