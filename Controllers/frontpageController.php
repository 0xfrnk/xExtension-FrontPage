<?php

declare(strict_types=1);

/**
 * Front page: the latest articles of each category in the order of the sidebar.
 *
 * Uses the normal view of FreshRSS including its template and only supplies its own
 * selection of articles. That is why the action is called “normal” as well: the templates
 * and main.js of FreshRSS go by this name.
 */
final class FreshExtension_frontpage_Controller extends FreshRSS_index_Controller {
	/** Any of these parameters asks for a particular list of articles, not for the front page. */
	private const STREAM_PARAMS = ['get', 'search', 'sort', 'order', 'cid', 'hours', 'nb', 'offset', 'id', 'ajax'];

	/** Of this many latest articles, the first one with a usable image becomes the large tile. */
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

	#[\Override]
	public function normalAction(): void {
		$params = array_filter(Minz_Request::currentRequest()['params'], static fn(mixed $value): bool => $value !== '');
		if (array_intersect_key($params, array_flip(self::STREAM_PARAMS)) !== []) {
			Minz_Request::forward(['c' => 'index', 'a' => 'normal']);
			return;
		}

		// FreshRSS has no name for the main stream; this one also ends up in the page title
		FreshRSS_Context::$name = _t('ext.front_page.title');
		parent::normalAction();
		if (!FreshRSS_Auth::hasAccess() && !FreshRSS_Auth::allowAnonymous()) {
			return;	// Already forwarded to the login
		}

		// Without an explicit filter, show read articles too, otherwise the page empties while reading
		if (Minz_Request::paramInt('state') === 0) {
			FreshRSS_Context::$state = FreshRSS_Entry::STATE_ALL;
		}

		$entries = $this->selectEntries();
		$this->view->_path('index/normal.phtml');
		$this->view->callbackBeforeEntries = function (FreshRSS_View $view) use ($entries): void {
			$view->entries = new ArrayIterator($entries);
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
	 * @return list<FreshRSS_Entry>
	 */
	private function selectEntries(): array {
		$extension = Minz_ExtensionManager::findExtension('Front Page');
		if (!($extension instanceof FrontPageExtension)) {
			return [];
		}
		$entryDAO = FreshRSS_Factory::createEntryDao();
		$selected = [];
		foreach (FreshRSS_Context::categories() as $category) {
			$layout = $extension->layoutOf($category);
			if ($layout === 'off') {
				continue;
			}
			$chosenCount = $extension->chosenCount($category->id());
			$count = $chosenCount ?? $extension->defaultCount($category);
			$entries = iterator_to_array(
				$entryDAO->listWhere('c', $category->id(), FreshRSS_Context::$state, limit: max(self::LEAD_CANDIDATES, $count)),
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
	 * Lead story: the latest article across the full width, without a heading above it.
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
		$entries = [$entries[$lead], ...array_values(array_diff_key($entries, [$lead => true]))];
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

	/** Heading of a section, built like the day separators of FreshRSS. */
	private function heading(FreshRSS_Category $category): string {
		$url = _url('index', 'normal', 'get', 'c_' . $category->id());
		return '<div class="transition">' .
			'<span class="transition-value"><a href="' . $url . '">' . $category->name() . '</a></span>' .
			'<span class="name"><a href="' . $url . '">' . _t('ext.front_page.show_all') . '</a></span></div>';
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
			$items .= '<li>' . self::escape(rtrim($xpath->evaluate('string(strong)', $item), ': ')) .
				($sources === '' ? '' : '<small>' . self::escape($sources) . '</small>') . '</li>';
		}
		return $items === '' ? '' : '<ul class="frontpage-points">' . $items . '</ul>';
	}

	private static function escape(string $text): string {
		return htmlspecialchars($text, ENT_COMPAT, 'UTF-8');
	}

	/**
	 * Adds headings and CSS classes to the output of the template. Runs as an output
	 * buffer callback, where ob_start() is not allowed.
	 */
	private function decorate(string $html): string {
		$id = '';
		$result = preg_replace_callback(self::TILE_START, function (array $match) use (&$id): string {
			$id = $match[2];
			// FreshRSS does not mark articles with keep_unread as read while scrolling
			return ($this->headings[$id] ?? '') .
				'<div class="flux' . $match[1] . ' keep_unread ' . ($this->classes[$id] ?? '') . '" id="flux_' . $id . '"';
		}, $html);
		if ($id === '') {
			return str_replace('<main id="stream" class="normal', '<main id="stream" class="normal frontpage', $html);
		}
		if (isset($this->summaries[$id])) {
			$result = preg_replace_callback('~<div class="summary">.*?</div>~s',
				fn(): string => $this->summaries[$id], $result ?? $html, 1);
		}
		return $result ?? $html;
	}
}
