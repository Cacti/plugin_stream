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

package sender

import (
	"context"
	"encoding/json"
	"errors"
	"sync"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// fakeCacti records the batches it accepts, and fails while down.
type fakeCacti struct {
	mu       sync.Mutex
	down     bool
	refuse   bool
	received [][]int64
}

func (f *fakeCacti) Post(_ context.Context, body []byte) error {
	f.mu.Lock()
	defer f.mu.Unlock()

	if f.down {
		return errors.New("connection refused")
	}

	if f.refuse {
		return Permanent(errors.New("Cacti answered 400"))
	}

	var batch struct {
		Metrics []metric.Metric `json:"metrics"`
	}

	if err := json.Unmarshal(body, &batch); err != nil {
		return err
	}

	var ts []int64
	for _, m := range batch.Metrics {
		ts = append(ts, m.Timestamp)
	}

	f.received = append(f.received, ts)

	return nil
}

func (f *fakeCacti) set(down bool) {
	f.mu.Lock()
	f.down = down
	f.mu.Unlock()
}

func (f *fakeCacti) timestamps() []int64 {
	f.mu.Lock()
	defer f.mu.Unlock()

	var all []int64
	for _, b := range f.received {
		all = append(all, b...)
	}

	return all
}

func m(ts int64) metric.Metric {
	return metric.Metric{Name: "cpu", Tags: map[string]string{"source": "r1"}, Fields: map[string]interface{}{"x": ts}, Timestamp: ts}
}

func TestSenderCachesWhileCactiIsDownAndDeliversInOrder(t *testing.T) {
	cacti := &fakeCacti{down: true}
	cache := store.NewMemory(0)
	s := New(cacti, cache, Options{BatchSize: 2, FlushInterval: time.Hour, RetryInterval: 20 * time.Millisecond})
	ctx := context.Background()

	for ts := int64(1); ts <= 4; ts++ {
		s.add(ctx, m(ts))
	}

	if n, _ := cache.Count(ctx); n != 2 {
		t.Fatalf("cached %d batches, want 2", n)
	}

	if st := s.Stats(); st.Backlog != 2 || st.Cached != 4 || st.LastError == "" {
		t.Fatalf("unexpected stats %+v", st)
	}

	// Once Cacti is back, and the retry interval passed, a new batch queues behind the backlog, which is delivered first
	cacti.set(false)
	time.Sleep(30 * time.Millisecond)

	s.add(ctx, m(5))
	s.add(ctx, m(6))

	got := cacti.timestamps()
	want := []int64{1, 2, 3, 4, 5, 6}

	if len(got) != len(want) {
		t.Fatalf("delivered %v, want %v", got, want)
	}

	for i := range want {
		if got[i] != want[i] {
			t.Fatalf("delivered %v out of order, want %v", got, want)
		}
	}

	if st := s.Stats(); st.Backlog != 0 || st.Sent != 6 || st.LastError != "" {
		t.Fatalf("unexpected stats %+v", st)
	}
}

// brokenCache fails like a local database that went away, until healed.
type brokenCache struct {
	*store.Memory
	mu     sync.Mutex
	healed bool
}

func (b *brokenCache) ok() bool {
	b.mu.Lock()
	defer b.mu.Unlock()

	return b.healed
}

func (b *brokenCache) heal() {
	b.mu.Lock()
	b.healed = true
	b.mu.Unlock()
}

func (b *brokenCache) Push(ctx context.Context, body []byte, n int) error {
	if !b.ok() {
		return errors.New("database gone")
	}

	return b.Memory.Push(ctx, body, n)
}

func (b *brokenCache) Count(ctx context.Context) (int, error) {
	if !b.ok() {
		return 0, errors.New("database gone")
	}

	return b.Memory.Count(ctx)
}

func (b *brokenCache) Oldest(ctx context.Context) (*store.Batch, error) {
	if !b.ok() {
		return nil, errors.New("database gone")
	}

	return b.Memory.Oldest(ctx)
}

func TestSenderKeepsBatchesInMemoryAndWaitsForAnUnreadableLocalDatabase(t *testing.T) {
	cacti := &fakeCacti{down: true}
	db := &brokenCache{Memory: store.NewMemory(0)}
	s := New(cacti, db, Options{BatchSize: 1, FlushInterval: time.Hour, RetryInterval: 20 * time.Millisecond})
	ctx := context.Background()

	s.add(ctx, m(1))

	if n, _ := s.fallback.Count(ctx); n != 1 {
		t.Fatalf("memory holds %d batches, want 1", n)
	}

	// The local database may hold older batches, so nothing is sent, and a new batch queues, while it cannot be read
	cacti.set(false)
	time.Sleep(30 * time.Millisecond)
	s.add(ctx, m(2))

	if more := s.drain(ctx); more || len(cacti.timestamps()) != 0 {
		t.Fatalf("delivered %v while the local database was unreadable", cacti.timestamps())
	}

	db.heal()

	// Batches held in memory keep new ones behind them there, even once the local database is back
	s.add(ctx, m(3))

	if n, _ := db.Memory.Count(ctx); n != 0 {
		t.Fatalf("the local database holds %d batches, want 0", n)
	}

	s.drain(ctx)

	got := cacti.timestamps()
	if len(got) != 3 || got[0] != 1 || got[1] != 2 || got[2] != 3 {
		t.Fatalf("delivered %v, want [1 2 3]", got)
	}
}

// hungCacti blocks every post until its context ends.
type hungCacti struct{ posts chan struct{} }

func (h *hungCacti) Post(ctx context.Context, _ []byte) error {
	h.posts <- struct{}{}
	<-ctx.Done()

	return ctx.Err()
}

func TestRunCancelsAHungSendAtShutdownAndCachesWhatArrivesAfter(t *testing.T) {
	cacti := &hungCacti{posts: make(chan struct{}, 10)}
	db := store.NewMemory(0)
	s := New(cacti, db, Options{BatchSize: 1, FlushInterval: time.Hour, RetryInterval: time.Hour, ShutdownTimeout: 50 * time.Millisecond})
	ctx, cancel := context.WithCancel(context.Background())
	in := make(chan metric.Metric)
	done := make(chan struct{})

	go func() {
		s.Run(ctx, in)
		close(done)
	}()

	in <- m(1)
	<-cacti.posts
	cancel()

	// The sender keeps reading after ctx ends, caching rather than waiting on Cacti
	in <- m(2)
	close(in)

	select {
	case <-done:
	case <-time.After(2 * time.Second):
		t.Fatal("the sender did not stop")
	}

	if n, _ := db.Count(context.Background()); n != 2 {
		t.Fatalf("cached %d batches, want 2", n)
	}
}

func TestSenderDropsBatchesCactiRefuses(t *testing.T) {
	cacti := &fakeCacti{refuse: true}
	cache := store.NewMemory(0)
	s := New(cacti, cache, Options{BatchSize: 1})
	ctx := context.Background()

	s.add(ctx, m(1))

	if n, _ := cache.Count(ctx); n != 0 {
		t.Fatal("a refused batch must not be cached")
	}

	if st := s.Stats(); st.Dropped != 1 {
		t.Fatalf("unexpected stats %+v", st)
	}
}

func TestRunFlushesOnCloseAndOnTheInterval(t *testing.T) {
	cacti := &fakeCacti{}
	s := New(cacti, nil, Options{BatchSize: 100, FlushInterval: 20 * time.Millisecond, RetryInterval: time.Hour})

	in := make(chan metric.Metric)
	done := make(chan struct{})

	go func() {
		s.Run(context.Background(), in)
		close(done)
	}()

	in <- m(1)

	deadline := time.Now().Add(2 * time.Second)
	for len(cacti.timestamps()) == 0 && time.Now().Before(deadline) {
		time.Sleep(5 * time.Millisecond)
	}

	in <- m(2)
	close(in)
	<-done

	if got := cacti.timestamps(); len(got) != 2 {
		t.Fatalf("delivered %v, want both metrics", got)
	}
}

func TestMemoryCacheTrimsByAgeAndSize(t *testing.T) {
	c := store.NewMemory(3)
	ctx := context.Background()

	for i := 0; i < 5; i++ {
		_ = c.Push(ctx, []byte("x"), 1)
	}

	if n, _ := c.Count(ctx); n != 3 {
		t.Fatalf("kept %d, want 3", n)
	}

	if dropped, _ := c.Trim(ctx, store.Limits{Rows: 1}); dropped.Batches != 2 {
		t.Fatalf("trimmed %+v, want 2 batches", dropped)
	}

	if dropped, _ := c.Trim(ctx, store.Limits{Age: time.Nanosecond}); dropped.Batches != 1 {
		t.Fatalf("age trim dropped %+v, want 1 batch", dropped)
	}
}

// hangingCacti answers nothing until the request's context ends, or the
// HTTP client's own timeout, as a hung server does.
type hangingCacti struct{}

func (hangingCacti) Post(ctx context.Context, _ []byte) error {
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(200 * time.Millisecond):
		return errors.New("client timeout")
	}
}

