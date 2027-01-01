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

package control

import (
	"context"
	"database/sql"
	"errors"
	"os"
	"regexp"
	"strings"
	"testing"
	"time"

	"github.com/go-sql-driver/mysql"

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
	"github.com/Cacti/plugin_stream/gnmi/internal/identity"
)

// cactiSchema is the part of the Stream plugin's schema (includes/database.php,
// stream_setup_gnmi_tables()) a gateway uses through the database.
var cactiSchema = []string{
	`CREATE TABLE stream_gnmi_gateways (
		id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
		uuid CHAR(36) NOT NULL DEFAULT '', name VARCHAR(100) NOT NULL DEFAULT '', hostname VARCHAR(255) NOT NULL DEFAULT '',
		address VARCHAR(45) NOT NULL DEFAULT '', version VARCHAR(32) NOT NULL DEFAULT '', registration VARCHAR(10) NOT NULL DEFAULT 'api',
		api_key_id INT UNSIGNED NOT NULL DEFAULT 0, public_key TEXT NULL, enabled CHAR(2) NOT NULL DEFAULT '',
		notes VARCHAR(255) NOT NULL DEFAULT '', backlog INT UNSIGNED NOT NULL DEFAULT 0, status_message VARCHAR(255) NOT NULL DEFAULT '',
		batches BIGINT UNSIGNED NOT NULL DEFAULT 0, metrics BIGINT UNSIGNED NOT NULL DEFAULT 0, last_batch TIMESTAMP NULL DEFAULT NULL,
		last_seen TIMESTAMP NULL DEFAULT NULL, registered TIMESTAMP NULL DEFAULT NULL, created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
		UNIQUE KEY uuid (uuid))`,
	`CREATE TABLE stream_gnmi_targets (
		id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gateway_id INT UNSIGNED NOT NULL DEFAULT 0, name VARCHAR(64) NOT NULL DEFAULT '',
		address VARCHAR(255) NOT NULL DEFAULT '', port INT UNSIGNED NOT NULL DEFAULT 57400, username VARCHAR(100) NOT NULL DEFAULT '',
		password TEXT NULL, tls VARCHAR(20) NOT NULL DEFAULT 'tls', tls_server_name VARCHAR(255) NOT NULL DEFAULT '',
		origin VARCHAR(64) NOT NULL DEFAULT '', encoding VARCHAR(10) NOT NULL DEFAULT 'proto', mode VARCHAR(20) NOT NULL DEFAULT 'sample',
		sample_interval INT UNSIGNED NOT NULL DEFAULT 60, enabled CHAR(2) NOT NULL DEFAULT 'on', credential_id INT UNSIGNED NOT NULL DEFAULT 0,
		sealed_password TEXT NULL, desired_state VARCHAR(10) NOT NULL DEFAULT 'active',
		status VARCHAR(20) NOT NULL DEFAULT 'pending', status_message VARCHAR(255) NOT NULL DEFAULT '', status_changed TIMESTAMP NULL DEFAULT NULL,
		last_update TIMESTAMP NULL DEFAULT NULL, updates BIGINT UNSIGNED NOT NULL DEFAULT 0, created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
		UNIQUE KEY name (name), KEY gateway_id (gateway_id))`,
	`CREATE TABLE stream_gnmi_target_classes (
		target_id INT UNSIGNED NOT NULL DEFAULT 0, class VARCHAR(64) NOT NULL DEFAULT '', path VARCHAR(512) NOT NULL DEFAULT '',
		custom TINYINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (target_id, class))`,
	`CREATE TABLE stream_gnmi_credentials (
		id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL DEFAULT '', username VARCHAR(100) NOT NULL DEFAULT '',
		password TEXT NULL, notes VARCHAR(255) NOT NULL DEFAULT '', created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)`,
}

func openCacti(t *testing.T) *sql.DB {
	t.Helper()

	dsn := os.Getenv("GNMI_TEST_CACTI_DSN")
	if dsn == "" {
		t.Skip("GNMI_TEST_CACTI_DSN is not set")
	}

	db, err := sql.Open("mysql", dsn)
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = db.Close() })

	for _, table := range []string{"stream_gnmi_gateways", "stream_gnmi_targets", "stream_gnmi_target_classes", "stream_gnmi_credentials"} {
		_, _ = db.Exec("DROP TABLE IF EXISTS " + table)
	}

	for _, stmt := range cactiSchema {
		if _, err := db.Exec(stmt); err != nil {
			t.Fatal(err)
		}
	}

	return db
}

