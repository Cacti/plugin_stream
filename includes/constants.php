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
 * Core constants the plugin relies on.  Cacti releases that carry Stream
 * support define them; on a release without it they are defined here with
 * the same values, so the plugin's queries simply find no Stream data
 * sources instead of stopping on an undefined constant, which makes Cacti
 * disable the plugin.
 */
if (!defined('AVAIL_STREAM')) {
	define('AVAIL_STREAM', 7);
}

if (!defined('DATA_INPUT_TYPE_STREAM')) {
	define('DATA_INPUT_TYPE_STREAM', 7);
}

if (!defined('DATA_INPUT_TYPE_STREAM_QUERY')) {
	define('DATA_INPUT_TYPE_STREAM_QUERY', 8);
}
