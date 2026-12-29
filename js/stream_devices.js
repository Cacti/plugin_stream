/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Data Streams > Devices: the details flyout of a Device row, modelled on
 * Syslog's message details.  A click on a row, other than on its links,
 * opens a panel at the right edge filled from stream_devices.php?action=details.
 * Sender names, classes and tags come from senders, so they are only ever
 * inserted as text.
 */

/**
 * A link target the server gave: a path of this Cacti, never a URL with a
 * scheme such as javascript: or a protocol-relative one.
 */
function streamDetailsSafeHref(href) {
	href = String(href || '');

	return href !== '' && !/^[a-z][a-z0-9+.-]*:/i.test(href) && href.indexOf('//') !== 0 ? href : '';
}

/**
 * Reads the live jQuery UI theme into the flyout's colours, so it follows
 * whichever Cacti theme is in use.
 */
function streamDetailsTheme(pane) {
	var sample = $('<div class="ui-widget-content"><div class="ui-widget-header"></div></div>').hide().appendTo('body');
	var header = sample.find('.ui-widget-header');

	pane.css({
		'--stream-card': sample.css('background-color'),
		'--stream-text': sample.css('color'),
		'--stream-border': sample.css('border-top-color'),
		'--stream-head': header.css('background-color'),
		'--stream-head-text': header.css('color')
	});

	sample.remove();
}