func TestDatabasePlaneRegistersConfiguresAndConfirmsRemovals(t *testing.T) {
	db := openCacti(t)
	ctx := context.Background()
	d := &Database{DB: db, UUID: "0b0c3d4e-1111-4222-8333-444455556666", Address: "192.0.2.10"}

	if _, err := d.Config(ctx); !errors.Is(err, ErrUnregistered) {
		t.Fatalf("an unknown gateway got a configuration: %v", err)
	}

	reg, err := d.Register(ctx, Registration{UUID: d.UUID, Name: "edge-1", Hostname: "edge-host", Version: "1.0.0", PublicKey: "KEY1"})
	// A new gateway waits Disabled for an administrator
	if err != nil || reg.GatewayID == 0 || reg.Enabled || reg.Name != "edge-1" {
		t.Fatalf("Register() = %+v, %v", reg, err)
	}

	gw := reg.GatewayID

	if cfg, err := d.Config(ctx); err != nil || cfg.Gateway.Enabled {
		t.Fatalf("Config() of a new gateway = %+v, %v", cfg, err)
	}

	mustExec(t, db, `UPDATE stream_gnmi_gateways SET name = 'Renamed', enabled = 'on' WHERE id = ?`, gw)
	// r1 has a password an earlier version sealed; r2 a credential profile and the copy Cacti sealed; r3 only Cacti's encrypted one
	mustExec(t, db, `INSERT INTO stream_gnmi_credentials (id, name, username, password) VALUES (1, 'netops', 'netops', 'enc:v1:p')`)
	mustExec(t, db, `INSERT INTO stream_gnmi_targets (id, gateway_id, name, address, username, password, credential_id, sealed_password, enabled, desired_state) VALUES
		(1, ?, 'r1', '10.0.0.1', 'admin', 'rsa-oaep:a', 0, NULL, 'on', 'active'),
		(2, ?, 'r2', '10.0.0.2', '', '', 1, 'rsa-oaep:s2', '', 'active'),
		(3, ?, 'r3', '10.0.0.3', 'admin', 'enc:v1:x', 0, '', 'on', 'remove'),
		(4, 999, 'other', '10.0.0.4', '', '', 0, NULL, 'on', 'active')`, gw, gw, gw)
	mustExec(t, db, `INSERT INTO stream_gnmi_target_classes (target_id, class, path) VALUES (1, 'cpu', '/system/cpus/cpu/state'), (3, 'cpu', '/x')`)

	cfg, err := d.Config(ctx)
	if err != nil {
		t.Fatal(err)
	}

	if cfg.Gateway.Name != "Renamed" || len(cfg.Targets) != 3 {
		t.Fatalf("Config() = %+v", cfg)
	}

	states := map[int]string{}
	logins := map[int]string{}
	for _, tg := range cfg.Targets {
		states[tg.ID] = tg.State
		logins[tg.ID] = tg.Username + "/" + tg.SealedPassword
	}

	// Credentials come only with a device to stream from
	if logins[1] != "admin/rsa-oaep:a" || logins[2] != "/" || logins[3] != "/" {
		t.Fatalf("unexpected credentials %v", logins)
	}

	if states[1] != collector.StateActive || states[2] != collector.StateDisabled || states[3] != collector.StateRemove || len(cfg.Targets[0].Classes) != 1 {
		t.Fatalf("unexpected states %v", states)
	}

	// Enabling the device gives them, from its credential profile; disabling the gateway takes them all back
	mustExec(t, db, `UPDATE stream_gnmi_targets SET enabled = 'on' WHERE id = 2`)

	if cfg, err = d.Config(ctx); err != nil || cfg.Targets[1].State != collector.StateActive || cfg.Targets[1].Username != "netops" || cfg.Targets[1].SealedPassword != "rsa-oaep:s2" {
		t.Fatalf("Config() of an enabled device = %+v, %v", cfg, err)
	}

	mustExec(t, db, `UPDATE stream_gnmi_gateways SET enabled = '' WHERE id = ?`, gw)

	if cfg, err = d.Config(ctx); err != nil || len(cfg.Targets) != 3 {
		t.Fatalf("Config() of a disabled gateway = %+v, %v", cfg, err)
	}

	for _, tg := range cfg.Targets {
		if tg.Username != "" || tg.SealedPassword != "" {
			t.Fatalf("a disabled gateway was given credentials: %+v", tg)
		}
	}

	mustExec(t, db, `UPDATE stream_gnmi_gateways SET enabled = 'on' WHERE id = ?`, gw)

	err = d.Status(ctx, StatusReport{
		Backlog: 4,
		Targets: []collector.Status{{ID: 1, Status: "streaming", LastUpdate: time.Now().Unix(), Updates: 9}, {ID: 4, Status: "error"}},
		Removed: []int{3, 4},
	})
	if err != nil {
		t.Fatal(err)
	}

	var status string
	var updates, backlog, remaining, foreign int

	_ = db.QueryRow(`SELECT status, updates FROM stream_gnmi_targets WHERE id = 1`).Scan(&status, &updates)
	_ = db.QueryRow(`SELECT backlog FROM stream_gnmi_gateways WHERE id = ?`, gw).Scan(&backlog)
	_ = db.QueryRow(`SELECT COUNT(*) FROM stream_gnmi_target_classes WHERE target_id = 3`).Scan(&remaining)
	_ = db.QueryRow(`SELECT COUNT(*) FROM stream_gnmi_targets WHERE id IN (3, 4)`).Scan(&foreign)

	if status != "streaming" || updates != 9 || backlog != 4 {
		t.Fatalf("status %s updates %d backlog %d", status, updates, backlog)
	}

	// The removed device is gone; another gateway's device is untouched
	if remaining != 0 || foreign != 1 {
		t.Fatalf("classes left %d, devices left %d", remaining, foreign)
	}

	// Registering again keeps the name an administrator gave
	reg, err = d.Register(ctx, Registration{UUID: d.UUID, Name: "edge-1", PublicKey: "KEY1"})
	if err != nil || reg.Name != "Renamed" || !reg.Enabled {
		t.Fatalf("Register() = %+v, %v", reg, err)
	}

	// Another key for the UUID is refused and changes nothing
	if _, err := d.Register(ctx, Registration{UUID: d.UUID, Name: "edge-1", PublicKey: "KEY2"}); !errors.Is(err, ErrKeyChanged) {
		t.Fatalf("Register() with another key = %v", err)
	}

	var key, password string
	_ = db.QueryRow(`SELECT public_key FROM stream_gnmi_gateways WHERE id = ?`, gw).Scan(&key)
	_ = db.QueryRow(`SELECT password FROM stream_gnmi_targets WHERE id = 1`).Scan(&password)

	if key != "KEY1" || password != "rsa-oaep:a" {
		t.Fatalf("a refused registration changed the key %q or password %q", key, password)
	}

	mustExec(t, db, `DELETE FROM stream_gnmi_gateways WHERE id = ?`, gw)

	if err := d.Status(ctx, StatusReport{}); !errors.Is(err, ErrUnregistered) {
		t.Fatalf("Status() of a deleted gateway = %v", err)
	}
}

