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
*/

/*
 * Data Streams > Dashboard: the adapter between Cacti's Card API controller
 * (include/js/cards.js, CactiCards) and stream_dashboard.php.  CactiCards
 * owns reordering and the card tools; this adds the filters, the layout and
 * refresh interval saves, the dialog of a maximized card and auto-refresh.
 */

/* The dashboard's URL, which the page puts on the grid. */
function streamDashUrl($grid) {
	return $grid.attr('data-url');
}

/* Builds a POST with the CSRF token and the grid's provider and timespan. */
function streamDashPost($grid, extra) {
	return $.extend({
		__csrf_magic: csrfMagicToken,
		provider: $grid.attr('data-provider'),
		span: $grid.attr('data-span')
	}, extra);
}

/* Shows, or clears, a message in the toolbar. */
function streamDashStatus(message) {
	$('.streamDashStatus').text(message || '');
}

/* Loads the dashboard again with other filters, through Cacti's page loader. */
function streamDashReload($grid, params) {
	loadPage(streamDashUrl($grid) + '?' + $.param(params), true);
}

function streamDashboardInit(catalog) {
	$(function() {
		var $grid = $('#stream_dashboard');

		if (!$grid.length || !window.CactiCards) {
			return;
		}

		var grid       = $grid.get(0);
		var generation = {};

		/* Lists the cards not on the page in Add Card. */
		function syncAdd() {
			var $add    = $('#stream_dashboard_add');
			var present = {};

			$grid.find('.ccCard').each(function() {
				present[$(this).attr('data-card')] = true;
			});

			$add.find('option').slice(1).remove();

			$.each(catalog, function(key, title) {
				if (!present[key]) {
					$add.append($('<option>').val(key).text(title));
				}
			});
		}

		/* Fetches a card; a response overtaken by a newer request for the card is dropped. */
		function fetchCard(id, expanded) {
			var mine = (generation[id] || 0) + 1;

			generation[id] = mine;

			return $.post(streamDashUrl($grid), streamDashPost($grid, {
				action: 'card',
				card: id,
				expanded: expanded ? '1' : '0'
			}), null, 'json').then(function(data) {
				if (generation[id] !== mine) {
					return null;
				}

				if (data && data.error) {
					streamDashStatus(data.error);

					return null;
				}

				return data && data.html ? data.html : null;
			});
		}

		/* Opens a card's body in a dialog. */
		function maximize(card) {
			var $dialog = $('#stream_dashboard_dialog');
			var $card   = $(card);

			$dialog.empty().append($('<div class="ccDialogBody">').append($card.find('.ccCardBody').children().clone()));

			$dialog.dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(960, $(window).width() - 40),
				title: $card.find('.ccTitle').text()
			});
		}

		var adapter = {
			addControl: 'stream_dashboard_add',

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded);
			},

			onAddCard: function(id) {
				return fetchCard(id, false);
			},

			onLayoutChange: function(state) {
				var expanded = {};

				$.each(state.order, function(index, id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				$.post(streamDashUrl($grid), streamDashPost($grid, {
					action: 'layout',
					layout: JSON.stringify({order: state.order, expanded: expanded})
				}), null, 'json').done(function(data) {
					streamDashStatus(data && data.error ? data.error : '');
				});

				syncAdd();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		syncAdd();

		/* Cacti may turn the select into a select2, whose jQuery change event the controller's native listener does not hear. */
		$('#stream_dashboard_add').off('change.streamDash').on('change.streamDash', function() {
			if (this.streamDashForward || !$(this).val()) {
				return;
			}

			this.streamDashForward = true;
			this.dispatchEvent(new Event('change', {bubbles: true}));
			this.streamDashForward = false;
		});

		/* Refreshes every card in place. */
		function refreshAll() {
			var $icon   = $('#stream_dashboard_refresh_now').find('.fa');
			var pending = 0;

			$grid.find('.ccCard').each(function() {
				var card     = this;
				var expanded = $(card).hasClass('ccCardExpanded');

				pending++;
				$icon.addClass('fa-spin');

				fetchCard($(card).attr('data-card'), expanded).then(function(html) {
					if (html) {
						CactiCards.replaceCard(grid, adapter, card, html, expanded);
					}
				}).always(function() {
					if (--pending <= 0) {
						$icon.removeClass('fa-spin');
					}
				});
			});
		}

		$('#stream_dashboard_refresh_now').off('click.streamDash').on('click.streamDash', refreshAll);

		$('#stream_dashboard_provider, #stream_dashboard_span').off('change.streamDash').on('change.streamDash', function() {
			streamDashReload($grid, {
				provider: $('#stream_dashboard_provider').val(),
				span: $('#stream_dashboard_span').val()
			});
		});

		/* One timer for the page; it stops once Cacti navigates away from the dashboard. */
		function schedule() {
			if (window.streamDashTimer) {
				clearInterval(window.streamDashTimer);
				window.streamDashTimer = null;
			}

			var seconds = Number.parseInt($grid.attr('data-refresh'), 10) || 0;

			if (seconds > 0) {
				window.streamDashTimer = setInterval(function() {
					if (!$.contains(document.documentElement, grid)) {
						clearInterval(window.streamDashTimer);
						window.streamDashTimer = null;

						return;
					}

					if (!document.hidden) {
						refreshAll();
					}
				}, seconds * 1000);
			}
		}

		$('#stream_dashboard_refresh').off('change.streamDash').on('change.streamDash', function() {
			var seconds = $(this).val();

			$.post(streamDashUrl($grid), streamDashPost($grid, {action: 'refresh', refresh: seconds}), null, 'json').done(function(data) {
				streamDashStatus(data && data.error ? data.error : '');
			});

			$grid.attr('data-refresh', seconds);
			schedule();
		});

		schedule();
	});
}
