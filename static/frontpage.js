/**
 * Front Page – entry “Front page” in the sidebar, above “Main stream”, marking of large
 * tiles with a small image, refreshing a section, marking as read, and saving the settings
 * in the panel.
 *
 * FreshRSS has no interface for extensions to add the entry. Its label, address and icon
 * come from the button in the toolbar, which the extension registers.
 */
/* globals context, enforce_referrer_allowlist, faviconNbUnread, incUnreadsFeed, openNotification,
	pending_entries, toggle_bigMarkAsRead_button */
(function () {
	'use strict';

	const ENTRY_ID = 'frontpage-entry';
	const SETTINGS_ID = 'frontpage-settings';
	const FOOTER_ID = 'frontpage-footer';
	const VIEW_BUTTON = '.nav_menu .view-frontpage';
	const LEAD_IMAGE = '#stream.frontpage > .frontpage-lead .flux_header .thumbnail img';
	/** From this width on, an image stays sharp as a large tile (same as in freshtiles.js). */
	const MIN_LEAD_WIDTH = 560;

	/**
	 * Builds the entry like the other entries.
	 * @param {HTMLAnchorElement} button button in the toolbar
	 * @returns {HTMLLIElement}
	 */
	function createEntry(button) {
		const entry = document.createElement('li');
		entry.id = ENTRY_ID;
		entry.className = 'tree-folder category';
		const link = document.createElement('a');
		link.className = 'tree-folder-title';
		link.href = button.href;
		const title = document.createElement('span');
		title.className = 'title';
		title.textContent = button.title;
		const icon = button.querySelector('.icon');
		if (icon) {
			link.append(icon.cloneNode(true));
		}
		link.append(title);
		entry.append(link);
		return entry;
	}

	/**
	 * Marks large tiles whose image is too small; freshtiles.css then puts it next to the
	 * text. Before that, FreshTiles looks for a larger image in the article, going by the
	 * displayed size, so the marking always has to come afterwards.
	 */
	function checkLeads() {
		if (!document.documentElement.classList.contains('freshtiles-ready')) {
			return;
		}
		requestAnimationFrame(() => {
			for (const img of document.querySelectorAll(LEAD_IMAGE)) {
				if (img.naturalWidth > 0) {
					img.closest('.flux').classList.toggle('frontpage-small-image', img.naturalWidth < MIN_LEAD_WIDTH);
				}
			}
		});
	}

	/**
	 * Shows the button at the end of the page that marks all as read. FreshRSS would mark
	 * the whole main stream, hence its address goes and markTiles() takes over. The text
	 * that there are no more articles goes too, as it is not true here.
	 */
	function prepareFooter() {
		const button = document.getElementById('bigMarkAsRead');
		if (button?.hasAttribute('formaction')) {
			button.removeAttribute('formaction');
			button.parentElement.replaceChildren(button);
			button.form.id = FOOTER_ID;
		}
	}

	/** @returns {boolean} whether the front page is open */
	function isFrontPage() {
		return document.querySelector('#stream.frontpage') !== null;
	}

	/**
	 * Gives the entry the unread count of “Main stream”, or 0 if FreshRSS hides it there:
	 * without a value, themes draw an empty counter. FreshTiles shows it next to the
	 * heading of the page.
	 * @param {HTMLElement} list
	 */
	function updateCount(list) {
		const source = list.querySelector('.category.all .title');
		const title = document.querySelector('#' + ENTRY_ID + ' .title');
		const count = !source || 'unreadHide' in source.dataset ? '0' : source.dataset.unread;
		if (title && title.dataset.unread !== count) {
			title.dataset.unread = count;
		}
	}

	/**
	 * Adds the entry if it is missing and highlights it on the front page.
	 * @param {HTMLElement} list
	 */
	function update(list) {
		const button = document.querySelector(VIEW_BUTTON);
		if (!button) {
			return;
		}
		let entry = document.getElementById(ENTRY_ID);
		if (!entry) {
			entry = createEntry(button);
			list.prepend(entry);
		}
		updateCount(list);
		const active = isFrontPage();
		entry.classList.toggle('active', active);
		if (active) {
			list.querySelector('.category.all')?.classList.remove('active');
			prepareFooter();
			checkLeads();
		}
	}

	/**
	 * Sends a request the way FreshRSS does.
	 * @param {string|URL} url
	 * @param {Object} [params]
	 * @returns {Promise<Response>}
	 */
	function post(url, params) {
		return fetch(url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json; charset=utf-8' },
			body: JSON.stringify({ _csrf: context.csrf, ...params }),
		});
	}

	/**
	 * Reports a failed request.
	 * @param {string} action what failed, for the console
	 * @param {Error} err
	 */
	function reportFailure(action, err) {
		console.warn('Front Page: ' + action + ' failed (' + err.message + ')');
		openNotification(context.i18n.notif_request_failed, 'bad');
	}

	/**
	 * Returns the IDs of the unread tiles, without the one that is hidden with three
	 * columns (see freshtiles.css).
	 * @param {HTMLElement[]} tiles
	 * @returns {string[]}
	 */
	function unreadIds(tiles) {
		return tiles.filter((tile) => tile.matches('.not_read') && tile.offsetHeight > 0)
			.map((tile) => tile.dataset.entry);
	}

	/**
	 * Waits until FreshRSS has an answer for all read marks: it looks up the tiles by ID,
	 * and articles that were just scrolled past would otherwise come back as unread.
	 * @returns {Promise<void>} rejects after 5 s without an answer
	 */
	async function settleMarks() {
		const until = Date.now() + 5000;
		while (Object.keys(pending_entries).length > 0) {
			if (Date.now() > until) {
				throw new Error('marks');
			}
			await new Promise((resolve) => setTimeout(resolve, 50));
		}
	}

	/**
	 * Refreshes those of the given feeds that are due, and their unread counts. The button
	 * in the toolbar does the same for all feeds.
	 * @param {string[]} ids IDs of the feeds
	 */
	async function refreshFeeds(ids) {
		if (!document.getElementById('actualize')) {
			return;	// Not allowed without logging in
		}
		const res = await post('./?c=javascript&a=actualize');
		if (!res.ok) {
			throw new Error('feeds');
		}
		const due = (await res.json()).feeds.filter(({ url }) =>
			ids.includes(new URL(url, location.href).searchParams.get('id')));
		if (due.length === 0) {
			return;
		}
		await Promise.all(Array.from({ length: context.nb_parallel_refresh }, async () => {
			while (due.length > 0) {
				await post(due.pop().url, { noCommit: 1 });
			}
		}));
		// Empty request to commit new articles, as FreshRSS does
		await post('./?c=feed&a=actualize&id=-1&ajax=1', { noCommit: 0 });
		await settleMarks();	// The counts in the sidebar do not contain pending marks yet
		// Not refreshUnreads(): it would announce the new articles, which are about to appear
		const counts = (await (await fetch('./?c=javascript&a=nbUnreadsPerFeed')).json()).feeds;
		for (const id of ids) {
			const feed = document.getElementById('f_' + id);
			if (feed && id in counts) {
				incUnreadsFeed(null, feed.id, counts[id] - Number(feed.dataset.unread));
			}
		}
		faviconNbUnread();
	}

	/**
	 * Fetches the tiles of a section.
	 * @param {string} url
	 * @returns {Promise<HTMLElement[]>}
	 */
	async function fetchTiles(url) {
		const res = await fetch(url);
		const stream = new DOMParser().parseFromString(await res.text(), 'text/html').getElementById('stream');
		if (!res.ok || !stream) {
			throw new Error('response');
		}
		enforce_referrer_allowlist(stream);
		return [...stream.querySelectorAll(':scope > .flux')];
	}

	/**
	 * Refreshes the feeds of a section and replaces its tiles with the next unread
	 * articles. Tiles that are still unread stay so; the button remembers them, otherwise
	 * they would be the next ones again. If there are no more, the section becomes what it
	 * would be after a reload of the page, so read tiles go if the filter hides them.
	 * @param {HTMLButtonElement} button
	 */
	async function refreshSection(button) {
		const { category, feeds, moreUrl, reloadUrl, none } = button.dataset;
		const tiles = () => [...document.querySelectorAll('#stream > .flux[data-category="' + category + '"]')];
		button.setAttribute('aria-busy', 'true');
		try {
			await refreshFeeds(feeds.split(','));
			await settleMarks();
			const skip = [button.dataset.skip, ...unreadIds(tiles())].filter(Boolean).join(',');
			let fresh = await fetchTiles(moreUrl + '&skip=' + skip);
			const noneLeft = fresh.length === 0;
			if (noneLeft) {
				fresh = await fetchTiles(reloadUrl);
			}
			await settleMarks();
			if (!button.isConnected) {
				return;	// Another view meanwhile
			}
			button.dataset.skip = noneLeft ? '' : skip;
			if (noneLeft) {
				openNotification(none, 'good');
			}
			// FreshTiles sizes new tiles when they are drawn. Until then the page would be too
			// short, and the browser would scroll up near its end
			const stream = button.closest('#stream');
			stream.style.minHeight = stream.offsetHeight + 'px';
			requestAnimationFrame(() => requestAnimationFrame(() => stream.style.removeProperty('min-height')));
			tiles().forEach((tile) => tile.remove());
			// In small sections, an empty element follows the heading
			const heading = button.closest('.transition');
			(heading.nextElementSibling?.hidden ? heading.nextElementSibling : heading).after(...fresh);
			toggle_bigMarkAsRead_button();
			// Extensions process new articles on this event, as when FreshRSS loads more
			document.body.dispatchEvent(new Event('freshrss:load-more', { bubbles: true }));
		} catch (err) {
			reportFailure('refreshing a section', err);
		} finally {
			button.removeAttribute('aria-busy');
		}
	}

	/**
	 * Marks articles and opens the front page anew, with the same filter. FreshRSS itself
	 * would lead to the main stream.
	 * @param {HTMLButtonElement} button
	 * @param {string|URL} url
	 * @param {Object} [params]
	 * @param {boolean} [unread] whether the articles become unread instead of read
	 */
	async function mark(button, url, params, unread) {
		button.disabled = true;
		try {
			const res = await post(url, params);
			if (!res.ok) {
				throw new Error('response');
			}
			const { markedRead, markedUnread } = document.querySelector('#stream > .category').dataset;
			openNotification(unread ? markedUnread : markedRead, 'good');
			openFrontPage();
		} catch (err) {
			reportFailure('marking', err);
			button.disabled = false;
		}
	}

	function openFrontPage() {
		document.querySelector(VIEW_BUTTON).click();
	}

	/**
	 * Button at the end of the page: marks the tiles as read, and no other articles.
	 * @param {HTMLButtonElement} button
	 */
	function markTiles(button) {
		const ids = unreadIds([...document.querySelectorAll('#stream > .flux')]);
		if (ids.length > 0) {
			mark(button, './?c=entry&a=read&ajax=1', { id: ids });
		} else {
			openFrontPage();
		}
	}

	/**
	 * “Mark as read” in the toolbar and its menu: applies to the articles of all categories.
	 * The address is for the main stream, which lacks feeds that only appear in their category.
	 * @param {HTMLButtonElement} button
	 */
	function markCategories(button) {
		const url = new URL(button.formAction);
		url.searchParams.set('get', 'A');
		url.searchParams.set('ajax', '1');
		mark(button, url, {}, url.searchParams.get('is_read') === '0');
	}

	/** @param {MouseEvent} e */
	function onClick(e) {
		const button = e.target instanceof Element && e.target.closest('.frontpage-refresh');
		if (button && !button.hasAttribute('aria-busy')) {
			refreshSection(button);
		}
	}

	/** @param {SubmitEvent} e */
	function onSubmit(e) {
		const form = e.target;
		if (form.id === FOOTER_ID) {
			e.preventDefault();
			markTiles(e.submitter);
		} else if (form.name === 'mark_read_menu' && isFrontPage()) {
			e.preventDefault();
			markCategories(e.submitter);
		} else if (form.id === SETTINGS_ID && form.closest('#slider')) {
			e.preventDefault();
			saveSettings(form);
		}
	}

	/**
	 * Saves the settings in the background if they are open in the panel: otherwise FreshRSS
	 * reloads the page, which closes it. If something goes wrong, the form is sent normally.
	 * @param {HTMLFormElement} form
	 */
	async function saveSettings(form) {
		const url = new URL(form.action);
		url.searchParams.set('ajax', '1');
		const res = await fetch(url, { method: 'POST', body: new FormData(form) }).catch(() => null);
		const doc = new DOMParser().parseFromString(res?.ok ? await res.text() : '', 'text/html');
		const saved = doc.getElementById(SETTINGS_ID);
		if (!saved) {
			form.submit();
			return;
		}
		openNotification(form.dataset.saved, 'good');
		form.replaceWith(document.adoptNode(saved));
	}

	function init() {
		const list = document.getElementById('sidebar');
		if (!list) {
			return;
		}
		update(list);
		// FreshTiles replaces all entries of the list when switching
		new MutationObserver(() => update(list)).observe(list, { childList: true });
		new MutationObserver(() => updateCount(list)).observe(list, { subtree: true, attributeFilter: ['data-unread'] });
		// load does not bubble, hence the capture phase
		document.addEventListener('load', (e) => {
			if (e.target instanceof HTMLImageElement && e.target.matches(LEAD_IMAGE)) {
				checkLeads();
			}
		}, true);
		// Once FreshTiles is done, <html> has the class freshtiles-ready
		new MutationObserver(checkLeads).observe(document.documentElement, { attributeFilter: ['class'] });
	}

	document.addEventListener('click', onClick);
	document.addEventListener('submit', onSubmit);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
