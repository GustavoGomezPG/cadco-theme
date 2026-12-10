/**
 * Submit the filter form when a select changes, or when the media list closes.
 *
 * The video dialog these cards open lives in assets/js/cadco-video-modal.js:
 * the single product page shows the same resources and opens them the same
 * way, so it is shared rather than kept here.
 *
 * The form works without this: it has a submit button and the server reads the
 * query string, so the library filters with the script switched off or still
 * loading. This only removes the second action for someone using a pointer.
 *
 * The search field is deliberately left alone. Submitting on every keystroke
 * would reload the page mid-word, and submitting on blur would fire when
 * someone tabs to the button they were about to press anyway.
 */
(function () {
	'use strict';

	function bind(form) {
		if (form.dataset.cadcoFiltersBound === '1') {
			return;
		}

		form.dataset.cadcoFiltersBound = '1';

		/* The address the form stands for, written the way the block's own page
		   links are: ticked media as one comma list (rmedia=brochure,catalog),
		   empty fields left out. A plain submit would write rmedia[]=...&rs= for
		   every box and field. Any page number is dropped too: it belonged to
		   the previous filter and may not exist in a shorter result. */
		var cleanUrl = function () {
			var data   = new FormData(form);
			var params = new URLSearchParams();
			var media  = data.getAll('rmedia[]').filter(function (v) { return v !== ''; });

			if (media.length) {
				params.set('rmedia', media.join(','));
			} else if (form.querySelector('[data-cadco-media-all]')) {
				// Empty means all; said explicitly so the default does not return.
				params.set('rmedia', 'all');
			}

			['rproduct', 'rs'].forEach(function (name) {
				var value = (data.get(name) || '').toString().trim();

				if (value !== '') {
					params.set(name, value);
				}
			});

			var query = params.toString().replace(/%2C/g, ',');

			return form.action.split('?')[0] + (query ? '?' + query : '');
		};

		var submit = function () {
			window.location.assign(cleanUrl());
		};

		// The search button and Apply submit the form; send them the same way.
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			submit();
		});

		/* The media list takes several ticks, so it does not reload on each one:
		   it applies when the panel closes (click away, Escape, the summary
		   again) or on its Apply button, and only if something changed. */
		form.querySelectorAll('[data-cadco-resource-multi]').forEach(function (panel) {
			var dirty = false;

			panel.addEventListener('change', function () { dirty = true; });

			panel.addEventListener('toggle', function () {
				if (!panel.open && dirty) {
					submit();
				}
			});

			var clear = panel.querySelector('[data-cadco-media-clear]');

			if (clear) {
				clear.addEventListener('click', function () {
					panel.querySelectorAll('input[type="checkbox"]').forEach(function (box) { box.checked = false; });
					submit();
				});
			}

			document.addEventListener('click', function (event) {
				if (panel.open && !panel.contains(event.target)) {
					panel.open = false;
				}
			});

			panel.addEventListener('keydown', function (event) {
				if (event.key === 'Escape' && panel.open) {
					panel.open = false;
					panel.querySelector('summary').focus();
				}
			});
		});

		form.querySelectorAll('select').forEach(function (select) {
			select.addEventListener('change', submit);
		});
	}

	function init() {
		document.querySelectorAll('[data-cadco-resource-filters]').forEach(bind);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	/* Taxi swaps the view without a page load, so the new form needs binding. */
	document.addEventListener('proto:page-ready', init);
})();