function initStreamDeviceDetails() {
	$(function() {
		// A flyout left on <body> by the previous Devices page is stale now
		$('body > #stream_device_details').remove();

		var pane = $('#stream_device_details').first();

		if (!pane.length) {
			return;
		}

		// Themes such as Midwinter lift parts of the page above #main's stacking context, so the flyout lives on <body>
		pane.appendTo('body');
		streamDetailsTheme(pane);

		var body    = $('#stream_details_body');
		var active  = null;
		var request = 0;

		// Start below Cacti's header and breadcrumb bar, so the navigation stays usable
		function place() {
			var anchor = $('#navigation_right');
			var top    = 0;

			if (anchor.length) {
				top = anchor.offset().top - $(window).scrollTop();
			} else if ($('#cactiPageHead').length) {
				top = $('#cactiPageHead').outerHeight();
			}

			pane.css('--stream-flyout-top', Math.max(0, Math.round(top)) + 'px');
		}

		function deselect() {
			if (active) {
				active.removeClass('streamSelected').attr('aria-expanded', 'false');
			}

			active = null;
		}

		function close() {
			var trigger = active;
			var inside  = pane[0] === document.activeElement || $.contains(pane[0], document.activeElement);

			request++;
			pane.prop('hidden', true);
			deselect();

			// Focus goes back to the row that opened the panel, so keyboard users carry on where they were
			if (trigger && inside) {
				trigger.trigger('focus');
			}
		}

		function note(text) {
			body.empty().append($('<p class="streamFlyoutNote"></p>').text(text));
		}

		function link(text, href, css) {
			href = streamDetailsSafeHref(href);

			if (href === '') {
				return $('<span></span>').text(text);
			}

			return $('<a></a>').addClass(css || 'streamFlyoutLink').attr('href', href).text(text);
		}

		function badge(text, severity) {
			return $('<span class="streamBadge"></span>').addClass('streamBadge-' + String(severity || 'none').replace(/[^a-z]/g, '')).text(text);
		}

		function section(title) {
			var wrap = $('<section class="streamFlyoutSection"></section>');

			wrap.append($('<h4></h4>').text(title));
			body.append(wrap);

			return wrap;
		}

		function render(data) {
			body.empty();

			$('#stream_details_title').text(data.title || '');
			$('#stream_details_subtitle').text(data.subtitle || '');

			$.each(data.sections || [], function(index, part) {
				var wrap = section(part.title || '');

				if (part.kind === 'dl') {
					var list = $('<dl></dl>');

					$.each(part.items || [], function(i, item) {
						list.append($('<dt></dt>').text(item[0]), $('<dd></dd>').text(item[1] === '' || item[1] === null ? '—' : item[1]));
					});

					wrap.append(list);
				} else if (part.kind === 'states') {
					if (!(part.items || []).length) {
						wrap.append($('<p class="streamFlyoutNote"></p>').text(part.empty || ''));
					} else {
						var states = $('<div class="streamFlyoutStates"></div>');

						$.each(part.items, function(i, item) {
							states.append(link('', item.href, 'streamFlyoutState').empty().append(badge(item.label, item.severity), $('<span class="streamFlyoutCount"></span>').text(item.count)));
						});

						wrap.append(states);
					}

					if (part.note) {
						wrap.append($('<p class="streamFlyoutNote"></p>').text(part.note));
					}
				} else if (part.kind === 'table') {
					if (!(part.rows || []).length) {
						wrap.append($('<p class="streamFlyoutNote"></p>').text(part.empty || ''));

						return;
					}

					var table  = $('<table class="streamFlyoutTable"></table>');
					var head   = $('<tr></tr>');
					var nowrap = part.nowrap || [];

					$.each(part.headers || [], function(i, text) {
						head.append($('<th></th>').text(text).toggleClass('streamFlyoutNowrap', nowrap.indexOf(i) >= 0));
					});

					table.append($('<thead></thead>').append(head));

					var rows = $('<tbody></tbody>');

					$.each(part.rows, function(i, cells) {
						var row = $('<tr></tr>');

						$.each(cells, function(j, cell) {
							var td = $('<td></td>').toggleClass('streamFlyoutNowrap', nowrap.indexOf(j) >= 0);

							if (cell !== null && typeof cell === 'object') {
								td.append(cell.badge ? badge(cell.text, cell.badge) : link(cell.text, cell.href));
							} else {
								td.text(cell);
							}

							row.append(td);
						});

						rows.append(row);
					});

					wrap.append(table.append(rows));
				} else if (part.kind === 'actions') {
					var actions = $('<div class="streamFlyoutActions"></div>');

					$.each(part.items || [], function(i, item) {
						actions.append(link(item.label, item.href, 'streamFlyoutButton'));
					});

					wrap.append(actions);
				}
			});
		}

		function show(row, device) {
			var token = ++request;

			deselect();
			active = row.addClass('streamSelected').attr('aria-expanded', 'true');

			place();
			pane.prop('hidden', false);
			note(pane.data('loading'));

			// A page other than Devices names itself in data-url and its rows carry their own keys
			$.ajax({
				url: pane.attr('data-url') || 'stream_devices.php',
				type: 'GET',
				dataType: 'json',
				data: $.extend({sender: '', provider_id: 0, host_id: 0}, device, {action: 'details'})
			}).done(function(result) {
				if (token !== request) {
					return;
				}

				if (!result || result.error) {
					note(result && result.error ? result.error : pane.data('error'));

					return;
				}

				render(result);
			}).fail(function() {
				if (token === request) {
					note(pane.data('error'));
				}
			});

			pane.trigger('focus');
		}

		// Rows take the keyboard focus and open on Enter or Space, as they do on a click
		$('.streamDeviceOpen').closest('tr').addClass('streamRowOpen').attr({tabindex: '0', 'aria-haspopup': 'dialog', 'aria-expanded': 'false', 'aria-controls': 'stream_device_details'});

		function open(row) {
			var data = row.find('.streamDeviceOpen').attr('data-device');

			if (data) {
				show(row, JSON.parse(data));
			}
		}

		$(document).off('click.streamDevice').on('click.streamDevice', 'tr.streamRowOpen', function(event) {
			// The checkbox cell of a row with actions selects the row, as on other Cacti lists
			if ($(event.target).closest('a, button, input, select, textarea, label, td.checkbox').length) {
				return;
			}

			open($(this));
		});

		$(document).off('keydown.streamDevice').on('keydown.streamDevice', 'tr.streamRowOpen', function(event) {
			if (event.target !== this || (event.key !== 'Enter' && event.key !== ' ')) {
				return;
			}

			event.preventDefault();
			open($(this));
		});

		// Links in the flyout load inside Cacti's page, as other Cacti links do
		pane.off('click.streamDetails').on('click.streamDetails', 'a[href]', function(event) {
			var href = streamDetailsSafeHref($(this).attr('href'));

			if (href === '') {
				return;
			}

			event.preventDefault();
			close();

			if (typeof loadUrl === 'function') {
				loadUrl({url: href});
			} else {
				loadPageNoHeader(href);
			}
		});

		$('#stream_details_close').off('click').on('click', close);

		pane.off('keydown.streamDetails').on('keydown.streamDetails', function(event) {
			if (event.key === 'Escape') {
				close();
			}
		});

		$(window).off('resize.streamDetails').on('resize.streamDetails', function() {
			if (!pane.prop('hidden')) {
				place();
			}
		});

		// Cacti's AJAX navigation replaces #main but not <body>, so the flyout goes once the Devices page is gone
		$(document).off('ajaxComplete.streamDetails').on('ajaxComplete.streamDetails', function() {
			if (!$('#main .streamDeviceOpen').length && !$('#main #stream_devices_page').length) {
				pane.remove();
				$(document).off('ajaxComplete.streamDetails click.streamDevice keydown.streamDevice');
			}
		});
	});
}
