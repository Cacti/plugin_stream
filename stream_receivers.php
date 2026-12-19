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

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');

$stream_actions = array(
	1 => __('Delete', 'streams'),
	2 => __('Disable', 'streams'),
	3 => __('Enable', 'streams')
);

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		// Saving and the bulk actions change state, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_receivers.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			form_save();
		} else {
			form_actions();
		}

		break;
	case 'edit':
		top_header();

		receiver_edit();

		bottom_footer();
		break;
	default:
		top_header();

		stream_status_styles();

		receivers();

		bottom_footer();
		break;
}

/**
 * Validates and saves a single Stream Receiver (name, poller, provider,
 * enabled flag, and MQTT connection details) from the submitted edit
 * form. Invoked from this file's dispatcher when the request's 'action'
 * is 'save'.
 *
 * @return void Redirects back to the edit form for this receiver.
 */
function form_save() {
	if (isset_request_var('save_component_stream')) {
		$save['id']          = form_input_validate(get_nfilter_request_var('id'), 'id', '^[0-9]+\z', false, 3);
		$save['poller_id']   = form_input_validate(get_nfilter_request_var('poller_id'), 'poller_id', '^[0-9]+\z', false, 3);
		$save['provider_id'] = form_input_validate(get_nfilter_request_var('provider_id'), 'provider_id', '^[0-9]+\z', false, 3);
		$save['name']        = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
		$save['enabled']     = isset_request_var('enabled') ? 'on':'';
		$save['server']      = form_input_validate(get_nfilter_request_var('server'), 'server', '', true, 3);
		$save['port']        = form_input_validate(get_nfilter_request_var('port'), 'port', '^[0-9]+\z', true, 3);
		$save['auth_method'] = form_input_validate(get_nfilter_request_var('auth_method'), 'auth_method', '^(none|token|userpass)\z', false, 3);
		$save['username']    = form_input_validate(get_nfilter_request_var('username'), 'username', '', true, 3);
		$save['tls']         = isset_request_var('tls') ? 'on':'';
		$save['topic']       = form_input_validate(get_nfilter_request_var('topic'), 'topic', '', true, 3);
		$save['store_rates'] = isset_request_var('store_rates') ? 'on':'';
		$save['flush_interval'] = form_input_validate(get_nfilter_request_var('flush_interval'), 'flush_interval', '^[0-9]+\z', true, 3);
		$save['allowed_hosts']    = form_input_validate(trim(get_nfilter_request_var('allowed_hosts')), 'allowed_hosts', '^[A-Za-z0-9.*?_:\[\]!@\/\s,-]{0,1024}\z', true, 3);
		$save['allowed_networks'] = form_input_validate(trim(get_nfilter_request_var('allowed_networks')), 'allowed_networks', '^[0-9A-Fa-f.:\/\s,]{0,1024}\z', true, 3);

		foreach (stream_list_split($save['allowed_networks']) as $network) {
			if (!stream_network_valid($network)) {
				raise_message('stream_allowed_networks', stream_message_text(__('%s is not an address or a network in CIDR notation.', $network, 'stream')), MESSAGE_LEVEL_ERROR);
				$_SESSION['sess_error_fields']['allowed_networks'] = 'allowed_networks';

				break;
			}
		}

		// The page never holds the stored password or token, so a blank field keeps them
		$stored = $save['id'] > 0 ? db_fetch_row_prepared('SELECT password, token
			FROM stream_receivers
			WHERE id = ?',
			array($save['id'])) : array();

		$save['password'] = stream_form_secret('password', (string) ($stored['password'] ?? ''));

		if (empty($save['flush_interval'])) {
			$save['flush_interval'] = 60;
		}

		$provider = db_fetch_row_prepared('SELECT provider, method
			FROM stream_providers
			WHERE id = ?',
			array($save['provider_id']));

		$method = $provider['method'] ?? '';

		// An HTTP/HTTPS API Key is a bearer token; MQTT brokers may issue any printable token, up to 1024 characters
		$stored_token = (string) ($stored['token'] ?? '');
		$token        = stream_form_secret('token', $stored_token);

		if (strlen($token) > 1024) {
			raise_message('stream_token_length', __('The API Key may be at most 1024 characters long.', 'stream'), MESSAGE_LEVEL_ERROR);
			$_SESSION['sess_error_fields']['token'] = 'token';
		}

		// A kept hash is not what was typed, so only a newly entered key is checked against the pattern
		$save['token'] = $token !== $stored_token ? form_input_validate($token, 'token', stream_receiver_token_pattern($method), true, 3) : $token;

		// A key entered or cleared here replaces the Data Streams > API Keys key the receiver had
		if ($token !== $stored_token) {
			$save['api_key_id'] = 0;
		}

		// Only an HTTP/HTTPS receiver checking an API Key takes a managed key, so refreshing or deleting it must not touch any other
		if ($method != 'http' || ($save['auth_method'] ?? '') != 'token') {
			$save['api_key_id'] = 0;
		}

		// form_input_validate() keeps what was typed in the session to refill the form, which a secret field never does
		unset($_SESSION[defined('SESS_FIELD_VALUES') ? SESS_FIELD_VALUES : 'sess_field_values']['token']);

		if ($method == 'http') {
			// HTTP/HTTPS senders' secrets are only checked, so only their hashes are kept
			foreach (array('token' => $stored_token, 'password' => (string) ($stored['password'] ?? '')) as $field => $kept) {
				if ($save[$field] === $kept) {
					$save[$field] = stream_secret_hash($kept);
				} elseif ($save[$field] !== '') {
					// A newly typed secret is always hashed, even one that looks like a stored hash
					$save[$field] = 'sha256:' . hash('sha256', $save[$field]);
				}
			}
		} else {
			// A broker needs the secret itself, which a hash kept from an HTTP/HTTPS receiver cannot give back
			$needed = array('userpass' => 'password', 'token' => 'token');

			foreach (array('token' => __('API Key', 'stream'), 'password' => __('Password', 'stream')) as $field => $label) {
				if (!stream_secret_is_hashed($save[$field])) {
					continue;
				}

				if (($needed[$save['auth_method']] ?? '') === $field) {
					raise_message('stream_secret_' . $field, __('Enter the %s again: only a hash of the one used over HTTP/HTTPS is kept, and a broker needs the %s itself.', $label, $label, 'stream'), MESSAGE_LEVEL_ERROR);
					$_SESSION['sess_error_fields'][$field] = $field;
				} else {
					// A hash the selected Authentication Method does not use can never be sent to a broker
					$save[$field] = '';
				}
			}

			// Broker credentials cross the network in clear text without TLS
			if ($save['tls'] != 'on' && $save['auth_method'] != 'none' && !stream_server_is_local((string) $save['server'])) {
				raise_message('stream_tls_off', stream_message_text(__('This receiver sends its credentials to %s in clear text.  Check Use TLS unless the network to the broker is trusted.', $save['server'], 'stream')), MESSAGE_LEVEL_WARN);
			}
		}

		// Each transport supports only some of the Authentication Methods
		if (!is_error_message() && !in_array($save['auth_method'], stream_receiver_auth_methods($method), true)) {
			raise_message('stream_auth_method', __('A %s receiver cannot use the %s Authentication Method.', strtoupper($method), stream_receiver_auth_labels()[$save['auth_method']], 'stream'), MESSAGE_LEVEL_ERROR);
			$_SESSION['sess_error_fields']['auth_method'] = 'auth_method';
		}

		// A receiver without its API Key or credentials would take data from no one, so it is saved disabled
		if ($save['enabled'] == 'on') {
			$problem = stream_receiver_auth_problem($save + array('method' => $method));

			if ($problem !== '') {
				$save['enabled'] = '';

				raise_message('stream_receiver_auth', __('The Stream Receiver was saved disabled.  %s', $problem, 'stream'), MESSAGE_LEVEL_ERROR);
			}
		}

		if (!is_error_message()) {
			$id = sql_save($save, 'stream_receivers');

			if ($id) {
				// HTTP/HTTPS requests see the new Authentication Method now rather than when their cached receiver expires
				if (cacti_sizeof($provider)) {
					stream_cache_delete('receiver', $provider['provider'] . '|' . $save['poller_id']);
				}

				stream_cache_delete('receiver_policy', (string) $id);

				raise_message(1);
			} else {
				raise_message(2);
			}
		}

		header('Location: stream_receivers.php?header=false&action=edit&id=' . (int) (empty($id) ? get_nfilter_request_var('id') : $id));
	}
}

