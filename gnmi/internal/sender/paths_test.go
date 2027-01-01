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
	"errors"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

func TestAGatewayDisabledWhileABatchIsSplitDropsOnlyWhatIsLeft(t *testing.T) {
	taken := 0
	p := &picky{answer: func(ts []int64) error {
		switch {
		case len(ts) > 2:
			return Refused(errors.New("Cacti answered 413"))
		case taken > 0:
			return Permanent(errors.New("this gateway is disabled"))
		}

		taken++

		return nil
	}}
	s, db, _ := queued(p, 4, 4, m)

	rounds(s, 3)
	check(t, s, db, p, []int64{1, 2}, 2)
}

func TestAMetricCactiCannotStoreWaitsWhileThereIsNoOtherToTryCactiWith(t *testing.T) {
	p := &picky{answer: failFor(1)}
	s, db, _ := queued(p, 1, 1, m)

	rounds(s, 50)

	if n, _ := db.Count(context.Background()); n != 1 || s.Stats().Dropped != 0 {
		t.Fatalf("%d batches held, %+v; want the metric kept", n, s.Stats())
	}
}

func TestTheOtherMetricMayComeFromTheOtherCache(t *testing.T) {
	// The oldest batch is in memory or in the local database, the next in the other
	for _, inMemory := range []bool{false, true} {
		p := &picky{answer: failFor(1)}
		db := store.NewMemory(0)
		s := New(p, db, Options{BatchSize: 1, FlushInterval: time.Hour, RetryInterval: time.Hour})
		first, second := db, s.fallback

		if inMemory {
			first, second = second, first
		}

		_ = first.Push(context.Background(), batchOf(m(1)), 1)
		time.Sleep(time.Millisecond)
		_ = second.Push(context.Background(), batchOf(m(2)), 1)

		rounds(s, 10)

		if len(p.taken) != 1 || p.taken[0] != 2 || s.Stats().Dropped != 1 {
			t.Fatalf("in memory %v: delivered %v, %+v", inMemory, p.taken, s.Stats())
		}
	}
}

// refusing answers every batch the same way, without reading it.
type refusing struct{ err error }

func (r refusing) Post(context.Context, []byte) error { return r.err }

func TestABatchThatCannotBeReadIsDroppedOnlyWhenRefused(t *testing.T) {
	for _, c := range []struct {
		err  error
		kept int
	}{
		{Refused(errors.New("Cacti answered 400")), 0},
		{Failed(errors.New("Cacti answered 500"), false), 1},
	} {
		db := store.NewMemory(0)
		s := New(refusing{c.err}, db, Options{FlushInterval: time.Hour, RetryInterval: time.Hour})
		_ = db.Push(context.Background(), []byte("junk"), 3)

		rounds(s, 5)

		if n, _ := db.Count(context.Background()); n != c.kept {
			t.Fatalf("%v: %d batches held, want %d", c.err, n, c.kept)
		}
	}
}