// documentedGrants reads the GRANT statements of gnmi/README.md, for the
// scratch database and a user of any host.
func documentedGrants(t *testing.T, database, user string) []string {
	t.Helper()

	readme, err := os.ReadFile("../../README.md")
	if err != nil {
		t.Fatal(err)
	}

	grants := regexp.MustCompile(`(?m)^GRANT [^;]+;`).FindAllString(string(readme), -1)
	if len(grants) == 0 {
		t.Fatal("gnmi/README.md documents no grants")
	}

	for i, g := range grants {
		g = strings.ReplaceAll(g, " cacti.", " `"+database+"`.")
		grants[i] = strings.ReplaceAll(g, "'gnmi_gateway'@'192.0.2.%'", user)
	}

	return grants
}

// The grants in gnmi/README.md are enough for everything a gateway does
// through the database, and keep it from changing what an administrator set.
func TestDatabasePlaneWorksWithTheDocumentedGrants(t *testing.T) {
	db := openCacti(t)
	ctx := context.Background()

	var database string
	if err := db.QueryRow(`SELECT DATABASE()`).Scan(&database); err != nil {
		t.Fatal(err)
	}

	ident, err := identity.New()
	if err != nil {
		t.Fatal(err)
	}

	const user = `'gnmi_test_grants'@'%'`

	password := ident.UUID

	_, _ = db.Exec(`DROP USER IF EXISTS ` + user)

	if _, err := db.Exec(`CREATE USER ` + user + ` IDENTIFIED BY '` + password + `'`); err != nil {
		t.Skipf("GNMI_TEST_CACTI_DSN names a user that cannot create users: %v", err)
	}

	t.Cleanup(func() { _, _ = db.Exec(`DROP USER IF EXISTS ` + user) })

	for _, g := range documentedGrants(t, database, user) {
		mustExec(t, db, g)
	}

	cfg, err := mysql.ParseDSN(os.Getenv("GNMI_TEST_CACTI_DSN"))
	if err != nil {
		t.Fatal(err)
	}

	cfg.User, cfg.Passwd = "gnmi_test_grants", password

	gdb, err := sql.Open("mysql", cfg.FormatDSN())
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = gdb.Close() })

	d := &Database{DB: gdb, UUID: ident.UUID, Address: "192.0.2.10"}
	r := Registration{UUID: d.UUID, Name: "edge-1", Hostname: "edge-host", Version: "1.0.0", PublicKey: "KEY1"}

	// Before the plugin is upgraded, a gateway these grants do not let Disable itself does not register
	mustExec(t, db, `ALTER TABLE stream_gnmi_gateways ALTER COLUMN enabled SET DEFAULT 'on'`)

	var rows int

	if _, err := d.Register(ctx, r); err == nil || !strings.Contains(err.Error(), "update the Stream plugin") {
		t.Errorf("Register() with an Enabled default = %v", err)
	}

	if _ = db.QueryRow(`SELECT COUNT(*) FROM stream_gnmi_gateways`).Scan(&rows); rows != 0 {
		t.Errorf("%d gateways were left behind", rows)
	}

	mustExec(t, db, `ALTER TABLE stream_gnmi_gateways ALTER COLUMN enabled SET DEFAULT ''`)

	reg, err := d.Register(ctx, r)
	if err != nil {
		t.Fatalf("Register() = %v", err)
	}

	if reg, err = d.Register(ctx, r); err != nil {
		t.Fatalf("Register() again = %v", err)
	}

	gw := reg.GatewayID

	mustExec(t, db, `UPDATE stream_gnmi_gateways SET enabled = 'on' WHERE id = ?`, gw)
	mustExec(t, db, `INSERT INTO stream_gnmi_credentials (id, name, username) VALUES (1, 'netops', 'netops')`)
	mustExec(t, db, `INSERT INTO stream_gnmi_targets (id, gateway_id, name, credential_id, sealed_password, desired_state) VALUES
		(1, ?, 'r1', 1, 'rsa-oaep:s1', 'active'), (2, ?, 'r2', 0, NULL, 'remove'), (3, 999, 'other', 0, NULL, 'active')`, gw, gw)
	mustExec(t, db, `INSERT INTO stream_gnmi_target_classes (target_id, class, path) VALUES (1, 'cpu', '/x'), (2, 'cpu', '/x')`)

	got, err := d.Config(ctx)
	if err != nil || len(got.Targets) != 2 || got.Targets[0].Username != "netops" || len(got.Targets[0].Classes) != 1 {
		t.Fatalf("Config() = %+v, %v", got, err)
	}

	if err := d.Status(ctx, StatusReport{Backlog: 2, Targets: []collector.Status{{ID: 1, Status: "streaming", LastUpdate: time.Now().Unix(), Updates: 9}}, Removed: []int{2}}); err != nil {
		t.Fatalf("Status() = %v", err)
	}

	var status string
	var backlog, left int

	_ = db.QueryRow(`SELECT status FROM stream_gnmi_targets WHERE id = 1`).Scan(&status)
	_ = db.QueryRow(`SELECT backlog FROM stream_gnmi_gateways WHERE id = ?`, gw).Scan(&backlog)
	_ = db.QueryRow(`SELECT COUNT(*) FROM stream_gnmi_targets AS t LEFT JOIN stream_gnmi_target_classes AS tc ON tc.target_id = t.id WHERE t.id = 2`).Scan(&left)

	if status != "streaming" || backlog != 2 || left != 0 {
		t.Fatalf("status %s backlog %d removed devices left %d", status, backlog, left)
	}

	for _, stmt := range []string{
		`UPDATE stream_gnmi_targets SET gateway_id = 1`,
		`UPDATE stream_gnmi_targets SET credential_id = 1`,
		`UPDATE stream_gnmi_targets SET address = '192.0.2.9'`,
		`UPDATE stream_gnmi_targets SET enabled = 'on'`,
		`UPDATE stream_gnmi_targets SET sealed_password = ''`,
		`UPDATE stream_gnmi_gateways SET enabled = 'on'`,
		`UPDATE stream_gnmi_gateways SET public_key = 'KEY2'`,
		`UPDATE stream_gnmi_gateways SET api_key_id = 1`,
		`UPDATE stream_gnmi_gateways SET uuid = ''`,
		`INSERT INTO stream_gnmi_gateways (uuid, api_key_id) VALUES ('new', 1)`,
		`INSERT INTO stream_gnmi_gateways (uuid, enabled) VALUES ('new', 'on')`,
		`INSERT INTO stream_gnmi_targets (name) VALUES ('new')`,
		`INSERT INTO stream_gnmi_target_classes (target_id, class) VALUES (1, 'memory')`,
		`SELECT password FROM stream_gnmi_credentials`,
	} {
		if _, err := gdb.Exec(stmt); err == nil {
			t.Errorf("the documented grants allow: %s", stmt)
		}
	}
}

