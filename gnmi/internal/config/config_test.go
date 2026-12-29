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

package config

import (
	"strings"
	"testing"
	"time"
)

func env(values map[string]string) func(string) string {
	return func(name string) string { return values[name] }
}

func TestLoadAppliesDefaultsAndValidates(t *testing.T) {
	cfg, err := Load(env(map[string]string{
		"CACTI_URL":         "https://cacti.example.com/cacti/plugins/stream/stream.php",
		"CACTI_API_KEY":     "cacti_stream_1234abcd_secret",
		"LOCAL_DB_PASSWORD": "pw",
		"FLUSH_INTERVAL":    "2s",
	}))
	if err != nil {
		t.Fatal(err)
	}

	if cfg.ControlMode != ModeAuto || cfg.LocalDB.Host != "mariadb" || cfg.FlushInterval != 2*time.Second || cfg.BatchSize != 2000 || cfg.CactiDB.Configured() {
		t.Fatalf("unexpected configuration %+v", cfg)
	}

	if dsn := cfg.LocalDB.DSN(); !strings.Contains(dsn, "parseTime=true") || !strings.Contains(dsn, "@tcp(mariadb:3306)/gnmi_gateway") {
		t.Fatalf("unexpected DSN %s", dsn)
	}

	_, err = Load(env(map[string]string{
		"CACTI_URL":      "cacti.example.com",
		"CACTI_API_KEY":  "cacti_stream_xxxxxxxx_replace_me",
		"CONTROL_MODE":   "database",
		"BATCH_SIZE":     "many",
		"FLUSH_INTERVAL": "soon",
	}))
	if err == nil {
		t.Fatal("an incomplete configuration loaded")
	}

	for _, want := range []string{"CACTI_URL", "CACTI_API_KEY", "CACTI_DB_HOST", "BATCH_SIZE", "FLUSH_INTERVAL", "LOCAL_DB_PASSWORD"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("the error does not mention %s: %v", want, err)
		}
	}
}
