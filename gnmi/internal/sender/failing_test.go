package sender

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// picky answers a batch as answer decides from its timestamps, and records
// what it takes.
type picky struct {
	answer func(ts []int64) error
	posts  int
	taken  []int64
}

func (p *picky) Post(_ context.Context, body []byte) error {
	p.posts++

	var batch struct {
		Metrics []metric.Metric `json:"metrics"`
	}

	if err := json.Unmarshal(body, &batch); err != nil {
		return err
	}

	ts := make([]int64, len(batch.Metrics))
	for i, m := range batch.Metrics {
		ts[i] = m.Timestamp
	}

	if err := p.answer(ts); err != nil {
		return err
	}

	p.taken = append(p.taken, ts...)

	return nil
}

// failFor answers 500 to any batch holding one of the timestamps.
func failFor(bad ...int64) func([]int64) error {
	return func(ts []int64) error {
		for _, t := range ts {
			for _, b := range bad {
				if t == b {
					return Failed(errors.New("Cacti answered 500"), false)
				}
			}
		}

		return nil
	}
}

// series is a sample of a series of its own.
func series(ts int64) metric.Metric {
	mm := m(ts)
	mm.Tags = map[string]string{"source": "r1", "name": fmt.Sprint("port", ts)}

	return mm
}

// queued makes a sender with the metrics 1 to n cached, in batches of size.
func queued(p Poster, size, n int, mk func(int64) metric.Metric) (*Sender, *store.Memory, *bytes.Buffer) {
	db, logs := store.NewMemory(0), &bytes.Buffer{}
	s := New(p, db, Options{BatchSize: size, FlushInterval: time.Hour, RetryInterval: time.Hour, Logger: slog.New(slog.NewTextHandler(logs, nil))})
	ctx := context.Background()

	s.nextTry = time.Now().Add(time.Hour)

	for ts := 1; ts <= n; ts++ {
		_ = db.Push(ctx, batchOf(mk(int64(ts))), 1)
	}

	// Joined into batches of size
	_, _ = db.Trim(ctx, store.Limits{Rows: 0})
	regroup(db, size)

	return s, db, logs
}

func batchOf(ms ...metric.Metric) []byte {
	body, _ := metric.Batch(ms)

	return body
}

func regroup(db *store.Memory, size int) {
	ctx := context.Background()

	var all []metric.Metric

	for {
		b, _ := db.Oldest(ctx)
		if b == nil {
			break
		}

		var batch struct {
			Metrics []metric.Metric `json:"metrics"`
		}

		_ = json.Unmarshal(b.Payload, &batch)
		all = append(all, batch.Metrics...)
		_ = db.Delete(ctx, b.ID)
	}

	for len(all) > 0 {
		n := min(size, len(all))
		_ = db.Push(ctx, batchOf(all[:n]...), n)
		all = all[n:]
	}
}

// rounds drains as often as the retry timer would.
func rounds(s *Sender, n int) {
	for i := 0; i < n; i++ {
		s.nextTry = time.Time{}
		s.drain(context.Background())
	}
}

func upTo(n int, without ...int64) []int64 {
	var out []int64

next:
	for ts := int64(1); ts <= int64(n); ts++ {
		for _, w := range without {
			if ts == w {
				continue next
			}
		}

		out = append(out, ts)
	}

	return out
}

// check compares what was taken, the counters and the empty backlog.
func check(t *testing.T, s *Sender, db *store.Memory, p *picky, want []int64, dropped uint64) {
	t.Helper()

	got := append([]int64(nil), p.taken...)
	sort.Slice(got, func(i, j int) bool { return got[i] < got[j] })

	if !reflect.DeepEqual(got, want) {
		t.Fatalf("delivered %v, want each of %v once", p.taken, want)
	}

	if n, _ := db.Count(context.Background()); n != 0 {
		t.Fatalf("%d batches still wait, after %d posts", n, p.posts)
	}

	if st := s.Stats(); st.Sent != uint64(len(want)) || st.Dropped != dropped {
		t.Fatalf("counted %+v, want %d sent and %d dropped", st, len(want), dropped)
	}
}

