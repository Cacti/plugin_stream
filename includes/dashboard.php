<?php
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
 * Data Streams > Dashboard: the cards.
 *
 * Built on the Card API Cacti 1.2.32 and later ship: the card chrome
 * (include/css/cards.css and include/js/cards.js, which Cacti loads on every
 * page) and the chart helpers of lib/html.php (card_tiles(), card_donut(),
 * card_multiline() and the rest), so the cards follow every Cacti theme.
 * The data comes from includes/dashboard_data.php, which caches it.
 */

require_once(__DIR__ . '/dashboard_data.php');
require_once(__DIR__ . '/collectors.php');

/**
 * The cards in their default order: title, width in columns of eight,
 * whether they clip with a Show more control, whether they read the
 * timespan, and the page that shows their details.
 *
 * @return array Key => title, span, expandable, timespan and link.
 */
function stream_dashboard_cards(): array {
	return array(
		'overview'     => array('title' => __('Overview', 'stream'),                'span' => 8, 'expandable' => false, 'timespan' => false, 'link' => ''),
		'devices'      => array('title' => __('Stream Devices', 'stream'),          'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_devices.php'),
		'freshness'    => array('title' => __('Sender Freshness', 'stream'),        'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_devices.php'),
		'coverage'     => array('title' => __('Graph Coverage', 'stream'),          'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_metrics_inbound.php'),
		'data_sources' => array('title' => __('Data Source Health', 'stream'),      'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_data_sources.php'),
		'staleness'    => array('title' => __('Stale Data Sources', 'stream'),      'span' => 4, 'expandable' => true,  'timespan' => false, 'link' => 'stream_data_sources.php?state=orphaned&age=any&host_id=-1&filter='),
		'series_trend' => array('title' => __('Active Series', 'stream'),           'span' => 4, 'expandable' => false, 'timespan' => true,  'link' => 'stream_metrics.php'),
		'sender_trend' => array('title' => __('Active Senders', 'stream'),          'span' => 4, 'expandable' => false, 'timespan' => true,  'link' => 'stream_devices.php'),
		'status_trend' => array('title' => __('Devices Up and Down', 'stream'),     'span' => 4, 'expandable' => false, 'timespan' => true,  'link' => 'stream_devices.php'),
		'poller'       => array('title' => __('Stream Poller', 'stream'),           'span' => 4, 'expandable' => false, 'timespan' => true,  'link' => ''),
		'receivers'    => array('title' => __('Receivers', 'stream'),               'span' => 4, 'expandable' => true,  'timespan' => false, 'link' => 'stream_receivers.php'),
		'providers'    => array('title' => __('Senders by Provider', 'stream'),     'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_providers.php'),
		'transports'   => array('title' => __('Series by Transport', 'stream'),     'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_receivers.php'),
		'dstypes'      => array('title' => __('Series Types', 'stream'),            'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_metrics_inbound.php'),
		'automation'   => array('title' => __('Device Automation', 'stream'),       'span' => 2, 'expandable' => false, 'timespan' => false, 'link' => 'stream_rules.php'),
		'classes'      => array('title' => __('Top Classes', 'stream'),             'span' => 4, 'expandable' => true,  'timespan' => false, 'link' => 'stream_metrics_inbound.php'),
		'senders'      => array('title' => __('Top Senders', 'stream'),             'span' => 4, 'expandable' => true,  'timespan' => false, 'link' => 'stream_metrics.php'),
		'graphs'       => array('title' => __('Graph Creation', 'stream'),          'span' => 4, 'expandable' => true,  'timespan' => true,  'link' => 'stream_templates.php'),
		'collectors'   => array('title' => __('Data Collectors', 'stream'),         'span' => 4, 'expandable' => false, 'timespan' => false, 'link' => 'stream_devices.php'),
		'events'       => array('title' => __('Collector Events', 'stream'),        'span' => 4, 'expandable' => true,  'timespan' => true,  'link' => 'stream_devices.php'),
		'ingest'       => array('title' => __('Late and Discarded Data', 'stream'), 'span' => 4, 'expandable' => true,  'timespan' => false, 'link' => 'stream_devices.php'),
	);
}

/**
 * Formats a count with the user's locale.
 *
 * @param mixed $value The count.
 *
 * @return string The formatted count.
 */
function stream_dashboard_num($value): string {
	return number_format_i18n(is_numeric($value) ? (float) $value : 0, 0);
}

/**
 * Formats a percentage, with a decimal between 0 and 100.
 *
 * @param float $percent The percentage.
 *
 * @return string The formatted percentage.
 */
function stream_dashboard_pct(float $percent): string {
	return number_format_i18n($percent, ($percent > 0 && $percent < 100) ? 1 : 0) . '%';
}

/**
 * A share as a percentage, 0 when the whole is empty.
 *
 * @param float $part  The part.
 * @param float $whole The whole.
 *
 * @return float The percentage.
 */
function stream_dashboard_share(float $part, float $whole): float {
	return $whole > 0 ? $part / $whole * 100 : 0.0;
}

/**
 * The change from the first to the last known value of a series, in percent.
 *
 * @param array $series The series; null values are unknown.
 *
 * @return float|null The change, or null without two known values or from zero.
 */
function stream_dashboard_delta(array $series): ?float {
	$known = array_values(array_filter($series, function ($value) {
		return $value !== null;
	}));

	if (cacti_sizeof($known) < 2 || (float) $known[0] == 0.0) {
		return null;
	}

	return ((float) end($known) - (float) $known[0]) / (float) $known[0] * 100;
}

/**
 * The last known value of a series.
 *
 * @param array $series The series.
 *
 * @return float|null The value, or null when none is known.
 */
function stream_dashboard_last(array $series): ?float {
	$series = array_values($series);

	for ($i = cacti_sizeof($series) - 1; $i >= 0; $i--) {
		if ($series[$i] !== null) {
			return (float) $series[$i];
		}
	}

	return null;
}

/**
 * An empty-state message.
 *
 * @param string $message The message.
 *
 * @return string The HTML.
 */
function stream_dashboard_empty(string $message): string {
	return '<p class="streamDashEmpty">' . html_escape($message) . '</p>';
}

/**
 * A caption above part of a card.
 *
 * @param string $text The caption.
 *
 * @return string The HTML.
 */
function stream_dashboard_caption(string $text): string {
	return '<p class="streamDashCaption">' . html_escape($text) . '</p>';
}

/**
 * The start and end of a trend under its chart.
 *
 * @param array $window The window.
 *
 * @return string The HTML.
 */
function stream_dashboard_axis(array $window): string {
	$format = $window['span'] > 86400 ? 'M j H:i' : 'H:i';

	return '<div class="streamDashAxis"><span>' . html_escape(date($format, $window['begin'])) . '</span><span>' . html_escape(date($format, min(time(), $window['end']))) . '</span></div>';
}

/**
 * A line chart of several series with its time axis, then its legend.
 * card_multiline() colours the series in order with the shared palette, and
 * the legend chips take the colour of each drawn line, so they match however
 * many colours the core palette has, and the axis can sit right under the
 * lines.
 *
 * @param array  $series The series: label and values.
 * @param string $label  The chart's accessible name.
 * @param array  $window The window.
 *
 * @return string The HTML.
 */
function stream_dashboard_lines(array $series, string $label, array $window): string {
	$chart = card_multiline($series, $label, false);
	$chips = '';

	preg_match_all('/ccSparkLine--(s\d+)/', $chart, $tones);

	$drawn = 0;

	foreach (array_values($series) as $index => $entry) {
		if (cacti_sizeof(card_samples($entry['values'] ?? array())) >= 2) {
			$tone   = $tones[1][$drawn++] ?? 's' . (($index % 6) + 1);
			$chips .= '<span><span class="ccStackChip ccStackChip--' . $tone . '"></span>' . html_escape((string) $entry['label']) . '</span>';
		}
	}

	return $chart
		. stream_dashboard_axis($window)
		. ($chips !== '' ? '<div class="ccStackLegend">' . $chips . '</div>' : '');
}

