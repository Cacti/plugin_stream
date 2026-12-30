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

package store

import (
	"context"
	"database/sql"
	"os"
	"strings"
	"testing"
	"time"

	_ "github.com/go-sql-driver/mysql"

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
)

// openTest opens the database GNMI_TEST_LOCAL_DSN names, an empty scratch
// database, or skips.
func openTest(t *testing.T) *Local {
	t.Helper()

	dsn := os.Getenv("GNMI_TEST_LOCAL_DSN")
	if dsn == "" {
		t.Skip("GNMI_TEST_LOCAL_DSN is not set")
	}

	db, err := sql.Open("mysql", dsn)
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = db.Close() })

	for _, table := range []string{"gateway_identity", "gnmi_targets", "gnmi_target_classes", "pending_removals", "stream_cache"} {
		_, _ = db.Exec("DROP TABLE IF EXISTS " + table)
	}

	l, err := OpenLocal(context.Background(), db)
	if err != nil {
		t.Fatal(err)
	}

	return l
}

func TestLocalKeepsIdentityTargetsAndRemovals(t *testing.T) {
	l := openTest(t)
	ctx := context.Background()

	if _, _, ok, err := l.Identity(ctx); ok || err != nil {
		t.Fatalf("a new database has an identity: %v", err)
	}

	if err := l.SaveIdentity(ctx, "u-1", "PEM"); err != nil {
		t.Fatal(err)
	}

	if uuid, key, ok, _ := l.Identity(ctx); !ok || uuid != "u-1" || key != "PEM" {
		t.Fatal("the identity was not kept")
	}

	targets := []collector.Target{
		{ID: 1, Name: "r1", Address: "10.0.0.1", Port: 57400, SealedPassword: "rsa-oaep:x", TLS: "tls", Encoding: "proto", Mode: "sample", SampleInterval: 60, State: "active",
			Classes: []collector.Class{{Class: "cpu", Path: "/system/cpus/cpu/state"}, {Class: "memory", Path: "/system/memory/state"}}},
		{ID: 2, Name: "r2", Address: "10.0.0.2", Port: 6030, TLS: "insecure", Encoding: "json_ietf", Mode: "on_change", State: "disabled"},
	}

	if err := l.SaveTargets(ctx, targets); err != nil {
		t.Fatal(err)
	}

	if err := l.SaveTargets(ctx, targets[:1]); err != nil {
		t.Fatal(err)
	}

	got, err := l.LoadTargets(ctx)
	if err != nil {
		t.Fatal(err)
	}

	if len(got) != 1 || got[0].SealedPassword != "rsa-oaep:x" || len(got[0].Classes) != 2 || got[0].Classes[0].Class != "cpu" {
		t.Fatalf("LoadTargets() = %+v", got)
	}

	if err := l.SaveStatuses(ctx, []collector.Status{{ID: 1, Status: "streaming", LastUpdate: time.Now().Unix(), Updates: 3}}); err != nil {
		t.Fatal(err)
	}

	if err := l.AddPendingRemovals(ctx, []int{5, 6, 5}); err != nil {
		t.Fatal(err)
	}

	if ids, _ := l.PendingRemovals(ctx); len(ids) != 2 {
		t.Fatalf("pending removals %v", ids)
	}

	_ = l.ClearPendingRemovals(ctx, []int{5, 6})

	if ids, _ := l.PendingRemovals(ctx); len(ids) != 0 {
		t.Fatalf("pending removals %v", ids)
	}
}