// strictCache fails writes made with a context that has ended, as database/sql does.
type strictCache struct{ *store.Memory }

func (c *strictCache) Push(ctx context.Context, body []byte, n int) error {
	if err := ctx.Err(); err != nil {
		return err
	}

	return c.Memory.Push(ctx, body, n)
}

func TestShutdownCachesTheLastBatchWhileCactiHangs(t *testing.T) {
	cache := &strictCache{store.NewMemory(0)}
	s := New(hangingCacti{}, cache, Options{BatchSize: 100, FlushInterval: time.Hour, RetryInterval: time.Hour, ShutdownTimeout: 50 * time.Millisecond})

	// A batch kept in memory while the local database was away is moved there too
	_ = s.fallback.Push(context.Background(), []byte(`{"metrics":[]}`), 1)

	in := make(chan metric.Metric, 1)
	in <- m(1)
	close(in)

	s.Run(context.Background(), in)

	if n, _ := cache.Count(context.Background()); n != 2 {
		t.Fatalf("the local database holds %d batches, want 2", n)
	}

	if n, _ := s.fallback.Count(context.Background()); n != 0 {
		t.Fatalf("%d batches were left in memory", n)
	}
}

func TestShutdownCachesAFailedLastSend(t *testing.T) {
	cache := &strictCache{store.NewMemory(0)}
	s := New(hangingCacti{}, cache, Options{BatchSize: 100, FlushInterval: time.Hour, RetryInterval: time.Hour, ShutdownTimeout: 50 * time.Millisecond})

	in := make(chan metric.Metric, 1)
	in <- m(1)
	close(in)

	s.Run(context.Background(), in)

	if n, _ := cache.Count(context.Background()); n != 1 {
		t.Fatalf("the local database holds %d batches, want the last one", n)
	}
}

