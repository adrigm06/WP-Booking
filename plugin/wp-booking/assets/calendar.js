/**
 * Admin calendar.
 *
 * Plain ES5 loaded with a script tag: no build step, no modules, no jQuery. The page is
 * server-rendered and only the calendar widget needs JavaScript, so an old-style IIFE is the
 * smallest thing that works on every browser the WordPress admin supports.
 */
(function (window, document) {
	'use strict';

	/**
	 * Id of the container rendered by includes/admin/views/calendar.php.
	 */
	var CONTAINER_ID = 'wpb-calendar';

	/**
	 * Attribute that marks a container as already initialised.
	 */
	var INITIALISED_ATTRIBUTE = 'data-initialised';

	/**
	 * Fallback English strings, used when the localized object is incomplete.
	 */
	var FALLBACK_STRINGS = {
		today: 'Today',
		month: 'Month',
		week: 'Week',
		day: 'Day',
		error: 'The calendar could not load the appointments.'
	};

	/**
	 * Append one query argument to a URL.
	 *
	 * @param {string} url   Base URL.
	 * @param {string} name  Parameter name.
	 * @param {string} value Parameter value.
	 * @return {string} URL with the argument appended.
	 */
	function appendArgument(url, name, value) {
		var separator = url.indexOf('?') === -1 ? '?' : '&';

		return url + separator + encodeURIComponent(name) + '=' + encodeURIComponent(value);
	}

	/**
	 * Localized string with an English fallback.
	 *
	 * @param {Object} settings Localized object.
	 * @param {string} key      String key.
	 * @return {string} Text to show.
	 */
	function translate(settings, key) {
		var strings = settings.strings || {};

		if (strings[key]) {
			return String(strings[key]);
		}

		return FALLBACK_STRINGS[key] || '';
	}

	/**
	 * Show or replace the inline error of a container.
	 *
	 * The element is appended after FullCalendar has rendered its own root, so re-rendering the
	 * calendar cannot swallow the message. It is created on demand and removed again when the
	 * next request succeeds.
	 *
	 * @param {HTMLElement} container Calendar container.
	 * @param {string}      message   Message to show.
	 * @return {void}
	 */
	function showError(container, message) {
		var box = container.querySelector('.wpb-calendar__error');

		if (!box) {
			box = document.createElement('p');
			box.className = 'wpb-calendar__error notice notice-error';
			box.style.margin = '12px 0 0';
			container.appendChild(box);
		}

		box.textContent = message;
	}

	/**
	 * Remove the inline error, if any.
	 *
	 * @param {HTMLElement} container Calendar container.
	 * @return {void}
	 */
	function clearError(container) {
		var box = container.querySelector('.wpb-calendar__error');

		if (box && box.parentNode) {
			box.parentNode.removeChild(box);
		}
	}

	/**
	 * Normalise a status into a class name fragment.
	 *
	 * The status reaches a CSS class, so anything that is not a letter, digit, dash or underscore
	 * is dropped instead of being passed through to the DOM.
	 *
	 * @param {*} status Raw status.
	 * @return {string} Safe status.
	 */
	function safeStatus(status) {
		var clean = String(status === undefined || status === null ? '' : status)
			.replace(/[^a-z0-9_-]/gi, '')
			.toLowerCase();

		return clean || 'pending';
	}

	/**
	 * Turn one REST event into a FullCalendar event.
	 *
	 * @param {Object} raw Event as returned by wp-booking/v1/calendar.
	 * @return {Object} FullCalendar event.
	 */
	function mapEvent(raw) {
		var status = safeStatus(raw.status);

		return {
			id: raw.id,
			title: raw.title,
			start: raw.start,
			end: raw.end,
			url: raw.url,
			extendedProps: {
				status: status
			},
			classNames: ['wpb-event--' + status]
		};
	}

	/**
	 * Build the FullCalendar event source.
	 *
	 * The endpoint expects site-local boundaries, which is exactly what FullCalendar sends in
	 * startStr/endStr when no timeZone option is set; the REST controller converts them to UTC.
	 *
	 * @param {HTMLElement} container  Calendar container.
	 * @param {Object}      settings   Localized object.
	 * @param {string}      eventsUrl  Base events URL.
	 * @param {number}      resourceId Resource filter, 0 for all.
	 * @return {Function} FullCalendar events function.
	 */
	function eventsSource(container, settings, eventsUrl, resourceId) {
		return function (info, successCallback) {
			var url = appendArgument(eventsUrl, 'start', info.startStr);
			var headers = {
				'X-WP-Nonce': settings.nonce,
				Accept: 'application/json'
			};

			url = appendArgument(url, 'end', info.endStr);

			/*
			 * calendar.php already puts the selected resource in the URL it publishes. Adding it
			 * again would duplicate the argument, so the attribute only fills the gap when the
			 * view rendered a URL without a filter.
			 */
			if (resourceId > 0 && url.indexOf('resource_id=') === -1) {
				url = appendArgument(url, 'resource_id', resourceId);
			}

			window
				.fetch(url, {
					credentials: 'same-origin',
					headers: headers
				})
				.then(function (response) {
					if (response.status !== 200) {
						showError(
							container,
							translate(settings, 'error') + ' (HTTP ' + response.status + ')'
						);

						return null;
					}

					return response.json();
				})
				.then(function (events) {
					var mapped = [];
					var list = Array.isArray(events) ? events : [];
					var index;

					if (!events) {
						/* The failure branch above already explained itself to the user. */
						successCallback([]);

						return;
					}

					for (index = 0; index < list.length; index++) {
						if (list[index] && typeof list[index] === 'object') {
							mapped.push(mapEvent(list[index]));
						}
					}

					clearError(container);
					successCallback(mapped);
				})
				.then(null, function () {
					showError(container, translate(settings, 'error'));
					successCallback([]);
				});
		};
	}

	/**
	 * Initialise the calendar widget.
	 *
	 * @return {void}
	 */
	function init() {
		var container = document.getElementById(CONTAINER_ID);
		var settings = window.wpbCalendar;
		var eventsUrl;
		var resourceId;
		var strings;
		var calendar;

		if (!container || !window.FullCalendar || !settings) {
			return;
		}

		/* Guard against a second script or a theme that prints the container twice. */
		if (container.getAttribute(INITIALISED_ATTRIBUTE) === '1') {
			return;
		}

		eventsUrl = container.getAttribute('data-events-url') || settings.restUrl || '';

		if (!eventsUrl) {
			return;
		}

		container.setAttribute(INITIALISED_ATTRIBUTE, '1');

		resourceId = parseInt(container.getAttribute('data-resource'), 10);

		if (isNaN(resourceId) || resourceId < 0) {
			resourceId = 0;
		}

		strings = {
			today: translate(settings, 'today'),
			month: translate(settings, 'month'),
			week: translate(settings, 'week'),
			day: translate(settings, 'day')
		};

		calendar = new window.FullCalendar.Calendar(container, {
			initialView: 'timeGridWeek',
			headerToolbar: {
				left: 'prev,next today',
				center: 'title',
				right: 'timeGridWeek,timeGridDay,dayGridMonth'
			},
			slotMinTime: '06:00:00',
			slotMaxTime: '22:00:00',
			nowIndicator: true,
			allDaySlot: false,
			height: 'auto',
			locale: settings.locale || 'en',
			buttonText: {
				today: strings.today,
				month: strings.month,
				week: strings.week,
				day: strings.day
			},
			eventClick: function (info) {
				var url = info.event && info.event.url ? String(info.event.url) : '';

				if (!url) {
					return;
				}

				if (info.jsEvent) {
					info.jsEvent.preventDefault();
				}

				window.location.href = url;
			},
			events: eventsSource(container, settings, eventsUrl, resourceId)
		});

		calendar.render();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
}(window, document));
