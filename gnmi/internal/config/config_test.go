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

	if cfg.ControlMode != ModeAPI || cfg.LocalDB.Host != "mariadb" || cfg.FlushInterval != 2*time.Second || cfg.BatchSize != 2000 || cfg.CactiDB.Configured() {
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

func TestLoadBoundsTheCachesByBytes(t *testing.T) {
	env := map[string]string{"CACTI_URL": "https://cacti.example.com/stream.php", "CACTI_API_KEY": "cacti_stream_abc", "LOCAL_DB_PASSWORD": "x"}
	get := func(name string) string { return env[name] }

	// A configuration without the settings, as written for an earlier version
	c, err := Load(get)
	if err != nil || c.CacheMaxBytes != 1<<30 || c.CacheMemoryMaxBytes != 64<<20 {
		t.Fatalf("defaults %d and %d, %v", c.CacheMaxBytes, c.CacheMemoryMaxBytes, err)
	}

	env["CACHE_MAX_BYTES"], env["CACHE_MEMORY_MAX_BYTES"] = "0", "8192k"
	if c, err = Load(get); err != nil || c.CacheMaxBytes != 0 || c.CacheMemoryMaxBytes != 8<<20 {
		t.Fatalf("got %d and %d, %v", c.CacheMaxBytes, c.CacheMemoryMaxBytes, err)
	}

	for _, bad := range []string{"-1", "1M", "lots", "M", "9999999999G"} {
		env["CACHE_MAX_BYTES"] = bad
		if _, err = Load(get); err == nil {
			t.Fatalf("%q was accepted", bad)
		}
	}
}

func TestLoadKeepaliveOfDevices(t *testing.T) {
	env := map[string]string{"CACTI_URL": "https://cacti.example.com/stream.php", "CACTI_API_KEY": "cacti_stream_abc", "LOCAL_DB_PASSWORD": "x"}
	get := func(name string) string { return env[name] }

	c, err := Load(get)
	if err != nil || c.GNMIKeepaliveTime != 5*time.Minute || c.GNMIKeepaliveTimeout != 20*time.Second {
		t.Fatalf("defaults %v and %v, %v", c.GNMIKeepaliveTime, c.GNMIKeepaliveTimeout, err)
	}

	env["GNMI_KEEPALIVE_TIME"] = "1s"
	if _, err = Load(get); err == nil {
		t.Fatal("a keepalive time gRPC would not use was accepted")
	}
}
