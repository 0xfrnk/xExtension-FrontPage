/**
 * Front Page – entry “Front page” in the sidebar, above “Main stream”, marking of large
 * tiles with a small image, loading more articles in a section, and saving the settings
 * in the panel.
 *
 * FreshRSS has no interface for extensions to add the entry. Its label, address and icon
 * come from the button in the toolbar, which the extension registers.
 */
/* globals context, enforce_referrer_allowlist, openNotification, pending_entries */
(function () {
	'use strict';

	const ENTRY_ID = 'frontpage-entry';
	const SETTINGS_ID = 'frontpage-settings';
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
		title.dataset.unread = '0';	// Otherwise the theme draws an empty counter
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
	 * Adds the entry if it is missing and highlights it on the front page.
	 * @param {HTMLElement} list
	 */
	function update(list) {
		const button = document.querySelector('.nav_menu .view-frontpage');
		if (!button) {
			return;
		}
		let entry = document.getElementById(ENTRY_ID);
		if (!entry) {
			entry = createEntry(button);
			list.prepend(entry);
		}
		const active = document.querySelector('#stream.frontpage') !== null;
		entry.classList.toggle('active', active);
		if (active) {
			list.querySelector('.category.all')?.classList.remove('active');
			checkLeads();
		}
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
	 * Replaces the tiles of a section with the next unread articles of its category. Tiles
	 * that are still unread stay so; the button remembers them, otherwise they would be
	 * the next ones again. After the last articles it starts over.
	 * @param {HTMLButtonElement} button
	 */
	async function loadMore(button) {
		const { category, url, none } = button.dataset;
		const tiles = () => [...document.querySelectorAll('#stream > .flux[data-category="' + category + '"]')];
		button.setAttribute('aria-busy', 'true');
		try {
			await settleMarks();
			// Without the tile that is hidden with three columns (see freshtiles.css)
			const unread = tiles().filter((tile) => tile.matches('.not_read') && tile.offsetHeight > 0)
				.map((tile) => tile.dataset.entry);
			const skip = [button.dataset.skip, ...unread].filter(Boolean).join(',');
			const res = await fetch(url + '&skip=' + skip);
			const next = new DOMParser().parseFromString(await res.text(), 'text/html').getElementById('stream');
			if (!res.ok || !next) {
				throw new Error('response');
			}
			await settleMarks();
			if (!button.isConnected) {
				return;	// Another view meanwhile
			}
			const fresh = next.querySelectorAll(':scope > .flux');
			button.dataset.skip = fresh.length > 0 ? skip : '';
			if (fresh.length === 0) {
				openNotification(none, 'good');
				return;
			}
			enforce_referrer_allowlist(next);
			// FreshTiles sizes new tiles when they are drawn. Until then the page would be too
			// short, and the browser would scroll up near its end
			const stream = button.closest('#stream');
			stream.style.minHeight = stream.offsetHeight + 'px';
			requestAnimationFrame(() => requestAnimationFrame(() => stream.style.removeProperty('min-height')));
			tiles().forEach((tile) => tile.remove());
			// In small sections, an empty element follows the heading
			const heading = button.closest('.transition');
			(heading.nextElementSibling?.hidden ? heading.nextElementSibling : heading).after(...fresh);
			// Extensions process new articles on this event, as when FreshRSS loads more
			document.body.dispatchEvent(new Event('freshrss:load-more', { bubbles: true }));
		} catch (err) {
			console.warn('Front Page: loading more articles failed (' + err.message + ')');
			openNotification(context.i18n.notif_request_failed, 'bad');
		} finally {
			button.removeAttribute('aria-busy');
		}
	}

	/** @param {MouseEvent} e */
	function onClick(e) {
		const button = e.target instanceof Element && e.target.closest('.frontpage-more');
		if (button && !button.hasAttribute('aria-busy')) {
			loadMore(button);
		}
	}

	/**
	 * Saves the settings in the background if they are open in the panel: otherwise FreshRSS
	 * reloads the page, which closes it. If something goes wrong, the form is sent normally.
	 * @param {SubmitEvent} e
	 */
	async function onSubmit(e) {
		const form = e.target;
		if (form.id !== SETTINGS_ID || !form.closest('#slider')) {
			return;
		}
		e.preventDefault();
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