// Stream 1.9 created the column Enabled by default, and keeps it until the
// plugin is upgraded.
func TestDatabasePlaneNeverEnablesItself(t *testing.T) {
	db := openCacti(t)
	ctx := context.Background()
	mustExec(t, db, `ALTER TABLE stream_gnmi_gateways ALTER COLUMN enabled SET DEFAULT 'on'`)

	d := &Database{DB: db, UUID: "0b0c3d4e-1111-4222-8333-444455556666"}

	reg, err := d.Register(ctx, Registration{UUID: d.UUID, Name: "edge-1", PublicKey: "KEY1"})
	if err != nil {
		t.Fatal(err)
	}

	var enabled string
	if err := db.QueryRow(`SELECT enabled FROM stream_gnmi_gateways WHERE id = ?`, reg.GatewayID).Scan(&enabled); err != nil {
		t.Fatal(err)
	}

	if enabled != "" || reg.Enabled {
		t.Errorf("the gateway's row has enabled %q, and it was told %v", enabled, reg.Enabled)
	}

	// One an administrator Enabled stays so
	mustExec(t, db, `UPDATE stream_gnmi_gateways SET enabled = 'on'`)

	if reg, err = d.Register(ctx, Registration{UUID: d.UUID, Name: "edge-1", PublicKey: "KEY1"}); err != nil || !reg.Enabled {
		t.Errorf("Register() again = %+v, %v", reg, err)
	}
}

