/**
 * Front Page – entry “Front page” in the sidebar, above “Main stream”, marking of large
 * tiles with a small image, and saving the settings in the panel.
 *
 * FreshRSS has no interface for extensions to add the entry. Its label, address and icon
 * come from the button in the toolbar, which the extension registers.
 */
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

	document.addEventListener('submit', onSubmit);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