/**
 * The providers in use, as Data Streams > Providers counts them: with an
 * enabled Receiver, or with senders that reported in the last week (the
 * Stream poller prunes older ones).
 *
 * @return array Provider id => true.
 */
function stream_dashboard_providers_in_use(): array {
	$in_use = array();

	foreach (stream_dashboard_receivers() as $r) {
		if ($r['enabled'] == 'on') {
			$in_use[$r['provider_id']] = true;
		}
	}

	foreach (array_keys(stream_dashboard_fold(stream_dashboard_senders(), 'provider_id', 'senders')) as $id) {
		$in_use[(int) $id] = true;
	}

	return $in_use;
}

/**
 * The name of a provider.
 *
 * @param int $id The provider.
 *
 * @return string The name.
 */
function stream_dashboard_provider_name(int $id): string {
	$providers = stream_dashboard_providers();

	return isset($providers[$id]) ? (string) $providers[$id]['name'] : __('Provider %d', $id, 'stream');
}

/**
 * The name of a transport.
 *
 * @param string $method http, mqtt, amqp or udp.
 *
 * @return string The name.
 */
function stream_dashboard_method_name(string $method): string {
	$names = array(
		'http' => __('HTTP/HTTPS', 'stream'),
		'mqtt' => __('MQTT', 'stream'),
		'amqp' => __('AMQP', 'stream'),
		'udp'  => __('UDP', 'stream'),
	);

	return $names[$method] ?? strtoupper($method);
}

/**
 * Whether the viewer may see a Device by name.  The ranked lists are cached
 * once for every viewer, so the rows of Devices a viewer may not see are left
 * out when the card is drawn, as Device Metrics and Data Sources do; a sender
 * without a Device has no Device permission to check.
 *
 * @param mixed $host_id The Device, 0 for none.
 *
 * @return bool True when the row may be shown.
 */
function stream_dashboard_device_allowed($host_id): bool {
	return (int) $host_id <= 0 || is_device_allowed((int) $host_id);
}

/**
 * A ranked list: card_distribution() rows in a container the stylesheet
 * colours, rotating the bars of rows without a status through the series
 * palette the trend lines and donuts use; a row with a status keeps its
 * status colour.
 *
 * @param array $rows The rows of card_distribution().
 *
 * @return string The HTML.
 */
function stream_dashboard_distribution(array $rows): string {
	return '<div class="streamDashDist">' . card_distribution($rows) . '</div>';
}

/**
 * A table inside a card.
 *
 * @param array $headers Header => true for a numeric column.
 * @param array $rows    Rows of cell HTML, already escaped.
 *
 * @return string The HTML.
 */
