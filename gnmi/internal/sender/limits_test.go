package sender

import (
	"bytes"
	"context"
	"errors"
	"log/slog"
	"strings"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// held returns the metrics and payload bytes of the batches a cache holds, leaving it empty.
func held(t *testing.T, c store.Cache) (metrics, size int) {
	t.Helper()

	for {
		b, err := c.Oldest(context.Background())
		if err != nil {
			t.Fatal(err)
		}

		if b == nil {
			return metrics, size
		}

		metrics += b.Metrics
		size += len(b.Payload)

		_ = c.Delete(context.Background(), b.ID)
	}
}

// lockedDB is a local database that takes and gives nothing.
type lockedDB struct{ store.Cache }

func (lockedDB) Push(context.Context, []byte, int) error { return errors.New("database gone") }
func (lockedDB) Count(context.Context) (int, error)      { return 0, errors.New("database gone") }
func (lockedDB) Oldest(context.Context) (*store.Batch, error) {
	return nil, errors.New("database gone")
}

func TestSenderBoundsTheBatchesHeldInMemoryByBytes(t *testing.T) {
	var logs bytes.Buffer

	s := New(&fakeCacti{down: true}, lockedDB{store.NewMemory(0)}, Options{BatchSize: 1, FlushInterval: time.Hour, RetryInterval: time.Hour,
		CacheMemoryMaxBytes: 1000, Logger: slog.New(slog.NewTextHandler(&logs, nil))})
	ctx := context.Background()

	for ts := int64(1); ts <= 100; ts++ {
		s.add(ctx, m(ts))
	}

	// The oldest are dropped, so the newest sample is still held
	last, _ := s.fallback.Oldest(ctx)
	if last == nil || strings.Contains(string(last.Payload), `"timestamp":1}`) {
		t.Fatalf("the oldest batch was kept: %+v", last)
	}

	n, size := held(t, s.fallback)

	if size > 1000 {
		t.Fatalf("memory holds %d bytes, more than the limit of 1000", size)
	}

	if st := s.Stats(); st.Dropped == 0 || int(st.Dropped)+n != 100 {
		t.Fatalf("%d held and %d counted as dropped, of 100", n, st.Dropped)
	}

	if got := strings.Count(logs.String(), "beyond the cache limits"); got != 1 {
		t.Fatalf("the drops were logged %d times, want once a minute", got)
	}
}

func TestSenderCountsMetricsDroppedByTheRowAndAgeLimits(t *testing.T) {
	db := store.NewMemory(0)
	s := New(&fakeCacti{down: true}, db, Options{BatchSize: 2, FlushInterval: time.Hour, RetryInterval: time.Hour, CacheMaxRows: 3})
	ctx := context.Background()

	for ts := int64(1); ts <= 10; ts++ {
		s.add(ctx, m(ts))
	}

	s.trim(ctx)

	if st := s.Stats(); st.Dropped != 4 {
		t.Fatalf("counted %d dropped metrics, want the 4 of the 2 batches beyond the limit", st.Dropped)
	}
}