func mustExec(t *testing.T, db *sql.DB, query string, args ...interface{}) {
	t.Helper()

	if _, err := db.Exec(query, args...); err != nil {
		t.Fatal(err)
	}
}

func TestDatabaseStatusCutsTextBetweenCharactersAndReportsTheOtherDevices(t *testing.T) {
	db := openCacti(t)
	ctx := context.Background()
	d := &Database{DB: db, UUID: "0b0c3d4e-1111-4222-8333-444455556666"}

	reg, err := d.Register(ctx, Registration{UUID: d.UUID, Name: "edge-1", PublicKey: "KEY1"})
	if err != nil {
		t.Fatal(err)
	}

	mustExec(t, db, `INSERT INTO stream_gnmi_targets (id, gateway_id, name, desired_state) VALUES
		(1, ?, 'r1', 'active'), (2, ?, 'r2', 'active'), (3, ?, 'r3', 'active'), (4, ?, 'r4', 'remove')`,
		reg.GatewayID, reg.GatewayID, reg.GatewayID, reg.GatewayID)

	// 400 bytes of two byte characters, and one byte that is none
	long := "\xff" + strings.Repeat("é", 200)

	err = d.Status(ctx, StatusReport{Message: long, Removed: []int{4}, Targets: []collector.Status{
		{ID: 1, Status: "error", Message: long},
		{ID: 2, Status: strings.Repeat("x", 40)}, // longer than the column takes
		{ID: 3, Status: "streaming"},
	}})

	// The device that could not be written is still reported
	if err == nil || !strings.Contains(err.Error(), "device 2") {
		t.Fatalf("Status() = %v, want the failure of device 2", err)
	}

	for id, want := range map[int]string{1: "error", 3: "streaming"} {
		var status string
		if err := db.QueryRow(`SELECT status FROM stream_gnmi_targets WHERE id = ?`, id).Scan(&status); err != nil || status != want {
			t.Fatalf("device %d has status %q, %v; want %q", id, status, err, want)
		}
	}

	var removed int
	if err := db.QueryRow(`SELECT COUNT(*) FROM stream_gnmi_targets WHERE id = 4`).Scan(&removed); err != nil || removed != 0 {
		t.Fatalf("the removal was not confirmed: %d, %v", removed, err)
	}
}