function stream_dashboard_table(array $headers, array $rows): string {
	$html = '<table class="streamDashTable"><thead><tr>';

	foreach ($headers as $header => $numeric) {
		$html .= '<th' . ($numeric ? ' class="streamDashNum"' : '') . '>' . html_escape($header) . '</th>';
	}

	$html   .= '</tr></thead><tbody>';
	$numeric = array_values($headers);

	foreach ($rows as $row) {
		$html .= '<tr>';

		foreach (array_values($row) as $index => $cell) {
			$html .= '<td' . (!empty($numeric[$index]) ? ' class="streamDashNum"' : '') . '>' . $cell . '</td>';
		}

		$html .= '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * The label and severity of each Stream Device status.
 *
 * @return array Status => label and severity.
 */
function stream_dashboard_device_states(): array {
	return array(
		'up'         => array(__('Up', 'stream'), 'up'),
		'recovering' => array(__('Recovering', 'stream'), 'warn'),
		'down'       => array(__('Down', 'stream'), 'down'),
		'unknown'    => array(__('Unknown', 'stream'), 'none'),
		'disabled'   => array(__('Disabled', 'stream'), 'none'),
	);
}

/**
 * Counts the Stream Devices by status.
 *
 * @param array $rows Rows of status, disabled and total.
 *
 * @return array Status => total, in the order of stream_dashboard_device_states().
 */
function stream_dashboard_device_counts(array $rows): array {
	$counts = array_fill_keys(array_keys(stream_dashboard_device_states()), 0);

	foreach ($rows as $row) {
		if ($row['disabled'] == 'on') {
			$state = 'disabled';
		} else {
			switch ((int) $row['status']) {
				case HOST_UP:
					$state = 'up';

					break;
				case HOST_RECOVERING:
					$state = 'recovering';

					break;
				case HOST_DOWN:
					$state = 'down';

					break;
				default:
					$state = 'unknown';
			}
		}

		$counts[$state] += (int) $row['total'];
	}

	return $counts;
}

/**
 * The label and severity of each age of a sender's latest data.
 *
 * @return array Bucket => label and severity.
 */
function stream_dashboard_fresh_states(): array {
	return array(
		'm1'  => array(__('Under 1 Minute', 'stream'), 'up'),
		'm5'  => array(__('1 to 5 Minutes', 'stream'), 'up'),
		'm15' => array(__('5 to 15 Minutes', 'stream'), 'warn'),
		'h1'  => array(__('15 to 60 Minutes', 'stream'), 'warn'),
		'old' => array(__('Over 1 Hour', 'stream'), 'down'),
	);
}

/**
 * The label and severity of each template state of a series.
 *
 * @return array State => label and severity; null takes a palette colour.
 */
function stream_dashboard_template_states(): array {
	return array(
		'associated'     => array(__('Graphed', 'stream'), 'up'),
		'not_associated' => array(__('Template Not Associated', 'stream'), 'warn'),
		'no_template'    => array(__('No Graph Template', 'stream'), null),
		'ignored'        => array(__('Ignored Data Source', 'stream'), null),
		'no_device'      => array(__('No Device', 'stream'), null),
		'unchecked'      => array(__('Not Checked Yet', 'stream'), null),
	);
}

/**
 * The label and severity of each data source state.
 *
 * @return array State => label and severity.
 */
function stream_dashboard_data_source_states(): array {
	return array(
		'receiving'       => array(__('Receiving', 'stream'), 'up'),
		'orphaned'        => array(__('Orphaned', 'stream'), 'warn'),
		'silent'          => array(__('Silent', 'stream'), 'down'),
		'never'           => array(__('Never Received', 'stream'), 'warn'),
		'device_down'     => array(__('Device Down', 'stream'), 'down'),
		'device_disabled' => array(__('Device Disabled', 'stream'), 'none'),
	);
}

/**
 * Orders totals as a list of states and makes donut segments of them.
 *
 * @param array $totals State => total.
 * @param array $states State => label and severity.
 *
 * @return array The segments.
 */
function stream_dashboard_state_segments(array $totals, array $states): array {
	$ordered  = array();
	$labels   = array();
	$severity = array();

	foreach ($states as $state => $info) {
		$ordered[$state] = (int) ($totals[$state] ?? 0);
		$labels[$state]  = $info[0];

		if ($info[1] !== null) {
			$severity[$state] = $info[1];
		}
	}

	return stream_dashboard_segments($ordered, $labels, $severity);
}

/**
 * The context of the cards: the chosen provider and the timespan's window.
 *
 * @param int $provider The provider, or 0 for all.
 * @param int $span     The timespan in seconds.
 *
 * @return array provider and window.
 */
function stream_dashboard_context(int $provider, int $span): array {
	return array(
		'provider' => $provider,
		'window'   => stream_dashboard_window($span, stream_dashboard_interval()),
	);
}

/**
 * The hint of a card: what it shows, and from when.
 *
 * @param string $key The card.
 * @param array  $ctx The context.
 *
 * @return string The hint.
 */
function stream_dashboard_hint(string $key, array $ctx): string {
	$hints = array(
		'overview'     => __('Senders, Stream Devices, series and data sources now', 'stream'),
		'devices'      => __('Stream Devices by status; the bar shows whether the Stream data of attached polled Devices arrives', 'stream'),
		'freshness'    => __('Senders by how long ago their data last arrived', 'stream'),
		'coverage'     => __('Stored series by whether a Graph Template graphs them', 'stream'),
		'data_sources' => __('Stream data sources by whether values still arrive, all providers', 'stream'),
		'staleness'    => __('Orphaned, silent and down Stream data sources by how long they have received nothing, and the Devices with the most, all providers', 'stream'),
		'series_trend' => __('Series updated in the last five minutes, per provider', 'stream'),
		'sender_trend' => __('Senders that reported in the last five minutes, and their series without a Device', 'stream'),
		'status_trend' => __('Stream Devices up and down after each Stream poller cycle, all providers', 'stream'),
		'poller'       => __('How long each Stream poller cycle took, all Data Collectors', 'stream'),
		'receivers'    => __('Enabled Receivers and those with senders, with their senders and series', 'stream'),
		'providers'    => $ctx['provider'] > 0 ? __('Senders of the provider per Receiver', 'stream') : __('Senders per provider', 'stream'),
		'transports'   => __('Stored series per transport', 'stream'),
		'dstypes'      => __('Stored series by data source type, and by sender interval', 'stream'),
		'automation'   => __('What creates Devices and graphs from Stream data, and Devices created in the last hour', 'stream'),
		'classes'      => __('Classes with the most series', 'stream'),
		'senders'      => __('Senders with the most metrics', 'stream'),
		'graphs'       => __('Graphs created from Stream data, all providers', 'stream'),
		'collectors'   => __('Senders per Data Collector, and Stream Devices moving or needing attention', 'stream'),
		'events'       => __('Data Collector moves, escalations and their resolution, all providers', 'stream'),
		'ingest'       => __('Batches that arrived late and values thrown away, all providers', 'stream'),
	);

	$hint  = $hints[$key] ?? '';
	$cards = stream_dashboard_cards();

	if (!empty($cards[$key]['timespan'])) {
		$spans = stream_dashboard_spans();

		return $hint . ' - ' . __('%s, per %s', $spans[$ctx['window']['span']], stream_collector_duration($ctx['window']['size']), 'stream');
	}

	if (in_array($key, array('coverage', 'data_sources', 'staleness', 'transports', 'dstypes', 'classes'), true)) {
		$time = (int) stream_dashboard_snapshot()['time'];

		return $hint . ' - ' . ($time > 0 ? __('as of %s', date('H:i', $time), 'stream') : __('being counted', 'stream'));
	}

	return $hint;
}

/**
 * card_tiles(), with each tile that has a 'link' made a link to the page
 * listing what it counts.  card_tiles() escapes what it is given, so the tile
 * it renders is turned into the link instead.
 *
 * @param array $tiles The tiles, as card_tiles() takes them, each with an
 *                     optional 'link' relative to the plugin's directory.
 *
 * @return string The tiles.
 */
function stream_dashboard_tiles(array $tiles): string {
	global $config;

	$html = '';

	foreach ($tiles as $tile) {
		$link = (string) ($tile['link'] ?? '');

		unset($tile['link']);

		$one = card_tiles(array($tile));

		// One tile inside the ccTiles wrapper, or Cacti changed its markup and the tiles stay plain
		if (!preg_match('/^<div class="ccTiles">(<div class="ccTile .*<\/div>)<\/div>$/s', $one, $match)) {
			return card_tiles(array_map(function ($tile) {
				unset($tile['link']);

				return $tile;
			}, $tiles));
		}

		if ($link === '') {
			$html .= $match[1];

			continue;
		}

		$href  = html_escape($config['url_path'] . 'plugins/stream/' . $link);
		$title = html_escape(__('Show them', 'stream'));

		$html .= preg_replace('/^<div class="ccTile /', '<a href="' . $href . '" title="' . $title . '" class="streamTileLink ccTile ', substr($match[1], 0, -6)) . '</a>';
	}

	return '<div class="ccTiles">' . $html . '</div>';
}

/**
 * Overview: the headline counts.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_overview(array $ctx): string {
	$provider = $ctx['provider'];
	$devices  = stream_dashboard_device_counts(stream_dashboard_devices($provider)['stream']);
	$snapshot = stream_dashboard_snapshot();
	$fresh    = stream_dashboard_snapshot_part($snapshot['fresh'], $provider);
	$series   = array_sum($fresh);
	$active   = (int) ($fresh['m5'] ?? 0);
	$silent   = (int) ($snapshot['data_sources']['silent'] ?? 0);
	$orphaned = (int) ($snapshot['data_sources']['orphaned'] ?? 0);
	$up       = 0;
	$enabled  = 0;

	foreach (stream_dashboard_receivers() as $r) {
		if (($provider == 0 || $r['provider_id'] === $provider) && $r['enabled'] == 'on') {
			$enabled++;
			$up += ($r['status_class'] == 'deviceUp') ? 1 : 0;
		}
	}

	$total = array_sum($devices) - $devices['disabled'];

	return stream_dashboard_tiles(array(
		array('value' => stream_dashboard_num(array_sum(stream_dashboard_fold(stream_dashboard_senders(), 'provider_id', 'senders', $provider))), 'label' => __('Senders', 'stream'), 'link' => 'stream_devices.php?reset=true'),
		array('value' => stream_dashboard_num($total), 'label' => __('Stream Devices', 'stream'), 'link' => 'stream_devices.php?reset=true'),
		array('value' => stream_dashboard_num($devices['down']), 'label' => __('Devices Down', 'stream'), 'severity' => $devices['down'] > 0 ? 'down' : ($total > 0 ? 'up' : 'none'), 'link' => 'stream_devices.php?reset=true&collector=down'),
		array('value' => stream_dashboard_num($active), 'label' => __('Active Series', 'stream'), 'severity' => ($series > 0 && $active == 0) ? 'down' : 'none', 'link' => 'stream_metrics.php?reset=true&host=-1'),
		array('value' => stream_dashboard_num($series), 'label' => __('Stored Series', 'stream'), 'link' => 'stream_metrics.php?reset=true&host=-1'),
		array('value' => stream_dashboard_num($snapshot['graphs']['total'] ?? 0), 'label' => __('Graphs', 'stream'), 'link' => 'stream_templates.php?reset=true'),
		array('value' => __('%s / %s', stream_dashboard_num($silent), stream_dashboard_num($orphaned), 'stream'), 'label' => __('Silent / Orphaned Data Sources', 'stream'), 'severity' => ($silent + $orphaned) > 0 ? 'warn' : 'none', 'link' => 'stream_data_sources.php?reset=true&host_id=-1&state=stale'),
		array('value' => __('%s of %s', stream_dashboard_num($up), stream_dashboard_num($enabled), 'stream'), 'label' => __('Receivers Up', 'stream'), 'severity' => $up < $enabled ? 'down' : ($enabled > 0 ? 'up' : 'none'), 'link' => 'stream_receivers.php?reset=true'),
	));
}

/**
 * Stream Devices by status, and the Stream state of attached polled Devices.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_devices(array $ctx): string {
	$data   = stream_dashboard_devices($ctx['provider']);
	$counts = stream_dashboard_device_counts($data['stream']);
	$total  = array_sum($counts);
	$html   = '';

	if ($total == 0) {
		$html .= stream_dashboard_empty(__('No Stream Devices yet.', 'stream'));
	} else {
		$html .= card_donut(stream_dashboard_state_segments($counts, stream_dashboard_device_states()),
			stream_dashboard_pct(stream_dashboard_share($counts['up'], $total - $counts['disabled'])), __('Up', 'stream'), true);
	}

	$attached = $data['attached'];

	if (cacti_sizeof($attached)) {
		$sum = (float) array_sum($attached);
		$bar = array();

		foreach (array(STREAM_STATE_RECEIVING => array(__('Receiving', 'stream'), 'up'), STREAM_STATE_SILENT => array(__('Silent', 'stream'), 'down'), STREAM_STATE_UNKNOWN => array(__('Unknown', 'stream'), 'none')) as $state => $info) {
			$bar[] = array('percent' => stream_dashboard_share((float) ($attached[$state] ?? 0), $sum), 'severity' => $info[1], 'label' => sprintf('%s (%s)', $info[0], stream_dashboard_num($attached[$state] ?? 0)));
		}

		$html .= stream_dashboard_caption(__('Attached Polled Devices: %s', stream_dashboard_num($sum), 'stream')) . card_stackbar($bar, true);
	}

	return $html;
}

/**
 * Senders by the age of their latest data.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_freshness(array $ctx): string {
	$totals = stream_dashboard_fold(stream_dashboard_senders(), 'fresh', 'senders', $ctx['provider']);
	$sum    = (float) array_sum($totals);

	if ($sum == 0) {
		return stream_dashboard_empty(__('No senders yet.', 'stream'));
	}

	$share    = stream_dashboard_share((float) (($totals['m1'] ?? 0) + ($totals['m5'] ?? 0)), $sum);
	$segments = array();

	foreach (stream_dashboard_fresh_states() as $bucket => $info) {
		$segments[] = array('percent' => stream_dashboard_share((float) ($totals[$bucket] ?? 0), $sum), 'severity' => $info[1], 'label' => sprintf('%s (%s)', $info[0], stream_dashboard_num($totals[$bucket] ?? 0)));
	}

	// A donut the size of the other cards', its legend the age of each sender's data
	return card_donut($segments, stream_dashboard_pct($share), __('within 5 minutes', 'stream'), true);
}

/**
 * Stored series by template state.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_coverage(array $ctx): string {
	$totals = stream_dashboard_snapshot_part(stream_dashboard_snapshot()['states'], $ctx['provider']);
	$sum    = (float) array_sum($totals);

	if ($sum == 0) {
		return stream_dashboard_empty(__('No series stored yet.', 'stream'));
	}

	return card_donut(stream_dashboard_state_segments($totals, stream_dashboard_template_states()),
		stream_dashboard_pct(stream_dashboard_share((float) ($totals['associated'] ?? 0), $sum)), __('Graphed', 'stream'), true);
}

/**
 * Stream data sources by state.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_data_sources(array $ctx): string {
	$totals = stream_dashboard_snapshot()['data_sources'];
	$sum    = (float) array_sum($totals);

	if ($sum == 0) {
		return stream_dashboard_empty(__('No Stream data sources yet.', 'stream'));
	}

	return card_donut(stream_dashboard_state_segments($totals, stream_dashboard_data_source_states()),
		stream_dashboard_pct(stream_dashboard_share((float) ($totals['receiving'] ?? 0), $sum - (int) ($totals['device_disabled'] ?? 0))), __('Receiving', 'stream'), true);
}

/**
 * Stale data sources: Orphaned, Silent and down ones by how long they have
 * received nothing, how many have had their metrics purged from Device
 * Metrics, and the Devices with the most, each linked to Data Streams >
 * Data Sources showing them.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_staleness(array $ctx): string {
	global $config;

	$stale = stream_dashboard_snapshot()['stale'] ?? array();
	$sum   = (float) array_sum($stale['buckets'] ?? array());

	if ($sum == 0) {
		return stream_dashboard_empty(__('Every Stream data source receives values.', 'stream'));
	}

	$buckets = array(
		'h1'    => array(__('Under 1 Hour', 'stream'), 'warn'),
		'd1'    => array(__('1 Hour to 1 Day', 'stream'), 'warn'),
		'd7'    => array(__('1 to 7 Days', 'stream'), 'down'),
		'older' => array(__('Over 7 Days', 'stream'), 'down'),
	);
	$bar = array();

	foreach ($buckets as $bucket => $info) {
		$bar[] = array('percent' => stream_dashboard_share((float) ($stale['buckets'][$bucket] ?? 0), $sum), 'severity' => $info[1], 'label' => sprintf('%s (%s)', $info[0], stream_dashboard_num($stale['buckets'][$bucket] ?? 0)));
	}

	$base  = $config['url_path'] . 'plugins/stream/stream_data_sources.php?reset=true&filter=';
	$link  = function (string $text, string $query) use ($base): string {
		return '<a class="linkEditMain" href="' . html_escape($base . $query) . '">' . html_escape($text) . '</a>';
	};

	$states = $stale['states'] ?? array();
	$counts = array();

	foreach (array(
		array(__('Orphaned', 'stream'), $states['orphaned'] ?? 0, '&host_id=-1&state=orphaned&age=any'),
		array(__('Silent', 'stream'), $states['silent'] ?? 0, '&host_id=-1&state=silent&age=any'),
		array(__('Device Down', 'stream'), $states['device_down'] ?? 0, '&host_id=-1&state=device_down&age=any'),
		array(__('Metrics Purged from Device Metrics', 'stream'), $stale['purged'] ?? 0, '&host_id=-1&state=all&age=purged'),
	) as $count) {
		$counts[] = array($count[1] > 0 ? $link($count[0], $count[2]) : html_escape($count[0]), stream_dashboard_num($count[1]));
	}

	$html = stream_dashboard_table(array(__('Data Sources', 'stream') => false, __('Count', 'stream') => true), $counts);

	$html .= card_stackbar($bar, true);

	$rows = array();

	foreach ($stale['devices'] ?? array() as $device) {
		list($host_id, $description, $orphaned, $silent, $oldest) = $device;

		if (!stream_dashboard_device_allowed($host_id)) {
			continue;
		}

		$rows[] = array(
			$link($description, '&host_id=' . (int) $host_id . '&state=all&age=any'),
			$orphaned > 0 ? $link(stream_dashboard_num($orphaned), '&host_id=' . (int) $host_id . '&state=orphaned&age=any') : '0',
			stream_dashboard_num($silent),
			html_escape(stream_collector_duration(max(0, (int) $oldest))),
		);
	}

	if (cacti_sizeof($rows)) {
		$html .= stream_dashboard_caption(__('Devices with the most', 'stream'))
			. stream_dashboard_table(array(__('Device', 'stream') => false, __('Orphaned', 'stream') => true, __('Silent', 'stream') => true, __('Oldest', 'stream') => true), $rows);
	}

	return $html;
}

/**
 * A per provider trend: the total as a statistic with its change over the
 * timespan, and a line per provider, the six largest, or for one provider,
 * or with a second column, the total's own lines.
 *
 * @param array  $ctx         The context.
 * @param string $column      The trend column.
 * @param string $label       The statistic's label.
 * @param string $extra       Optional second column drawn beside the total.
 * @param string $extra_label The second column's label.
 *
 * @return string The body.
 */
function stream_dashboard_trend(array $ctx, string $column, string $label, string $extra = '', string $extra_label = ''): string {
	$window = $ctx['window'];
	$rows   = stream_dashboard_history($window, $ctx['provider']);

	if (!cacti_sizeof($rows)) {
		return stream_dashboard_empty(__('No history yet; the Stream poller records it every polling cycle.', 'stream'));
	}

	$totals = stream_dashboard_history_totals($rows);
	$total  = stream_dashboard_series($totals, $column, $window['count']);
	$series = array();

	if ($ctx['provider'] > 0 || $extra !== '') {
		$series[] = array('label' => $label, 'values' => $total);

		if ($extra !== '') {
			$series[] = array('label' => $extra_label, 'values' => stream_dashboard_series($totals, $extra, $window['count']));
		}
	} else {
		$by = array();

		foreach ($rows as $row) {
			$by[(int) $row['provider_id']][] = $row;
		}

		$latest = array();

		foreach ($by as $id => $list) {
			$latest[$id] = stream_dashboard_last(stream_dashboard_series($list, $column, $window['count'])) ?? 0;
		}

		arsort($latest);

		foreach (array_slice(array_keys($latest), 0, 6) as $id) {
			$series[] = array('label' => stream_dashboard_provider_name($id), 'values' => stream_dashboard_series($by[$id], $column, $window['count']));
		}
	}

	return card_stat(stream_dashboard_num(stream_dashboard_last($total) ?? 0), $label, stream_dashboard_delta($total))
		. stream_dashboard_lines($series, $label, $window);
}

/**
 * Series updated in the last five minutes over the timespan.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_series_trend(array $ctx): string {
	return stream_dashboard_trend($ctx, 'records', __('Active Series', 'stream'));
}

/**
 * Senders over the timespan.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_sender_trend(array $ctx): string {
	return stream_dashboard_trend($ctx, 'devices', __('Active Senders', 'stream'), 'devices_unmanaged', __('Series Without a Device', 'stream'));
}

/**
 * Stream Devices up and down over the timespan.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_status_trend(array $ctx): string {
	$window  = $ctx['window'];
	$buckets = stream_dashboard_poller_history($window)['buckets'];

	if (!cacti_sizeof($buckets)) {
		return stream_dashboard_empty(__('No history yet; the Stream poller records it every polling cycle.', 'stream'));
	}

	$up   = stream_dashboard_series($buckets, 'up', $window['count']);
	$down = stream_dashboard_series($buckets, 'down', $window['count']);

	return '<div class="streamDashStats">'
		. card_stat(stream_dashboard_num(stream_dashboard_last($up) ?? 0), __('Up', 'stream'), stream_dashboard_delta($up))
		. card_stat(stream_dashboard_num(stream_dashboard_last($down) ?? 0), __('Down', 'stream'), stream_dashboard_delta($down), false)
		. '</div>'
		. stream_dashboard_lines(array(
			array('label' => __('Up', 'stream'), 'values' => $up),
			array('label' => __('Down', 'stream'), 'values' => $down),
		), __('Stream Devices up and down', 'stream'), $window);
}

/**
 * The Stream poller's run time.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_poller(array $ctx): string {
	$window   = $ctx['window'];
	$data     = stream_dashboard_poller_history($window);
	$interval = stream_dashboard_interval();

	if (!cacti_sizeof($data['latest'])) {
		return stream_dashboard_empty(__('No history yet; the Stream poller records it every polling cycle.', 'stream'));
	}

	$runtime = stream_dashboard_series($data['buckets'], 'runtime', $window['count']);
	$peaks   = card_samples(stream_dashboard_series($data['buckets'], 'runtime_max', $window['count']));
	$known   = card_samples($runtime);
	$html    = '';

	if (cacti_sizeof($known)) {
		$max = cacti_sizeof($peaks) ? max($peaks) : max($known);
		$avg = array_sum($known) / cacti_sizeof($known);
		$sev = $max > $interval * 0.8 ? 'down' : ($max > $interval * 0.5 ? 'warn' : 'up');

		$html .= card_bullet(min($known), $avg, $max, __('Run Time', 'stream'),
			__('min %s s, avg %s s, max %s s', number_format_i18n(min($known), 2), number_format_i18n($avg, 2), number_format_i18n($max, 2), 'stream'),
			$sev, 0.0, (float) $interval);

		$html .= card_sparkline($runtime, __('Average run time', 'stream'), $sev) . stream_dashboard_axis($window);
	}

	$pollers = stream_dashboard_pollers();
	$rows    = array();

	foreach ($data['latest'] as $row) {
		$age    = max(0, time() - (int) $row['time']);
		$late   = $age > $interval * 3;
		$rows[] = array(
			html_escape($pollers[$row['poller_id']] ?? __('Data Collector %d', $row['poller_id'], 'stream')),
			stream_status_pill($late ? __('Late', 'stream') : __('Running', 'stream'), $late ? 'deviceDown' : 'deviceUp', __('Last cycle %s ago', stream_collector_duration($age), 'stream')),
			html_escape(number_format_i18n((float) $row['runtime'], 2) . ' s'),
		);
	}

	return $html . stream_dashboard_table(array(__('Data Collector', 'stream') => false, __('Status', 'stream') => false, __('Last Run Time', 'stream') => true), $rows);
}

/**
 * The Receivers, with their status, senders and series.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_receivers(array $ctx): string {
	$senders = stream_dashboard_fold(stream_dashboard_senders(), 'receiver_id', 'senders');
	$rows    = array();

	foreach (stream_dashboard_receivers() as $r) {
		if ($ctx['provider'] > 0 && $r['provider_id'] !== $ctx['provider']) {
			continue;
		}

		$rows[] = array(
			html_escape($r['name']),
			stream_status_pill($r['status'], $r['status_class'], $r['status_title']),
			stream_dashboard_num($senders[(string) $r['id']] ?? 0),
			stream_dashboard_num($r['records']),
			$r['age'] === null || $r['records'] == 0 ? '-' : html_escape(stream_collector_duration($r['age'])),
		);
	}

	if (!cacti_sizeof($rows)) {
		return stream_dashboard_empty(__('No Receivers are enabled.', 'stream'));
	}

	return stream_dashboard_table(array(
		__('Receiver', 'stream')  => false,
		__('Status', 'stream')    => false,
		__('Senders', 'stream')   => true,
		__('Series', 'stream')    => true,
		__('Last Data', 'stream') => true,
	), $rows);
}

/**
 * Senders per provider, or per Receiver of the chosen provider.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_providers(array $ctx): string {
	$senders = stream_dashboard_senders();
	$labels  = array('other' => __('Other', 'stream'));

	if ($ctx['provider'] > 0) {
		$totals = stream_dashboard_fold($senders, 'receiver_id', 'senders', $ctx['provider']);

		foreach (stream_dashboard_receivers() as $r) {
			$labels[(string) $r['id']] = $r['name'];
		}
	} else {
		$totals = stream_dashboard_fold($senders, 'provider_id', 'senders');

		foreach (array_keys($totals) as $id) {
			$labels[(string) $id] = stream_dashboard_provider_name((int) $id);
		}
	}

	$sum = array_sum($totals);

	if ($sum == 0) {
		return stream_dashboard_empty(__('No senders yet.', 'stream'));
	}

	return card_donut(stream_dashboard_segments(stream_dashboard_top($totals, 5, 'other'), $labels), stream_dashboard_num($sum), __('Senders', 'stream'), true);
}

/**
 * Stored series per transport.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_transports(array $ctx): string {
	$providers = stream_dashboard_providers();
	$totals    = array();

	foreach (stream_dashboard_snapshot()['fresh'] as $id => $groups) {
		if ($ctx['provider'] > 0 && (int) $id !== $ctx['provider']) {
			continue;
		}

		$method          = (string) ($providers[(int) $id]['method'] ?? '');
		$totals[$method] = ($totals[$method] ?? 0) + array_sum((array) $groups);
	}

	arsort($totals);

	$sum = array_sum($totals);

	if ($sum == 0) {
		return stream_dashboard_empty(__('No series stored yet.', 'stream'));
	}

	$labels = array();

	foreach (array_keys($totals) as $method) {
		$labels[$method] = stream_dashboard_method_name((string) $method);
	}

	return card_donut(stream_dashboard_segments($totals, $labels), stream_dashboard_num($sum), __('Series', 'stream'), true);
}

/**
 * Stored series by data source type and sender interval.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_dstypes(array $ctx): string {
	$snapshot = stream_dashboard_snapshot();
	$types    = stream_dashboard_snapshot_part($snapshot['dstypes'], $ctx['provider']);
	$sum      = array_sum($types);

	if ($sum == 0) {
		return stream_dashboard_empty(__('No series stored yet.', 'stream'));
	}

	$labels = array('UNKNOWN' => __('Unknown', 'stream'), 'other' => __('Other', 'stream'));
	$html   = card_donut(stream_dashboard_segments(stream_dashboard_top($types, 5, 'other'), $labels), stream_dashboard_num($sum), __('Series', 'stream'), true);
	$rows   = array();

	foreach (stream_dashboard_top(stream_dashboard_snapshot_part($snapshot['intervals'], $ctx['provider']), 5, 'other') as $seconds => $total) {
		$label  = $seconds === 'other' ? __('Other', 'stream') : ((int) $seconds > 0 ? stream_collector_duration((int) $seconds) : __('Unknown', 'stream'));
		$rows[] = array('label' => $label, 'value' => $total, 'display' => stream_dashboard_num($total));
	}

	return $html . stream_dashboard_caption(__('Sender Intervals', 'stream')) . stream_dashboard_distribution($rows);
}

/**
 * Device Automation's settings and recent creations.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_automation(array $ctx): string {
	$data  = stream_dashboard_automation();
	$state = function (bool $on): string {
		return $on ? __('On', 'stream') : __('Off', 'stream');
	};

	$html = stream_dashboard_tiles(array(
		array('value' => $state($data['settings']['host']), 'label' => __('Devices', 'stream'), 'severity' => $data['settings']['host'] ? 'up' : 'warn'),
		array('value' => $state($data['settings']['graph']), 'label' => __('Graphs', 'stream'), 'severity' => $data['settings']['graph'] ? 'up' : 'warn'),
		array('value' => $state($data['settings']['attach']), 'label' => __('Attach', 'stream')),
		array('value' => stream_dashboard_num($data['rules']), 'label' => __('Device Rules', 'stream'), 'link' => 'stream_rules.php?reset=true'),
	));

	if ($data['limit'] > 0) {
		$pct   = stream_dashboard_share($data['created'], $data['limit']);
		$html .= card_gauge($pct, __('%s of %s', stream_dashboard_num($data['created']), stream_dashboard_num($data['limit']), 'stream'), __('Devices created this hour', 'stream'),
			$pct >= 100 ? 'down' : ($pct >= 80 ? 'warn' : 'up'));
	} else {
		$html .= card_stat(stream_dashboard_num($data['created']), __('Devices created this hour', 'stream'));
	}

	$links = $data['links'];

	if (cacti_sizeof($links)) {
		$labels = array(
			'rule'      => __('Linked by Rule', 'stream'),
			'manual'    => __('Linked by Hand', 'stream'),
			'ambiguous' => __('Ambiguous', 'stream'),
			'detached'  => __('Detached', 'stream'),
		);
		$rows = array();

		arsort($links);

		foreach ($links as $source => $total) {
			$rows[] = array('label' => $labels[$source] ?? ucfirst((string) $source), 'value' => (int) $total, 'display' => stream_dashboard_num($total), 'severity' => $source == 'ambiguous' ? 'warn' : 'none');
		}

		$html .= stream_dashboard_caption(__('Senders Linked to Existing Devices', 'stream')) . stream_dashboard_distribution($rows);
	}

	return $html;
}

/**
 * The classes with the most series.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_classes(array $ctx): string {
	$classes = stream_dashboard_snapshot()['classes'][$ctx['provider']] ?? array();

	if (!cacti_sizeof($classes)) {
		return stream_dashboard_empty(__('No series stored yet.', 'stream'));
	}

	$rows = array();

	foreach ($classes as $class) {
		$rows[] = array(
			'label'   => (string) $class[0] === '' ? __('(none)', 'stream') : (string) $class[0],
			'value'   => (int) $class[1],
			'display' => __('%s series, %s senders', stream_dashboard_num($class[1]), stream_dashboard_num($class[2]), 'stream'),
		);
	}

	return stream_dashboard_distribution($rows);
}

/**
 * The senders with the most metrics.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_senders(array $ctx): string {
	$senders = stream_dashboard_top_senders($ctx['provider']);

	if (!cacti_sizeof($senders)) {
		return stream_dashboard_empty(__('No senders yet.', 'stream'));
	}

	$timeout = stream_collector_default_timeout();
	$rows    = array();

	foreach ($senders as $s) {
		if (!stream_dashboard_device_allowed($s['host_id'])) {
			continue;
		}

		$age    = (int) $s['age'];
		$rows[] = array(
			'label'    => (string) ($s['description'] ?? '') !== '' ? (string) $s['description'] : (string) $s['host'],
			'value'    => (int) $s['metrics'],
			'display'  => __('%s metrics, %s ago', stream_dashboard_num($s['metrics']), stream_collector_duration($age), 'stream'),
			'severity' => $age > $timeout ? 'down' : 'none',
		);
	}

	return stream_dashboard_distribution($rows);
}

/**
 * Graphs created from Stream data.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_graphs(array $ctx): string {
	$window   = $ctx['window'];
	$snapshot = stream_dashboard_snapshot();
	$graphs   = $snapshot['graphs'];
	$created  = stream_dashboard_series(stream_dashboard_poller_history($window)['buckets'], 'graphs', $window['count'], 0);

	$html = stream_dashboard_tiles(array(
		array('value' => stream_dashboard_num($graphs['total'] ?? 0), 'label' => __('Graphs', 'stream')),
		array('value' => stream_dashboard_num($graphs['devices'] ?? 0), 'label' => __('Devices Graphed', 'stream')),
		array('value' => stream_dashboard_num($graphs['day'] ?? 0), 'label' => __('Last 24 Hours', 'stream')),
		array('value' => stream_dashboard_num(array_sum($created)), 'label' => __('In Timespan', 'stream')),
	));

	$html .= card_columns($created, __('Graphs created', 'stream'), 'up') . stream_dashboard_axis($window);

	if (cacti_sizeof($snapshot['templates'])) {
		$rows = array();

		foreach ($snapshot['templates'] as $template) {
			$rows[] = array('label' => (string) $template[0], 'value' => (int) $template[1], 'display' => stream_dashboard_num($template[1]));
		}

		$html .= stream_dashboard_caption(__('Graphs per Graph Template', 'stream')) . stream_dashboard_distribution($rows);
	}

	return $html;
}

/**
 * Senders per Data Collector, and Stream Devices moving or escalated.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_collectors(array $ctx): string {
	$pollers = stream_dashboard_pollers();
	$totals  = stream_dashboard_fold(stream_dashboard_senders(), 'poller_id', 'senders', $ctx['provider']);
	$moving  = 0;
	$alerts  = 0;

	foreach (stream_dashboard_collectors()['states'] as $state => $total) {
		if (stream_collector_escalated((string) $state)) {
			$alerts += (int) $total;
		} elseif ($state != 'ok') {
			$moving += (int) $total;
		}
	}

	$html = stream_dashboard_tiles(array(
		array('value' => stream_dashboard_num(cacti_sizeof($totals)), 'label' => __('Collectors Receiving', 'stream')),
		array('value' => stream_dashboard_num($moving), 'label' => __('Devices Moving', 'stream'), 'severity' => $moving > 0 ? 'warn' : 'none', 'link' => 'stream_devices.php?reset=true&collector=moving'),
		array('value' => stream_dashboard_num($alerts), 'label' => __('Need Attention', 'stream'), 'severity' => $alerts > 0 ? 'down' : 'up', 'link' => 'stream_devices.php?reset=true&collector=attention'),
	));

	$rows = array();

	foreach ($totals as $id => $total) {
		$rows[] = array('label' => $pollers[$id] ?? __('Data Collector %d', $id, 'stream'), 'value' => $total, 'display' => __('%s senders', stream_dashboard_num($total), 'stream'));
	}

	return $html . (cacti_sizeof($rows) ? stream_dashboard_distribution($rows) : stream_dashboard_empty(__('No senders yet.', 'stream')));
}

/**
 * Data Collector moves and escalations over the timespan.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_events(array $ctx): string {
	$window = $ctx['window'];
	$data   = stream_dashboard_events($window);
	$kinds  = stream_dashboard_fold($data['buckets'], 'kind', 'total');
	$per    = array_fill(0, $window['count'], 0);

	foreach ($data['buckets'] as $row) {
		$b = (int) $row['b'];

		if ($b >= 0 && $b < $window['count']) {
			$per[$b] += (int) $row['total'];
		}
	}

	$html = card_tiles(array(
		array('value' => stream_dashboard_num($kinds['move'] ?? 0), 'label' => __('Moves', 'stream')),
		array('value' => stream_dashboard_num($kinds['escalated'] ?? 0), 'label' => __('Escalations', 'stream'), 'severity' => ($kinds['escalated'] ?? 0) > 0 ? 'down' : 'none'),
		array('value' => stream_dashboard_num($kinds['resolved'] ?? 0), 'label' => __('Resolved', 'stream'), 'severity' => ($kinds['resolved'] ?? 0) > 0 ? 'up' : 'none'),
	));

	$html .= card_columns($per, __('Collector events', 'stream'), ($kinds['escalated'] ?? 0) > 0 ? 'warn' : 'none') . stream_dashboard_axis($window);

	if (cacti_sizeof($data['recent'])) {
		$pollers = stream_dashboard_pollers();
		$states  = stream_collector_states();
		$rows    = array();

		foreach ($data['recent'] as $e) {
			if (!stream_dashboard_device_allowed($e['host_id'])) {
				continue;
			}

			$event  = $e['event'] == 'move' ? __('Moved', 'stream') : ($e['event'] == 'resolved' ? __('Resolved', 'stream') : ($states[$e['event']][0] ?? $e['event']));
			$rows[] = array(
				html_escape(date('M j H:i', (int) $e['time'])),
				html_escape((string) ($e['description'] ?? '') !== '' ? (string) $e['description'] : '#' . $e['host_id']),
				'<span title="' . html_escape($e['detail']) . '">' . html_escape($event) . '</span>',
				html_escape($e['to_poller_id'] > 0 ? ($pollers[$e['to_poller_id']] ?? '#' . $e['to_poller_id']) : '-'),
			);
		}

		$html .= cacti_sizeof($rows) ? stream_dashboard_table(array(__('Time', 'stream') => false, __('Device', 'stream') => false, __('Event', 'stream') => false, __('To', 'stream') => false), $rows) : '';
	}

	return $html;
}

/**
 * Batches that arrived late and values thrown away.
 *
 * @param array $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body_ingest(array $ctx): string {
	$data   = stream_dashboard_collectors();
	$totals = $data['totals'];
	$late   = stream_dashboard_share((float) $totals['stale_batches'], (float) $totals['batches']);

	$html = card_tiles(array(
		array('value' => stream_dashboard_num($totals['batches']), 'label' => __('Batches', 'stream')),
		array('value' => stream_dashboard_num($totals['stale_batches']), 'label' => __('Late Batches', 'stream'), 'severity' => $totals['stale_batches'] > 0 ? 'warn' : 'up'),
		array('value' => stream_dashboard_num($totals['discarded']), 'label' => __('Values Discarded', 'stream'), 'severity' => $totals['discarded'] > 0 ? 'down' : 'up'),
	));

	$html .= card_bar($late, __('%s of batches arrived late', stream_dashboard_pct($late), 'stream'), $late >= 5 ? 'down' : ($late > 0 ? 'warn' : 'up'));

	if (cacti_sizeof($data['offenders'])) {
		$pollers = stream_dashboard_pollers();
		$rows    = array();

		foreach ($data['offenders'] as $o) {
			if (!stream_dashboard_device_allowed($o['host_id'])) {
				continue;
			}

			$rows[] = array(
				html_escape((string) ($o['description'] ?? '') !== '' ? (string) $o['description'] : '#' . $o['host_id']),
				html_escape($pollers[$o['poller_id']] ?? '#' . $o['poller_id']),
				stream_dashboard_num($o['stale_batches']),
				stream_dashboard_num($o['discarded']),
			);
		}

		$html .= cacti_sizeof($rows) ? stream_dashboard_table(array(__('Device', 'stream') => false, __('Data Collector', 'stream') => false, __('Late', 'stream') => true, __('Discarded', 'stream') => true), $rows) : '';
	}

	return $html;
}

/**
 * The header severity of a card.
 *
 * @param string $key The card.
 * @param array  $ctx The context.
 *
 * @return string up, warn, down or none.
 */
function stream_dashboard_severity(string $key, array $ctx): string {
	switch ($key) {
		case 'overview':
		case 'devices':
			$counts = stream_dashboard_device_counts(stream_dashboard_devices($ctx['provider'])['stream']);

			return $counts['down'] > 0 ? 'down' : ($counts['up'] > 0 ? 'up' : 'none');
		case 'freshness':
			$totals = stream_dashboard_fold(stream_dashboard_senders(), 'fresh', 'senders', $ctx['provider']);

			return ($totals['old'] ?? 0) > 0 ? 'warn' : (array_sum($totals) > 0 ? 'up' : 'none');
		case 'data_sources':
			$totals = stream_dashboard_snapshot()['data_sources'];

			return ($totals['silent'] ?? 0) > 0 || ($totals['orphaned'] ?? 0) > 0 ? 'warn' : (($totals['receiving'] ?? 0) > 0 ? 'up' : 'none');
		case 'staleness':
			$stale = stream_dashboard_snapshot()['stale'] ?? array();

			return array_sum($stale['buckets'] ?? array()) > 0 ? 'warn' : 'none';
		case 'receivers':
			foreach (stream_dashboard_receivers() as $r) {
				if (($ctx['provider'] == 0 || $r['provider_id'] === $ctx['provider']) && $r['status_class'] == 'deviceDown') {
					return 'down';
				}
			}

			return 'none';
		case 'collectors':
			foreach (stream_dashboard_collectors()['states'] as $state => $total) {
				if ($total > 0 && stream_collector_escalated((string) $state)) {
					return 'down';
				}
			}

			return 'none';
		case 'ingest':
			return stream_dashboard_collectors()['totals']['discarded'] > 0 ? 'warn' : 'none';
	}

	return 'none';
}

/**
 * Renders the body of a card.
 *
 * @param string $key The card.
 * @param array  $ctx The context.
 *
 * @return string The body.
 */
function stream_dashboard_body(string $key, array $ctx): string {
	$function = 'stream_dashboard_body_' . $key;

	return isset(stream_dashboard_cards()[$key]) && function_exists($function) ? $function($ctx) : '';
}

/**
 * Wraps a card body in the Card API chrome: the drag handle, the title and
 * the expand, collapse, maximize, refresh and remove tools.
 *
 * @param string $key      The card.
 * @param array  $ctx      The context.
 * @param bool   $expanded Whether it opens expanded.
 *
 * @return string The card, empty for an unknown key.
 */
function stream_dashboard_render_card(string $key, array $ctx, bool $expanded = false): string {
	global $config;

	$cards = stream_dashboard_cards();

	if (!isset($cards[$key])) {
		return '';
	}

	$card     = $cards[$key];
	$expanded = $card['expandable'] && $expanded;
	$tool     = function (string $name, string $label, string $icon): string {
		return '<button type="button" class="ccTool" data-tool="' . $name . '" aria-label="' . html_escape($label) . '" title="' . html_escape($label) . '"><i class="fa ' . $icon . '" aria-hidden="true"></i></button>';
	};

	$tools = '';

	if ($card['expandable']) {
		$tools .= $tool('expand', __('Show more', 'stream'), 'fa-chevron-down');
		$tools .= $tool('collapse', __('Show less', 'stream'), 'fa-chevron-up');
	}

	$tools .= $tool('maximize', __('Open in a dialog', 'stream'), 'fa-window-maximize');
	$tools .= $tool('refresh', __('Refresh', 'stream'), 'fa-sync-alt');
	$tools .= $tool('remove', __('Remove from page', 'stream'), 'fa-times');

	$classes = 'ccCard ccW' . $card['span'] . ($card['expandable'] ? ' ccCardExpandable' : '') . ($expanded ? ' ccCardExpanded' : '');
	$hint    = stream_dashboard_hint($key, $ctx);
	$link    = '';

	if ($card['link'] !== '') {
		// reset=true drops the page's remembered filters, while the link's own filters still apply
		$href = $card['link'] . (strpos($card['link'], '?') === false ? '?' : '&') . 'reset=true';
		$link = '<a class="streamDashMore" href="' . html_escape($config['url_path'] . 'plugins/stream/' . $href) . '">' . __esc('Details', 'stream') . ' <i class="fa fa-angle-right" aria-hidden="true"></i></a>';
	}

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . card_severity(stream_dashboard_severity($key, $ctx)) . '"'
		. ($card['expandable'] ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'stream') . '"><i class="fa fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle" title="' . html_escape($hint) . '">' . html_escape($card['title']) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">'
		. '<p class="streamDashHint">' . html_escape($hint) . '</p>'
		. stream_dashboard_body($key, $ctx)
		. $link
		. '</div>'
		. '</section>';
}

/**
 * Validates a saved layout against the cards.  Without a usable layout
 * every card is shown in its default order; a card added since the layout
 * was saved is appended unless the user removed it.
 *
 * @param mixed $saved     The decoded layout: order, expanded and removed.
 * @param array $available The card keys in their default order.
 *
 * @return array order and expanded.
 */
function stream_dashboard_layout_normalize($saved, array $available): array {
	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return array('order' => $available, 'expanded' => array());
	}

	$order = array();

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	$removed = isset($saved['removed']) && is_array($saved['removed']) ? $saved['removed'] : array();

	foreach ($available as $key) {
		if (!in_array($key, $order, true) && !in_array($key, $removed, true)) {
			$order[] = $key;
		}
	}

	$expanded = array();

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array((string) $key, $order, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return array('order' => $order, 'expanded' => $expanded);
}

/**
 * Builds the layout to store from a posted one: the cards in the posted
 * order, the expanded ones, and every card left out as removed.
 *
 * @param mixed $posted    The decoded posted layout: order and expanded.
 * @param array $available The card keys.
 *
 * @return array order, expanded and removed.
 */
function stream_dashboard_layout_posted($posted, array $available): array {
	if (!is_array($posted) || !isset($posted['order']) || !is_array($posted['order'])) {
		$layout = array('order' => array(), 'expanded' => array());
	} else {
		$layout = stream_dashboard_layout_normalize(array('order' => $posted['order'], 'expanded' => $posted['expanded'] ?? array(), 'removed' => $available), $available);
	}

	$layout['removed'] = array_values(array_diff($available, $layout['order']));

	return $layout;
}

/**
 * The current user's layout.
 *
 * @return array order and expanded.
 */
function stream_dashboard_layout(): array {
	return stream_dashboard_layout_normalize(json_decode((string) read_user_setting('stream_dashboard_layout', '', true), true), array_keys(stream_dashboard_cards()));
}

/**
 * The auto-refresh intervals offered, in seconds.
 *
 * @return array Seconds => label.
 */
function stream_dashboard_refresh_intervals(): array {
	return array(
		0   => __('Never', 'stream'),
		60  => __('1 Minute', 'stream'),
		120 => __('%d Minutes', 2, 'stream'),
		300 => __('%d Minutes', 5, 'stream'),
		600 => __('%d Minutes', 10, 'stream'),
	);
}

/**
 * Prints the filters above the grid: provider, timespan, auto-refresh, the
 * add card catalogue and refresh all.
 *
 * @param array $ctx     The context.
 * @param int   $refresh The auto-refresh interval.
 * @param array $absent  The keys of the cards not on the page.
 *
 * @return void
 */
function stream_dashboard_toolbar(array $ctx, int $refresh, array $absent): void {
	$cards = stream_dashboard_cards();

	print '<div class="ccToolbar streamDashToolbar">';

	print '<label class="ccToolbarLabel" for="stream_dashboard_provider">' . __esc('Provider', 'stream') . '</label>';
	print '<select id="stream_dashboard_provider" class="streamDashFilter">';
	print '<option value="0"' . ($ctx['provider'] == 0 ? ' selected' : '') . '>' . __esc('All', 'stream') . '</option>';

	$in_use = stream_dashboard_providers_in_use();

	foreach (stream_dashboard_providers() as $id => $p) {
		// the chosen provider stays listed after it falls out of use
		if (isset($in_use[$id]) || $ctx['provider'] == $id) {
			print '<option value="' . $id . '"' . ($ctx['provider'] == $id ? ' selected' : '') . '>' . html_escape($p['name']) . '</option>';
		}
	}

	print '</select>';

	print '<label class="ccToolbarLabel" for="stream_dashboard_span">' . __esc('Timespan', 'stream') . '</label>';
	print '<select id="stream_dashboard_span" class="streamDashFilter">';

	foreach (stream_dashboard_spans() as $seconds => $label) {
		print '<option value="' . $seconds . '"' . ($ctx['window']['span'] == $seconds ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print '</select>';

	print '<label class="ccToolbarLabel" for="stream_dashboard_add">' . __esc('Add Card', 'stream') . '</label>';
	print '<select id="stream_dashboard_add" class="ccAdd streamDashFilter"><option value="">' . __esc('Add a card...', 'stream') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($cards[$key]['title']) . '</option>';
	}

	print '</select>';
	print '<span class="streamDashStatus" role="status" aria-live="polite"></span>';

	// the refresh controls sit at the right of the toolbar, as on Cacti's other Card API dashboards
	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="stream_dashboard_refresh">' . __esc('Refresh', 'stream') . '</label>';
	print '<select id="stream_dashboard_refresh" class="ccRefreshInterval streamDashFilter">';

	foreach (stream_dashboard_refresh_intervals() as $seconds => $label) {
		print '<option value="' . $seconds . '"' . ($refresh == $seconds ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print '</select>';
	print '<button type="button" id="stream_dashboard_refresh_now" class="ccTool" aria-label="' . __esc('Refresh all cards', 'stream') . '" title="' . __esc('Refresh all cards', 'stream') . '"><i class="fa fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '</div>';
}

/**
 * Prints the dashboard: the toolbar, the grid of the user's cards and the
 * script that starts the Card API controller.
 *
 * @param int $provider The provider, or 0 for all.
 * @param int $span     The timespan in seconds.
 * @param int $refresh  The auto-refresh interval in seconds.
 *
 * @return void
 */
function stream_dashboard_page(int $provider, int $span, int $refresh): void {
	global $config;

	$ctx    = stream_dashboard_context($provider, $span);
	$cards  = stream_dashboard_cards();
	$layout = stream_dashboard_layout();
	$absent = array_values(array_diff(array_keys($cards), $layout['order']));

	stream_status_styles();

	print get_md5_include_css('plugins/stream/css/stream_dashboard.css');

	stream_dashboard_toolbar($ctx, $refresh, $absent);

	print '<div id="stream_dashboard" class="ccGrid" data-url="' . html_escape($config['url_path'] . 'plugins/stream/stream_dashboard.php') . '" data-provider="' . $ctx['provider'] . '" data-span="' . $ctx['window']['span'] . '" data-refresh="' . $refresh . '">';

	foreach ($layout['order'] as $key) {
		print stream_dashboard_render_card($key, $ctx, !empty($layout['expanded'][$key]));
	}

	print '</div>';
	print '<div id="stream_dashboard_dialog" style="display:none"></div>';

	$catalog = array();

	foreach ($cards as $key => $card) {
		$catalog[$key] = $card['title'];
	}

	print '<script type="text/javascript" ' . plugin_stream_csp_nonce() . ' src="' . html_escape($config['url_path'] . 'plugins/stream/js/stream_dashboard.js?v=' . filemtime(__DIR__ . '/../js/stream_dashboard.js')) . '"></script>';

	// JSON_HEX_* keeps a card title from closing the inline script
	print '<script type="text/javascript" ' . plugin_stream_csp_nonce() . '>streamDashboardInit(' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');</script>';
}
