<?php

declare(strict_types=1);

/**
 * Registers the front page as a view of its own and manages how each category appears
 * on it. The page itself is built by Controllers/frontpageController.php.
 */
final class FrontPageExtension extends Minz_Extension {
	/** Name of the controller in the address (?c=frontpage), also the ID of the view. */
	public const CONTROLLER = 'frontpage';

	/** Appearance of a category: lead story, large, small, hidden. */
	public const LAYOUTS = ['hero', 'large', 'small', 'off'];

	/** Maximum number of articles per category. */
	public const MAX_ARTICLES = 20;

	/** Articles per category as long as no number is set. */
	private const DEFAULT_ARTICLES = ['hero' => 1, 'large' => 5, 'small' => 4, 'off' => 0];

	/** Folder name of the theme that static/freshtiles.css is meant for. */
	private const THEME = 'freshtiles';

	#[\Override]
	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->registerController(self::CONTROLLER);
		$this->registerHook('nav_reading_modes', $this->addReadingMode(...));
		$this->registerHook('view_modes', $this->addViewMode(...));

		// Load on all pages: FreshTiles switches views without a reload
		Minz_View::appendScript($this->getFileUrl('frontpage.js'), false, true, false);
		if (FreshRSS_Context::hasUserConf() && FreshRSS_Context::userConf()->theme === self::THEME) {
			Minz_View::appendStyle($this->getFileUrl('freshtiles.css'));
		}
	}

	/**
	 * Resets the default view, otherwise FreshRSS complains about an invalid view on every
	 * page load once the extension is off.
	 */
	#[\Override]
	public function uninstall(): bool|string {
		$conf = FreshRSS_Context::userConf();
		if ($conf->view_mode === self::CONTROLLER) {
			$conf->view_mode = FreshRSS_ViewMode::DEFAULT_VIEW_MODE;
			$conf->save();
		}
		return true;
	}

	/**
	 * Parameters for links: filter and sorting chosen in the toolbar, under the same
	 * conditions as in the links in the sidebar of FreshRSS.
	 *
	 * @return array<string,int|string>
	 */
	public static function chosenParams(): array {
		$params = [];
		$state = Minz_Request::paramInt('state');
		if ($state !== 0) {
			$params['state'] = $state;
		}
		if (FreshRSS_Context::userConf()->sticky_sort) {
			if (Minz_Request::paramString('sort') !== '') {
				$params['sort'] = FreshRSS_Context::$sort;
			}
			if (Minz_Request::paramString('order') !== '') {
				$params['order'] = FreshRSS_Context::$order;
			}
		}
		return $params;
	}

	/**
	 * Adds the button in the toolbar, before the built-in views.
	 *
	 * @param array<FreshRSS_ReadingMode> $modes
	 * @return array<FreshRSS_ReadingMode>
	 */
	public function addReadingMode(array $modes): array {
		$mode = new FreshRSS_ReadingMode(
			'view-' . self::CONTROLLER,
			_t('ext.front_page.title'),
			['c' => self::CONTROLLER, 'a' => 'normal', 'params' => self::chosenParams()],
			Minz_Request::controllerName() === self::CONTROLLER,
		);
		// As an inline SVG, the icon takes on the colour of the button
		array_unshift($modes, $mode->setName(file_get_contents($this->getPath() . '/static/icon.svg') ?: _t('ext.front_page.title')));
		return $modes;
	}

	/**
	 * Offers the front page as a default view (Configuration → Reading).
	 *
	 * @param array<FreshRSS_ViewMode> $modes
	 * @return array<FreshRSS_ViewMode>
	 */
	public function addViewMode(array $modes): array {
		$modes[] = new FreshRSS_ViewMode(self::CONTROLLER, _t('ext.front_page.title'), self::CONTROLLER, 'normal');
		return $modes;
	}

	/** @return value-of<self::LAYOUTS> the chosen appearance, small if none is set */
	public function layoutOf(FreshRSS_Category $category): string {
		$layout = $this->getUserConfigurationArray('layouts')[$category->id()] ?? null;
		return in_array($layout, self::LAYOUTS, true) ? $layout : 'small';
	}

	/** @return int<1,self::MAX_ARTICLES>|null the chosen number of articles, null if none is set */
	public function chosenCount(int $categoryId): ?int {
		$count = $this->getUserConfigurationArray('counts')[$categoryId] ?? null;
		return is_int($count) && $count >= 1 && $count <= self::MAX_ARTICLES ? $count : null;
	}

	public function defaultCount(FreshRSS_Category $category): int {
		return self::DEFAULT_ARTICLES[$this->layoutOf($category)];
	}

	#[\Override]
	public function handleConfigureAction(): void {
		$this->registerTranslates();
		if (!Minz_Request::isPost()) {
			return;
		}
		$layouts = [];
		$counts = [];
		foreach (FreshRSS_Context::categories() as $category) {
			$layout = Minz_Request::paramString('layout_' . $category->id());
			if (in_array($layout, self::LAYOUTS, true)) {
				$layouts[$category->id()] = $layout;
			}
			$count = Minz_Request::paramInt('count_' . $category->id());
			if ($count >= 1) {
				$counts[$category->id()] = min($count, self::MAX_ARTICLES);
			}
		}
		$this->setUserConfigurationValue('layouts', $layouts);
		$this->setUserConfigurationValue('counts', $counts);
		if (!Minz_Request::paramBoolean('ajax')) {	// In the panel, frontpage.js reports the success
			Minz_Request::setGoodNotification(_t('feedback.conf.updated'));
		}
	}
}
