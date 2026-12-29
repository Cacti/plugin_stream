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

// Package metric holds the metric the gateway sends to Cacti, which is a
// metric of Telegraf's JSON output format: the Stream plugin stores it as it
// stores Telegraf gNMI data, from its OpenConfig gNMI catalogue.
package metric

import "encoding/json"

// Metric is one Telegraf JSON metric: a class (measurement), its tags, its
// fields and the time in Unix seconds.
type Metric struct {
	Name      string                 `json:"name"`
	Tags      map[string]string      `json:"tags"`
	Fields    map[string]interface{} `json:"fields"`
	Timestamp int64                  `json:"timestamp"`
}

// Batch encodes metrics as the body stream.php takes: {"metrics": [...]}.
func Batch(metrics []Metric) ([]byte, error) {
	return json.Marshal(struct {
		Metrics []Metric `json:"metrics"`
	}{metrics})
}