func TestOneMetricCactiCannotStoreDoesNotBlockTheRest(t *testing.T) {
	for _, bad := range []int64{1, 6, 8} {
		p := &picky{answer: failFor(bad)}
		s, db, logs := queued(p, 8, 24, m)

		rounds(s, 40)
		check(t, s, db, p, upTo(24, bad), 1)

		if !sort.SliceIsSorted(p.taken, func(i, j int) bool { return p.taken[i] < p.taken[j] }) {
			t.Fatalf("one series was delivered out of order: %v", p.taken)
		}

		if !strings.Contains(logs.String(), "dropping a metric Cacti cannot store") {
			t.Fatalf("the drop was not logged: %s", logs)
		}
	}
}

func TestABatchOfOneMetricCactiCannotStoreDoesNotBlockTheNext(t *testing.T) {
	p := &picky{answer: failFor(1)}
	s, db, _ := queued(p, 1, 3, m)

	rounds(s, 20)
	check(t, s, db, p, upTo(3, 1), 1)
}

func TestABatchCactiCannotStoreAtAllDoesNotBlockTheNext(t *testing.T) {
	p := &picky{answer: failFor(1, 2, 3, 4)}
	s, db, _ := queued(p, 4, 12, series)

	rounds(s, 40)
	check(t, s, db, p, upTo(12, 1, 2, 3, 4), 4)
}

func TestNothingIsDroppedWhileCactiFailsEveryBatch(t *testing.T) {
	for _, patient := range []bool{false, true} {
		broken := true
		p := &picky{answer: func([]int64) error {
			if broken {
				return Failed(errors.New("Cacti answered 500"), patient)
			}

			return nil
		}}
		s, db, _ := queued(p, 4, 12, series)

		rounds(s, 200)

		if st := s.Stats(); st.Dropped != 0 || st.Sent != 0 || st.LastError == "" {
			t.Fatalf("patient %v: counted %+v while Cacti failed every batch", patient, st)
		}

		broken = false

		rounds(s, 10)
		check(t, s, db, p, upTo(12), 0)

		if !sort.SliceIsSorted(p.taken, func(i, j int) bool { return p.taken[i] < p.taken[j] }) {
			t.Fatalf("delivered out of order: %v", p.taken)
		}
	}
}

func TestA503WithoutRetryAfterTakesLongerToSplit(t *testing.T) {
	for _, c := range []struct {
		patient bool
		whole   int
	}{{false, 3}, {true, 20}} {
		var sizes []int

		p := &picky{answer: func(ts []int64) error {
			sizes = append(sizes, len(ts))

			return Failed(errors.New("Cacti answered 503"), c.patient)
		}}
		s, _, _ := queued(p, 4, 4, series)

		rounds(s, c.whole-1)

		for _, n := range sizes {
			if n != 4 {
				t.Fatalf("patient %v: split after %d attempts", c.patient, len(sizes))
			}
		}

		rounds(s, 1)

		if sizes[len(sizes)-1] == 4 {
			t.Fatalf("patient %v: not split after %d attempts: %v", c.patient, c.whole, sizes)
		}
	}
}

func TestConnectionFailuresNeverSplitABatch(t *testing.T) {
	var sizes []int

	p := &picky{answer: func(ts []int64) error {
		sizes = append(sizes, len(ts))

		return errors.New("connection refused")
	}}
	s, _, _ := queued(p, 4, 4, series)

	rounds(s, 50)

	for _, n := range sizes {
		if n != 4 {
			t.Fatalf("a batch was split after a connection failure: %v", sizes)
		}
	}
}

func TestRetryAfterIsRespected(t *testing.T) {
	p := &picky{answer: func([]int64) error { return Later(errors.New("Cacti answered 503"), 10*time.Minute) }}
	db := store.NewMemory(0)
	s := New(p, db, Options{BatchSize: 1, FlushInterval: time.Hour, RetryInterval: time.Second})
	ctx := context.Background()

	// Sent directly, then from the cache
	for range 2 {
		s.add(ctx, m(1))

		if wait := time.Until(s.nextTry); wait < 9*time.Minute || wait > 10*time.Minute {
			t.Fatalf("waits %v, want the 10 minutes Cacti asked for", wait)
		}

		s.nextTry = time.Time{}
		s.drain(ctx)

		if wait := time.Until(s.nextTry); wait < 9*time.Minute {
			t.Fatalf("waits %v after a cached batch, want 10 minutes", wait)
		}

		s.nextTry = time.Time{}
	}
}
