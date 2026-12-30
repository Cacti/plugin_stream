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

// Package config reads the gateway's settings from the environment, which
// Docker Compose fills from the .env file.
package config

import (
	"errors"
	"fmt"
	"math"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/go-sql-driver/mysql"

	"github.com/Cacti/plugin_stream/gnmi/internal/text"
)

// Control modes.
const (
	ModeAuto     = "auto"
	ModeAPI      = "api"
	ModeDatabase = "database"
)

// minCacheBytes is the size of the largest batch.
const minCacheBytes = 4 << 20

// DB is a MariaDB connection.
type DB struct {
	Host     string
	Port     int
	Name     string
	User     string
	Password string
	// TLS is false, true, skip-verify or preferred, as the MySQL driver takes it.
	TLS string
}

// Configured tells whether a host was given.
func (d DB) Configured() bool {
	return d.Host != ""
}

// DSN builds the driver's connection string.
func (d DB) DSN() string {
	c := mysql.NewConfig()
	c.User = d.User
	c.Passwd = d.Password
	c.Net = "tcp"
	c.Addr = fmt.Sprintf("%s:%d", d.Host, d.Port)
	c.DBName = d.Name
	c.ParseTime = true
	c.Loc = time.UTC
	c.Timeout = 10 * time.Second
	c.ReadTimeout = 30 * time.Second
	c.WriteTimeout = 30 * time.Second
	c.Params = map[string]string{"time_zone": "'+00:00'", "charset": "utf8mb4"}

	if d.TLS != "" && d.TLS != "false" {
		c.TLSConfig = d.TLS
	}

	return c.FormatDSN()
}

// Config is the gateway's configuration.
type Config struct {
	Name            string
	Address         string
	CactiURL        string
	APIKey          string
	CactiCAFile     string
	CactiSkipVerify bool
	ControlMode     string
	CactiDB         DB
	LocalDB         DB
	BatchSize       int
	FlushInterval   time.Duration
	RetryInterval   time.Duration
	PollInterval    time.Duration
	CacheMaxRows    int
	CacheMaxAge     time.Duration
	// CacheMaxBytes bounds the local database's cache, CacheMemoryMaxBytes
	// the batches held in memory while it is unavailable; 0 is no limit.
	CacheMaxBytes       int64
	CacheMemoryMaxBytes int64
	GNMICAFile          string
	// GNMIKeepaliveTime is how long a device may be silent before it is
	// pinged, and GNMIKeepaliveTimeout how long it has to answer.
	GNMIKeepaliveTime    time.Duration
	GNMIKeepaliveTimeout time.Duration
	HealthAddr           string
	LogLevel             string
}

