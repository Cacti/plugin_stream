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

package gateway

import (
	"log/slog"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/config"
)

// A limit that is read but not passed on is silently off.
func TestTheConfiguredLimitsReachTheSenderAndTheCollector(t *testing.T) {
	env := map[string]string{
		"CACTI_URL": "https://cacti.example.com/stream.php", "CACTI_API_KEY": "cacti_stream_abc", "LOCAL_DB_PASSWORD": "x",
		"BATCH_SIZE": "7", "FLUSH_INTERVAL": "8s", "RETRY_INTERVAL": "9s", "CACHE_MAX_BATCHES": "10", "CACHE_MAX_AGE": "11h",
		"CACHE_MAX_BYTES": "12M", "CACHE_MEMORY_MAX_BYTES": "13M", "GNMI_KEEPALIVE_TIME": "14m", "GNMI_KEEPALIVE_TIMEOUT": "15s",
	}

	cfg, err := config.Load(func(name string) string { return env[name] })
	if err != nil {
		t.Fatal(err)
	}

	s := senderOptions(cfg, slog.Default())
	if s.BatchSize != 7 || s.FlushInterval != 8*time.Second || s.RetryInterval != 9*time.Second || s.CacheMaxRows != 10 ||
		s.CacheMaxAge != 11*time.Hour || s.CacheMaxBytes != 12<<20 || s.CacheMemoryMaxBytes != 13<<20 {
		t.Fatalf("sender options %+v", s)
	}

	c := collectorOptions(cfg, nil, slog.Default())
	if c.KeepaliveTime != 14*time.Minute || c.KeepaliveTimeout != 15*time.Second {
		t.Fatalf("collector options %+v", c)
	}
}