/**
 * Handles the bulk-actions form for the Stream Receivers list (delete/
 * disable/enable). On first display, renders the confirmation dialog
 * listing the selected receivers; once confirmed, applies the chosen
 * action to each selected row. Invoked from this file's dispatcher when
 * the request's 'action' is 'actions'.
 *
 * @return void Either redirects back to this page after applying the
 *              action, or prints the confirmation dialog and returns
 *              nothing.
 *
 * @global array $stream_actions Map of bulk-action ids to their display
 *                               labels, used for the confirmation dialog
 *                               title.
 */
function form_actions() {
	global $stream_actions;

	/* ================= input validation ================= */
	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([a-zA-Z0-9_]+)$/')));
	/* ==================================================== */

	/* if we are to save this form, instead of display it */
	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == '1') { /* delete */
				db_execute('DELETE FROM stream_receivers WHERE ' . array_to_sql_or($selected_items, 'id'));
			} elseif (get_nfilter_request_var('drp_action') == '2') { /* disable */
				db_execute('UPDATE stream_receivers SET enabled = "" WHERE ' . array_to_sql_or($selected_items, 'id'));
			} elseif (get_nfilter_request_var('drp_action') == '3') { /* enable */
				// Only receivers with their token or credentials may be enabled
				$receivers = db_fetch_assoc('SELECT sr.*, sp.method
					FROM stream_receivers AS sr
					INNER JOIN stream_providers AS sp
					ON sp.id = sr.provider_id
					WHERE ' . array_to_sql_or($selected_items, 'sr.id')) ?: [];

				$refused = array();

				foreach ($receivers as $receiver) {
					if (stream_receiver_auth_problem($receiver) === '') {
						db_execute_prepared('UPDATE stream_receivers
							SET enabled = "on"
							WHERE id = ?',
							array($receiver['id']));
					} else {
						$refused[] = $receiver['name'];
					}
				}

				if (cacti_sizeof($refused)) {
					raise_message('stream_receiver_auth', stream_message_text(__('These Stream Receivers stay disabled until their Authentication Method has the API Key or credentials it needs: %s', implode(', ', $refused), 'stream')), MESSAGE_LEVEL_ERROR);
				}
			}

			// A disabled or deleted receiver must stop accepting data now, not when its cached copy expires
			stream_receiver_cache_forget($selected_items);
		}

		header('Location: stream_receivers.php?header=false');
		exit;
	}

	/* setup some variables */
	$receiver_list  = '';
	$receiver_array = array();
	$i = 0;

	/* loop through each of the graphs selected on the previous page and get more info about them */
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			$name = db_fetch_cell_prepared('SELECT name
				FROM stream_receivers
				WHERE id = ?',
				array($matches[1]));

			$receiver_list   .= '<li>' . html_escape($name) . '</li>';
			$receiver_array[] = $matches[1];

			$i++;
		}
	}

	top_header();

	form_start('stream_receivers.php');

	html_start_box($stream_actions[get_nfilter_request_var('drp_action')], '60%', '', '3', 'center', '');

	if (isset($receiver_array) && cacti_sizeof($receiver_array)) {
		if (get_nfilter_request_var('drp_action') == '1') { /* delete */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to delete the following Stream Receiver.', 'Click \'Continue\' to delete all following Stream Receivers.', cacti_sizeof($receiver_array)) . "</p>
					<div class='itemlist'><ul>$receiver_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Delete Stream Receiver', 'Delete Stream Receiver', cacti_sizeof($receiver_array)) . "'>";
		} elseif (get_nfilter_request_var('drp_action') == '2') { /* disable */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Disable the following Stream Receiver.', 'Click \'Continue\' to Disable all following Stream Receivers.', cacti_sizeof($receiver_array)) . "</p>
					<div class='itemlist'><ul>$receiver_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Disable Stream Receiver', 'Disable Stream Receiver', cacti_sizeof($receiver_array)) . "'>";
		} elseif (get_nfilter_request_var('drp_action') == '3') { /* enable */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Enable the following Stream Receiver.', 'Click \'Continue\' to Enable all following Stream Receivers.', cacti_sizeof($receiver_array)) . "</p>
					<div class='itemlist'><ul>$receiver_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Enable Stream Receiver', 'Enable Stream Receivers', cacti_sizeof($receiver_array)) . "'>";
		}
	} else {
		raise_message(40);
		header('Location: stream_receivers.php?header=false');
		exit;
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($receiver_array) ? serialize($receiver_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Renders the add/edit form for a single Stream Receiver, pre-populating
 * its fields (including read-only observed-activity stats) when editing
 * an existing receiver, and wiring up the client-side JavaScript that
 * shows/hides the MQTT connection fields based on whether the selected
 * provider uses the 'mqtt' method. Invoked from this file's dispatcher
 * when the request's 'action' is 'edit'.
 *
 * @return void Outputs the edit form HTML and JavaScript directly.
 *
 * @global array $fields_receiver_edit The edit form's field definitions,
 *                                     populated here with the receiver's
 *                                     current values.
 */
function receiver_edit() {
	global $fields_receiver_edit;

	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	$fields_receiver_edit = array(
		'name' => array(
			'method'        => 'textbox',
			'friendly_name' => __('Receiver Name', 'stream'),
			'description'   => __('The Name for this Provider.', 'stream'),
			'value'         => '|arg1:name|',
			'max_length'    => '100',
			'size'          => '60',
			'default'       => __('New Stream Provider', 'stream')
		),
		'poller_id' => array(
			'method'        => 'drop_sql',
			'friendly_name' => __('Poller Name', 'stream'),
			'description'   => __('The Cacti Poller that will run the Stream Receiver service.', 'stream'),
			'sql'           => 'SELECT id, name FROM poller ORDER BY name',
			'value'         => '|arg1:poller_id|',
		),
		'provider_id' => array(
			'method'        => 'drop_sql',
			'friendly_name' => __('Provider Name', 'stream'),
			'description'   => __('The Stream Provider sending data to Cacti', 'stream'),
			'sql'           => 'SELECT id, name FROM stream_providers ORDER BY name',
			'value'         => '|arg1:provider_id|',
		),
		'enabled' => array(
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled', 'stream'),
			'description'   => __('If you temporarily want to Disable all Streams feeding from this provider, un-check this checkbox.', 'stream'),
			'value'         => '|arg1:enabled|',
			'default'       => ''
		),
		'server' => array(
			'method'        => 'textbox',
			'friendly_name' => __('Server Name', 'stream'),
			'description'   => __('The server hostname to connect to.  For a UDP receiver, the local address to listen on; 0.0.0.0 listens on every IPv4 address and :: on every address.', 'stream'),
			'value'         => '|arg1:server|',
			'max_length'    => '100',
			'size'          => '60',
		),
		'port' => array(
			'method'        => 'textbox',
			'friendly_name' => __('Port Number', 'stream'),
			'description'   => __('The server port to connect to.  For a UDP receiver, the port to listen on; statsd uses 8125.', 'stream'),
			'value'         => '|arg1:port|',
			'max_length'    => '5',
			'size'          => '5',
		),
		'auth_method' => array(
			'method'        => 'drop_array',
			'friendly_name' => __('Authentication Method', 'stream'),
			'description'   => __('How the receiver authenticates.  HTTP/HTTPS: API Key (an \'Authorization: Bearer <key>\' header), User Name and Password (HTTP Basic), or None, which accepts data from anyone who can reach Cacti.  MQTT: User Name and Password, API Key for brokers that take a token (sent as the password with a User Name, or as the user name without one), or None for an anonymous broker.  AMQP: User Name and Password.  UDP: None.  The Data Streams README lists how common brokers take tokens.', 'stream'),
			'value'         => '|arg1:auth_method|',
			'array'         => stream_receiver_auth_labels(),
			'default'       => 'token',
		),
		'username' => array(
			'method'        => 'textbox',
			'friendly_name' => __('User Name', 'stream'),
			'description'   => __('The user name that HTTP/HTTPS senders present, or that the receiver logs in to its broker with.  For an MQTT API Key it is optional: with it, the API Key is sent as the password (EMQX JWT, Mosquitto JWT plugins); without it, the API Key is sent as the user name (flespi).  See the Data Streams README.', 'stream'),
			'value'         => '|arg1:username|',
			'max_length'    => '64',
			'size'          => '20',
		),
		'password' => array(
			'method'        => 'custom',
			'friendly_name' => __('Password', 'stream'),
			'description'   => __('The password that goes with the User Name; it may not be guest when the User Name is guest.  The stored password is never shown: leave the field blank to keep it, or Clear it.', 'stream'),
			'value'         => '',
		),
		'token' => array(
			'method'        => 'custom',
			'friendly_name' => __('API Key', 'stream'),
			'description'   => __('For HTTP/HTTPS, the key senders present in an \'Authorization: Bearer <key>\' header: letters, digits and ._~+/=- characters.  Data Streams > API Keys generates one, shows it once and gives it to the Receivers you choose.  For MQTT, the token or API key the broker issued, such as a JWT, up to 1024 characters; check Use TLS so it is not sent in clear text.  The stored key is never shown: leave the field blank to keep it, or Clear it.  See the Data Streams README for each broker.', 'stream'),
			'value'         => '',
		),
		'tls' => array(
			'method'        => 'checkbox',
			'friendly_name' => __('Use TLS', 'stream'),
			'description'   => __('Connect to the MQTT or AMQP broker over TLS and verify its certificate against the system\'s trusted authorities, so the credentials and data are not sent in clear text.  Brokers usually take TLS on port 8883 (MQTT) or 5671 (AMQP).', 'stream'),
			'value'         => '|arg1:tls|',
			'default'       => '',
		),
		'allowed_hosts' => array(
			'method'        => 'textarea',
			'friendly_name' => __('Allowed Devices', 'stream'),
			'description'   => __('The Device names this receiver accepts data for, separated by commas or spaces.  Wildcards * and ? match any text or character, for example web*.example.com.  Anyone holding the receiver\'s API Key or broker login can otherwise report as any Device, including existing ones.  Leave blank to accept every name.', 'stream'),
			'value'         => '|arg1:allowed_hosts|',
			'textarea_rows' => '3',
			'textarea_cols' => '60',
			'max_length'    => '1024',
		),
		'allowed_networks' => array(
			'method'        => 'textarea',
			'friendly_name' => __('Allowed Networks', 'stream'),
			'description'   => __('The addresses and networks in CIDR notation that may send to this receiver, separated by commas or spaces, for example 10.1.0.0/16, 2001:db8::/32.  HTTP/HTTPS and UDP only: over MQTT and AMQP the sender is the broker.  Leave blank to accept every address.', 'stream'),
			'value'         => '|arg1:allowed_networks|',
			'textarea_rows' => '3',
			'textarea_cols' => '60',
			'max_length'    => '1024',
		),
		'topic' => array(
			'method'        => 'textbox',
			'friendly_name' => __('Connection Topic', 'stream'),
			'description'   => __('For MQTT, the topic; the receiver subscribes to <topic>/#.  For AMQP, the exchange; the receiver binds its queue to it with #.', 'stream'),
			'value'         => '|arg1:topic|',
			'max_length'    => '30',
			'size'          => '20',
		),
		'store_rates' => array(
			'method'        => 'checkbox',
			'friendly_name' => __('collectd Sends Rates', 'stream'),
			'description'   => __('Check when collectd\'s StoreRates option is true for this receiver, so counters arrive as per second rates.  collectd\'s default is false for write_http and AMQP, and true for MQTT.', 'stream'),
			'value'         => '|arg1:store_rates|',
			'default'       => '',
		),
		'flush_interval' => array(
			'method'        => 'drop_array',
			'friendly_name' => __('Flush Interval', 'stream'),
			'description'   => __('How often statsd values are aggregated and stored, like the statsd daemon\'s flushInterval.  Match it to the Data Source Profile, 1 minute for the Stream Device Templates.  HTTP/HTTPS receivers flush every polling cycle instead.', 'stream'),
			'value'         => '|arg1:flush_interval|',
			'array'         => array(
				10  => __('%d Seconds', 10, 'stream'),
				30  => __('%d Seconds', 30, 'stream'),
				60  => __('%d Minute', 1, 'stream'),
				300 => __('%d Minutes', 5, 'stream'),
			),
			'default'       => 60,
		),
		'classes' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Classes Observed', 'stream'),
			'description'   => __('The number of Observed Classes from this Stream Provider.', 'stream'),
			'value'         => '|arg1:classes|',
		),
		'metrics' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Metrics Observed', 'stream'),
			'description'   => __('The number of Observed Metrics from this Stream Provider.', 'stream'),
			'value'         => '|arg1:metrics|',
		),
		'devices' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Devices Observed', 'stream'),
			'description'   => __('The number of Devices currently coming into this Stream Provider.', 'stream'),
			'value'         => '|arg1:devices|',
		),
		'data_sources' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Data Sources Created', 'stream'),
			'description'   => __('The number of Data Sources mapped to this Stream Provider.', 'stream'),
			'value'         => '|arg1:data_sources|',
		),
		'last_observed' => array(
			'method'        => 'other',
			'friendly_name' => __('Last Observed Active', 'stream'),
			'description'   => __('The last time that data was received by this Stream provider.', 'stream'),
			'value'         => '|arg1:last_observed|',
		),
		'id' => array(
			'method' => 'hidden_zero',
			'value'  => '|arg1:id|'
		),
		'save_component_stream' => array(
			'method' => 'hidden',
			'value'  => '1'
		)
	);

	if (!isempty_request_var('id')) {
		$receiver = db_fetch_row_prepared('SELECT *
			FROM stream_receivers
			WHERE id = ?',
			array(get_request_var('id')));

		$header_label = __('Stream Receiver [edit: %s]', html_escape($receiver['name']), 'stream');
	} else {
		$header_label = __('Stream Receiver [new]', 'stream');
	}

	if (isset($receiver) && cacti_sizeof($receiver)) {
		$method = db_fetch_cell_prepared('SELECT method
			FROM stream_providers
			WHERE id = ?',
			array($receiver['provider_id']));

		// Receivers saved before the Authentication Method existed show the one they use
		$receiver['auth_method'] = stream_receiver_auth_method($receiver + array('method' => $method));
	} else {
		// Only a new receiver starts with TLS; a checkbox default would also tick it on existing plain text receivers
		$fields_receiver_edit['tls']['value'] = 'on';
	}

	$fields_receiver_edit['password']['value'] = stream_secret_field_html('password', (string) ($receiver['password'] ?? '') !== '', 64, 20);
	$fields_receiver_edit['token']['value']    = stream_secret_field_html('token', (string) ($receiver['token'] ?? '') !== '', 1024, 60);

	if (!empty($receiver['api_key_id'])) {
		$key_name = db_fetch_cell_prepared('SELECT name FROM stream_api_keys WHERE id = ?', array($receiver['api_key_id']));

		$fields_receiver_edit['token']['description'] .= '  ' . __('This Receiver takes the API Key \'%s\' from Data Streams > API Keys; entering or clearing a key here replaces it.', html_escape((string) $key_name), 'stream');
	}

	form_start('stream_receivers.php', 'receiver');

	html_start_box($header_label, '100%', true, '3', 'center', '');

	draw_edit_form(
		array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields_receiver_edit, (isset($receiver) ? $receiver : array()))
		)
	);

	html_end_box(true, true);

	form_save_button('stream_receivers.php', 'return');

	$methods = json_encode(array_rekey(
		db_fetch_assoc('SELECT id, method
			FROM stream_providers'),
		'id', 'method'
	));

	$statsd = json_encode(array_rekey(
		db_fetch_assoc('SELECT id
			FROM stream_providers
			WHERE provider = "statsd"'),
		'id', 'id'
	));

	$collectd = json_encode(array_rekey(
		db_fetch_assoc('SELECT id
			FROM stream_providers
			WHERE provider = "collectd"'),
		'id', 'id'
	));

	$auth_methods = json_encode(array(
		'http' => stream_receiver_auth_methods('http'),
		'mqtt' => stream_receiver_auth_methods('mqtt'),
		'amqp' => stream_receiver_auth_methods('amqp'),
		'udp'  => stream_receiver_auth_methods('udp'),
	));

	?>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
	var methods     = <?php print $methods;?>;
	var statsd      = <?php print $statsd;?>;
	var collectd    = <?php print $collectd;?>;
	var authMethods = <?php print $auth_methods;?>;

	$(function() {
		$('#provider_id, #poller_id').change(function() {
			updateProvider();
		});

		$('#auth_method').change(function() {
			updateAuthMethod();
		});

		updateProvider();
	});

	// Offer only the Authentication Methods the transport supports, then show the credentials it uses
	function updateAuthMethod() {
		var method  = methods[$('#provider_id').val()];
		var allowed = authMethods[method] || ['none'];

		$('#auth_method option').each(function() {
			$(this).prop('disabled', allowed.indexOf($(this).val()) < 0);
		});

		if (allowed.indexOf($('#auth_method').val()) < 0) {
			$('#auth_method').val(allowed[0]);
		}

		if ($('#auth_method').selectmenu('instance')) {
			$('#auth_method').selectmenu('refresh');
		}

		var auth = $('#auth_method').val();

		$('#row_auth_method').toggle(allowed.length > 1);
		// An MQTT API Key goes with an optional User Name
		$('#row_username').toggle(auth == 'userpass' || (auth == 'token' && method == 'mqtt'));
		$('#row_password').toggle(auth == 'userpass');
		$('#row_token').toggle(auth == 'token');
	}

	function updateProvider() {
		var value  = $('#provider_id').val();
		var method = methods[value];

		$('#row_store_rates').toggle(collectd[value] !== undefined);
		$('#row_flush_interval').toggle(statsd[value] !== undefined && method != 'http');

		$('#row_server').toggle(method == 'mqtt' || method == 'udp' || method == 'amqp');
		$('#row_port').toggle(method == 'mqtt' || method == 'udp' || method == 'amqp');
		$('#row_tls').toggle(method == 'mqtt' || method == 'amqp');
		$('#row_topic').toggle(method == 'mqtt' || method == 'amqp');

		updateAuthMethod();

		if ($('poller_id').val() == 1) {
			$('#provider_id option[value=1]').prop('disabled', true);
		} else {
			$('#row_provider_id').show();
		}

		if ($('#provider_id').selectmenu('instance')) {
			$('#provider_id').selectmenu('refresh');
		}
	}
	</script>
	<?php
}

/**
 * Renders the main Stream Receivers list page: draws the search filter
 * toolbar, queries stream_receivers (joined with usage counts) with the
 * current filter/sort/pagination settings, and prints the paginated
 * results table, disabling the row checkbox for receivers that aren't
 * safely deletable. Invoked from this file's dispatcher for the default
 * (no 'action') request.
 *
 * @return void Outputs the list page HTML directly.
 *
 * @global array $stream_actions Map of bulk-action ids to their display
 *                               labels, used to populate the actions
 *                               dropdown.
 * @global array $item_rows      Rows-per-page options offered by Cacti
 *                               core, used to populate the 'rows' select
 *                               list.
 */
function receivers() {
	global $config, $stream_actions, $item_rows;

	/* ================= input validation and session storage ================= */
	$filters = array(
		'rows' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'page' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '1'
		),
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'name',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		),
		'inuse' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(true|false)$/')),
			'pageset' => true,
			'default' => 'true'
		)
	);

	// Opening the page checks In Use again; paging, sorting and filtering keep the choice
	if (!stream_list_request_has(array('inuse', 'page', 'sort_column', 'filter', 'rows', 'clear'))) {
		set_request_var('inuse', 'true');
	}

	validate_store_request_vars($filters, 'sess_streamr');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	html_start_box(__('Stream Receivers', 'stream'), '100%', '', '3', 'center', 'stream_receivers.php?action=edit');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream' action='stream_receivers.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'stream');?>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' name='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<?php print __('Receivers', 'stream');?>
					</td>
					<td>
						<select id='rows' name='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>':'>') . __('Default', 'stream');?></option>
							<?php
							if (cacti_sizeof($item_rows) > 0) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'"; if (get_request_var('rows') == $key) { print ' selected'; } print '>' . html_escape($value) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<span>
							<input type='checkbox' id='inuse' <?php print (get_request_var('inuse') == 'true' ? 'checked':'');?>>
							<label for='inuse' title='<?php print __esc('Only show Receivers that are enabled, or that senders reported to in the last week.', 'stream');?>'><?php print __('In Use', 'stream');?></label>
						</span>
					</td>
					<td>
						<span>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go');?>' title='<?php print __esc('Set/Refresh Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>' title='<?php print __esc('Clear Filters');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>

			function applyFilter() {
				strURL  = 'stream_receivers.php?header=false';
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&rows='+$('#rows').val();
				strURL += '&inuse='+$('#inuse').is(':checked');

				loadIt(strURL);
			}

			function clearFilter() {
				strURL = 'stream_receivers.php?clear=1&header=false';

				loadIt(strURL);
			}

			function loadIt(url) {
				if (typeof loadUrl == 'function') {
					loadUrl({ url: url });
				} else {
					loadPageNoHeader(url);
				}
			}

			$(function() {
				$('#rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#inuse').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#form_stream').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});

			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	/* form the 'where' clause for our main sql query */
	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where    = 'WHERE sr.name LIKE ?';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	// In use: enabled, or with senders that reported in the last week (the Stream poller prunes older ones)
	if (get_request_var('inuse') == 'true') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . '(sr.enabled = "on" OR EXISTS (SELECT 1 FROM stream_hosts AS sh WHERE sh.receiver_id = sr.id))';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(sr.id)
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sr.provider_id = sp.id
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$receivers = db_fetch_assoc_prepared("SELECT sr.*, sp.system, sp.method, sp.provider, sp.enabled AS provider_enabled
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sr.provider_id = sp.id
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	// Only the first enabled HTTP/HTTPS receiver of a provider on a Data Collector takes its streams
	$primary = array_flip(array_column(db_fetch_assoc('SELECT MIN(sr.id) AS id
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sp.id = sr.provider_id
		WHERE sp.method = "http"
		AND sp.enabled = "on"
		AND sr.enabled = "on"
		GROUP BY sp.provider, sr.poller_id') ?: [], 'id'));

	$processes = array();

	// Receivers on remote Data Collectors register on the main server too, under their own receiver id
	if (db_table_exists('processes')) {
		foreach (db_fetch_assoc('SELECT taskname, pid, started, TIMESTAMPDIFF(SECOND, last_update, NOW()) AS age
			FROM processes
			WHERE tasktype = "stream"') ?: [] as $p) {
			$processes[$p['taskname']] = $p;
		}
	}

	$display_text = array(
		'name' => array(
			'display' => __('Receiver Name', 'stream'),
			'align' => 'left',
			'sort' => 'ASC',
			'tip' => __('The name of this Stream Receiver.', 'stream')
		),
		'nosort' => array(
			'display' => __('Deletable', 'stream'),
			'align' => 'right',
			'tip'  => __('Providers that are in use cannot be deleted.  In use is defined as being referenced by a Graph or a Graph Template.', 'stream')
		),
		'enabled' => array('display' => __('Enabled', 'stream'),
			'align' => 'right',
			'sort'  => 'DESC',
			'tip'   => __('Is this Stream Receiver Enabled?', 'stream')
		),
		'nosort_status' => array(
			'display' => __('Status', 'stream'),
			'align' => 'center',
			'tip'   => __('Whether the Receiver takes data now.  An HTTP/HTTPS Receiver is up while the web server is.  An MQTT, AMQP or UDP Receiver is a service process, which is Running while it reports once a minute.  Hover for details.', 'stream')
		),
		'system' => array(
			'display' => __('Built-in', 'stream'),
			'align' => 'right',
			'tip'  => __('If a Receiver is Built-in, it can not be deleted.  It can be edited, but not deleted.', 'stream')
		),
		'devices' => array('display' => __('Devices', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Graphs using this Provider.', 'stream')
		),
		'classes' => array('display' => __('Classes', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Classes being received by this Receiver.', 'stream')
		),
		'metrics' => array('display' => __('Metrics', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Metrics being received by this Receiver.', 'stream')
		),
		'graphs' => array('display' => __('Graphs Using', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Graphs using this Provider.', 'stream')
		),
		'data_sources' => array('display' => __('Mapped Metrics', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Class Metrics Mapped to a Cacti Data Source.', 'stream')
		),
		'templates' => array('display' => __('Graph Templates', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Graphs Templates using this Receiver.', 'stream')
		),
		'last_observed' => array('display' => __('Last Observed', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Graphs Templates using this Receiver.', 'stream')
		)
	);

	$colspan = cacti_sizeof($display_text) + 1;

	$nav = html_nav_bar('stream_receivers.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $colspan, __('Stream Receivers', 'stream'), 'page', 'main');

	$alerts = cacti_sizeof($receivers) ? stream_receiver_health_alerts($receivers, $primary, $processes) : array();

	if (cacti_sizeof($alerts)) {
		print "<div class='cactiTable'><div class='cactiTableTitle'><span>" . __esc('Stream Feed Stopped — Graphs Will Not Update Until Resolved', 'stream') . "</span></div><div class='formRow'><ul class='itemlist'>";
		foreach ($alerts as $alert) {
			print '<li>' . html_escape($alert) . '</li>';
		}
		print '</ul></div></div>';
	}

	form_start('stream_receivers.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($receivers)) {
		foreach ($receivers as $r) {
			if (!is_deletable_receiver($r)) {
				$disabled = false;
			} else {
				$disabled = true;
			}

			if ($r['last_observed'] == '0000-00-00 00:00:00' || $r['last_observed'] == null) {
				$r['last_observed'] = __('Never', 'stream');
			}

			form_alternate_row('line' . $r['id'], false, $disabled);
			form_selectable_cell(filter_value($r['name'], get_request_var('filter'), 'stream_receivers.php?action=edit&id=' . $r['id']), $r['id']);
			form_selectable_cell($disabled ? __('No', 'stream'):__('Yes', 'stream'), $r['id'], '', 'right');

			// An enabled receiver without its token or credentials accepts nothing until they are set
			$problem = $r['enabled'] == 'on' ? stream_receiver_auth_problem($r) : '';

			if ($problem !== '') {
				form_selectable_ecell(__('Yes, Blocked', 'stream'), $r['id'], '', 'right deviceDown', $problem);
			} else {
				form_selectable_cell($r['enabled'] == 'on' ? __('Yes', 'stream'):__('No', 'stream'), $r['id'], '', 'right');
			}

			list($status, $status_class, $status_title) = stream_receiver_status($r, $primary, $processes);
			form_selectable_cell(stream_status_pill($status, $status_class, $status_title), $r['id'], '', 'center');
			form_selectable_cell(is_system_receiver($r) ? __('Yes', 'stream'):__('No', 'stream'), $r['id'], '', 'right');
			form_selectable_cell(number_format_i18n($r['devices'], '-1'), $r['id'], '', 'right');
			form_selectable_cell(number_format_i18n($r['classes'], '-1'), $r['id'], '', 'right');
			form_selectable_cell(number_format_i18n($r['metrics'], '-1'), $r['id'], '', 'right');
			form_selectable_cell(number_format_i18n($r['graphs'], '-1'), $r['id'], '', 'right');
			form_selectable_cell(number_format_i18n($r['data_sources'], '-1'), $r['id'], '', 'right');
			form_selectable_cell(number_format_i18n($r['templates'], '-1'), $r['id'], '', 'right');
			form_selectable_cell($r['last_observed'], $r['id'], '', 'right');
			form_checkbox_cell($r['name'], $r['id'], $disabled);
			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($display_text)+1) . "'><em>" . __('No Stream Receivers', 'stream') . "</em></td></tr>";
	}

	html_end_box(false);

	if (cacti_sizeof($receivers)) {
		print $nav;
	}

	/* draw the dropdown containing a list of available actions for this form */
	draw_actions_dropdown($stream_actions);

	form_end();
}

/**
 * Determines whether a Stream Receiver is safe to delete: not a built-in
 * system receiver, and has no associated graphs, templates, or devices.
 * Called from receivers() to decide whether to disable a row's bulk-
 * action checkbox.
 *
 * @param array $r The stream_receivers row (with graphs/templates/
 *                 devices/system usage counts) to check.
 *
 * @return bool True when the receiver is safe to delete.
 */
function is_deletable_receiver($r) {
	if (is_system_receiver($r)) {
		return false;
	} elseif ($r['graphs'] == 0 && $r['templates'] == 0 && $r['devices'] == 0) {
		return true;
	} else {
		return false;
	}
}

/**
 * Determines whether a Stream Receiver should be treated as a protected,
 * built-in system receiver (one of the first two receivers, or any
 * receiver that already has graphs/templates/is flagged 'system').
 * Called from is_deletable_receiver() to guard against deleting a core
 * receiver.
 *
 * @param array $r The stream_receivers row (with graphs/templates/system
 *                 flag and id) to check.
 *
 * @return bool True when the receiver should be treated as a protected
 *              system receiver.
 */
function is_system_receiver($r) {
	if ($r['graphs'] == 0 && $r['templates'] == 0 && $r['system'] == 0 && $r['id'] > 4) {
		return false;
	}

	return true;
}