// Load reads the configuration through getenv, os.Getenv by default.
func Load(getenv func(string) string) (Config, error) {
	if getenv == nil {
		getenv = os.Getenv
	}

	var errs []string

	str := func(name, def string) string {
		if v := strings.TrimSpace(getenv(name)); v != "" {
			return v
		}

		return def
	}

	num := func(name string, def int) int {
		v := str(name, "")
		if v == "" {
			return def
		}

		n, err := strconv.Atoi(v)
		if err != nil || n < 0 {
			errs = append(errs, fmt.Sprintf("%s must be a whole number", name))

			return def
		}

		return n
	}

	dur := func(name string, def time.Duration) time.Duration {
		v := str(name, "")
		if v == "" {
			return def
		}

		d, err := time.ParseDuration(v)
		if err != nil || d <= 0 {
			errs = append(errs, fmt.Sprintf("%s must be a duration such as 30s or 5m", name))

			return def
		}

		return d
	}

	// size is a number of bytes, with an optional K, M or G (1024 based)
	size := func(name string, def int64) int64 {
		v := str(name, "")
		if v == "" {
			return def
		}

		digits, unit := v, int64(1)

		if i := strings.IndexByte("KMG", strings.ToUpper(v)[len(v)-1]); i >= 0 {
			digits, unit = v[:len(v)-1], 1<<(10*(i+1))
		}

		n, err := strconv.ParseInt(digits, 10, 64)

		// A limit below one batch would drop every batch
		if err != nil || n < 0 || n > math.MaxInt64/unit || (n > 0 && n*unit < minCacheBytes) {
			errs = append(errs, fmt.Sprintf("%s must be 0 or at least 4M, such as 64M or 2G", name))

			return def
		}

		return n * unit
	}

	boolean := func(name string) bool {
		v := strings.ToLower(str(name, "false"))

		return v == "1" || v == "true" || v == "yes" || v == "on"
	}

	hostname, _ := os.Hostname()

	c := Config{
		Name:            str("GATEWAY_NAME", hostname),
		Address:         str("GATEWAY_ADDRESS", ""),
		CactiURL:        str("CACTI_URL", ""),
		APIKey:          str("CACTI_API_KEY", ""),
		CactiCAFile:     str("CACTI_CA_FILE", ""),
		CactiSkipVerify: boolean("CACTI_TLS_SKIP_VERIFY"),
		ControlMode:     strings.ToLower(str("CONTROL_MODE", ModeAPI)),
		CactiDB: DB{
			Host:     str("CACTI_DB_HOST", ""),
			Port:     num("CACTI_DB_PORT", 3306),
			Name:     str("CACTI_DB_NAME", "cacti"),
			User:     str("CACTI_DB_USER", ""),
			Password: str("CACTI_DB_PASSWORD", ""),
			TLS:      str("CACTI_DB_TLS", "false"),
		},
		LocalDB: DB{
			Host:     str("LOCAL_DB_HOST", "mariadb"),
			Port:     num("LOCAL_DB_PORT", 3306),
			Name:     str("LOCAL_DB_NAME", "gnmi_gateway"),
			User:     str("LOCAL_DB_USER", "gnmi_gateway"),
			Password: str("LOCAL_DB_PASSWORD", ""),
			TLS:      str("LOCAL_DB_TLS", "false"),
		},
		BatchSize:     num("BATCH_SIZE", 2000),
		FlushInterval: dur("FLUSH_INTERVAL", 5*time.Second),
		RetryInterval: dur("RETRY_INTERVAL", 15*time.Second),
		PollInterval:  dur("POLL_INTERVAL", 30*time.Second),
		CacheMaxRows:  num("CACHE_MAX_BATCHES", 100000),
		CacheMaxAge:   dur("CACHE_MAX_AGE", 72*time.Hour),
		GNMICAFile:    str("GNMI_CA_FILE", ""),

		CacheMaxBytes:       size("CACHE_MAX_BYTES", 1<<30),
		CacheMemoryMaxBytes: size("CACHE_MEMORY_MAX_BYTES", 64<<20),

		GNMIKeepaliveTime:    dur("GNMI_KEEPALIVE_TIME", 5*time.Minute),
		GNMIKeepaliveTimeout: dur("GNMI_KEEPALIVE_TIMEOUT", 20*time.Second),
		HealthAddr:           str("HEALTH_ADDR", "127.0.0.1:8080"),
		LogLevel:             strings.ToLower(str("LOG_LEVEL", "info")),
	}

	u, err := url.Parse(c.CactiURL)
	if c.CactiURL == "" || err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" {
		errs = append(errs, "CACTI_URL must be the URL of the Stream plugin's stream.php, such as https://cacti.example.com/cacti/plugins/stream/stream.php")
	}

	if c.APIKey == "" || strings.HasPrefix(c.APIKey, "cacti_stream_xxxxxxxx") {
		errs = append(errs, "CACTI_API_KEY must be an API Key from Data Streams > API Keys in Cacti")
	}

	// gRPC pings no more often than every 10 seconds
	if c.GNMIKeepaliveTime < 10*time.Second {
		errs = append(errs, "GNMI_KEEPALIVE_TIME must be at least 10s")
	}

	switch c.ControlMode {
	case ModeAuto, ModeAPI:
	case ModeDatabase:
		if !c.CactiDB.Configured() {
			errs = append(errs, "CONTROL_MODE=database needs CACTI_DB_HOST")
		}
	default:
		errs = append(errs, "CONTROL_MODE must be auto, api or database")
	}

	if c.CactiDB.Configured() && c.CactiDB.User == "" {
		errs = append(errs, "CACTI_DB_USER is needed with CACTI_DB_HOST")
	}

	if c.LocalDB.Password == "" {
		errs = append(errs, "LOCAL_DB_PASSWORD must be set")
	}

	c.Name = text.Truncate(c.Name, 100)

	if len(errs) > 0 {
		return c, errors.New(strings.Join(errs, "; "))
	}

	return c, nil
}