// countingCacti counts its posts and fails them.
type countingCacti struct{ posts int }

func (c *countingCacti) Post(context.Context, []byte) error {
	c.posts++

	return errors.New("timed out")
}

func TestSenderCachesNewBatchesWithoutTryingCactiUntilTheRetryInterval(t *testing.T) {
	cacti := &countingCacti{}
	db := store.NewMemory(0)
	s := New(cacti, db, Options{BatchSize: 1, FlushInterval: time.Hour, RetryInterval: time.Hour})
	ctx := context.Background()

	for ts := int64(1); ts <= 5; ts++ {
		s.add(ctx, m(ts))
	}

	if cacti.posts != 1 {
		t.Fatalf("Cacti was tried %d times, want 1", cacti.posts)
	}

	if n, _ := db.Count(ctx); n != 5 {
		t.Fatalf("cached %d batches, want 5", n)
	}
}

// sizes records the length of every batch it accepts.
type sizes struct{ got []int }

func (z *sizes) Post(_ context.Context, body []byte) error {
	z.got = append(z.got, len(body))

	return nil
}

func TestSenderSizesBatchesByTheirEncodedLength(t *testing.T) {
	cacti := &sizes{}
	s := New(cacti, nil, Options{BatchSize: 1000, MaxBatchBytes: 400, FlushInterval: time.Hour, RetryInterval: time.Hour})
	ctx := context.Background()

	long := func(ts int64, n int) metric.Metric {
		mm := m(ts)
		pad := make([]byte, n)
		for i := range pad {
			pad[i] = 'x'
		}

		mm.Tags["description"] = string(pad)

		return mm
	}

	for ts := int64(1); ts <= 6; ts++ {
		s.add(ctx, long(ts, 60))
	}

	// Too large for any batch, so dropped on its own
	s.add(ctx, long(7, 1000))
	s.flush(ctx)

	if len(cacti.got) < 2 {
		t.Fatalf("expected the metrics split over several batches, got %v", cacti.got)
	}

	for _, n := range cacti.got {
		if n > 400 {
			t.Fatalf("a batch of %d bytes passed MaxBatchBytes: %v", n, cacti.got)
		}
	}

	if st := s.Stats(); st.Dropped != 1 || st.Sent != 6 {
		t.Fatalf("unexpected stats %+v", st)
	}
}