func TestLocalCachesBatchesOldestFirst(t *testing.T) {
	l := openTest(t)
	ctx := context.Background()

	for _, body := range []string{`{"metrics":[1]}`, `{"metrics":[2]}`, `{"metrics":[3]}`} {
		if err := l.Push(ctx, []byte(body), 1); err != nil {
			t.Fatal(err)
		}
	}

	b, err := l.Oldest(ctx)
	if err != nil || b == nil || string(b.Payload) != `{"metrics":[1]}` || b.Created.IsZero() {
		t.Fatalf("Oldest() = %+v, %v", b, err)
	}

	_ = l.Delete(ctx, b.ID)

	if n, _ := l.Count(ctx); n != 2 {
		t.Fatalf("Count() = %d", n)
	}

	if dropped, err := l.Trim(ctx, Limits{Rows: 1}); err != nil || dropped.Batches != 1 {
		t.Fatalf("Trim() = %+v, %v", dropped, err)
	}

	last, _ := l.Oldest(ctx)
	if last == nil || string(last.Payload) != `{"metrics":[3]}` {
		t.Fatalf("the newest batch should remain: %+v", last)
	}

	if dropped, _ := l.Trim(ctx, Limits{Age: time.Hour}); dropped.Batches != 0 {
		t.Fatal("a fresh batch was trimmed by age")
	}

	_ = l.Delete(ctx, last.ID)

	// A batch that cannot be decompressed is dropped rather than blocking the rest
	if _, err := l.db.Exec(`INSERT INTO stream_cache (metrics, payload) VALUES (1, 'junk')`); err != nil {
		t.Fatal(err)
	}

	if _, err := l.Oldest(ctx); err == nil {
		t.Fatal("an unreadable batch was returned")
	}

	if n, _ := l.Count(ctx); n != 0 {
		t.Fatalf("the unreadable batch was kept: %d", n)
	}
}

func TestLocalDropsTheOldestBatchesBeyondTheByteLimit(t *testing.T) {
	l := openTest(t)
	ctx := context.Background()

	for i := 1; i <= 5; i++ {
		if err := l.Push(ctx, []byte(strings.Repeat("x", 100)), i); err != nil {
			t.Fatal(err)
		}
	}

	var size int64
	if err := l.db.QueryRowContext(ctx, `SELECT MAX(bytes) FROM stream_cache`).Scan(&size); err != nil || size == 0 {
		t.Fatalf("no length stored: %d, %v", size, err)
	}

	// Room for the newest two
	dropped, err := l.Trim(ctx, Limits{Bytes: 2 * size})
	if err != nil || dropped != (Trimmed{Batches: 3, Metrics: 6}) {
		t.Fatalf("dropped %+v, %v; want the 3 oldest with 6 metrics", dropped, err)
	}

	if dropped, err = l.Trim(ctx, Limits{Rows: 1}); err != nil || dropped != (Trimmed{Batches: 1, Metrics: 4}) {
		t.Fatalf("dropped %+v, %v; want one batch with 4 metrics", dropped, err)
	}

	if dropped, err = l.Trim(ctx, Limits{Age: time.Hour, Bytes: 1 << 20}); err != nil || dropped.Batches != 0 {
		t.Fatalf("dropped %+v, %v within the limits", dropped, err)
	}
}

func TestLocalMeasuresTheBatchesAnEarlierVersionCached(t *testing.T) {
	l := openTest(t)
	ctx := context.Background()

	if _, err := l.db.ExecContext(ctx, `ALTER TABLE stream_cache DROP COLUMN bytes`); err != nil {
		t.Fatal(err)
	}

	if _, err := l.db.ExecContext(ctx, `INSERT INTO stream_cache (metrics, payload) VALUES (7, 'abcde')`); err != nil {
		t.Fatal(err)
	}

	l, err := OpenLocal(ctx, l.db)
	if err != nil {
		t.Fatal(err)
	}

	var size int
	if err := l.db.QueryRowContext(ctx, `SELECT bytes FROM stream_cache WHERE metrics = 7`).Scan(&size); err != nil || size != 5 {
		t.Fatalf("length %d, %v; want 5", size, err)
	}
}

func TestLocalReplacesABatchInItsPlace(t *testing.T) {
	l := openTest(t)
	ctx := context.Background()

	for _, body := range []string{"one", "two"} {
		if err := l.Push(ctx, []byte(body), 2); err != nil {
			t.Fatal(err)
		}
	}

	first, err := l.Oldest(ctx)
	if err != nil || first == nil {
		t.Fatalf("Oldest() = %v, %v", first, err)
	}

	if err := l.Replace(ctx, first.ID, []byte("rest"), 1); err != nil {
		t.Fatal(err)
	}

	got, err := l.Oldest(ctx)
	if err != nil || got.ID != first.ID || string(got.Payload) != "rest" || got.Metrics != 1 {
		t.Fatalf("Oldest() = %+v, %v after Replace", got, err)
	}

	second, err := l.Next(ctx, first.ID)
	if err != nil || second == nil || string(second.Payload) != "two" {
		t.Fatalf("Next() = %+v, %v", second, err)
	}

	if last, err := l.Next(ctx, second.ID); err != nil || last != nil {
		t.Fatalf("Next() after the last = %+v, %v", last, err)
	}
}
