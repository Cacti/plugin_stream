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
	"sort"
	"testing"
	"time"
)

func refuseWhen(refused func(ts []int64) bool) func([]int64) error {
	return func(ts []int64) error {
		if refused(ts) {
			return Refused(errors.New("Cacti answered 413"))
		}

		return nil
	}
}

func ordered(t *testing.T, got []int64) {
	t.Helper()

	if !sort.SliceIsSorted(got, func(i, j int) bool { return got[i] < got[j] }) {
		t.Fatalf("delivered out of order: %v", got)
	}
}

func TestABatchTooLargeIsSentInParts(t *testing.T) {
	p := &picky{answer: refuseWhen(func(ts []int64) bool { return len(ts) > 3 })}
	s, db, _ := queued(p, 8, 24, m)

	rounds(s, 5)
	check(t, s, db, p, upTo(24), 0)
	ordered(t, p.taken)
}

func TestOnlyTheMetricStillRefusedAloneIsDropped(t *testing.T) {
	for _, bad := range []int64{1, 6, 8} {
		p := &picky{answer: refuseWhen(func(ts []int64) bool {
			for _, v := range ts {
				if v == bad {
					return true
				}
			}

			return false
		})}
		s, db, _ := queued(p, 8, 16, m)

		rounds(s, 5)
		check(t, s, db, p, upTo(16, bad), 1)
		ordered(t, p.taken)
	}
}

func TestEveryMetricRefusedCostsAboutOneSendEach(t *testing.T) {
	p := &picky{answer: refuseWhen(func([]int64) bool { return true })}
	s, db, _ := queued(p, 64, 64, series)

	rounds(s, 20)
	check(t, s, db, p, nil, 64)

	if p.posts > 80 {
		t.Fatalf("%d posts for 64 refused metrics", p.posts)
	}
}

func TestABatchRefusedWhenFirstSentIsSplitAtOnce(t *testing.T) {
	p := &picky{answer: refuseWhen(func(ts []int64) bool { return len(ts) > 2 })}
	s := New(p, nil, Options{BatchSize: 8, FlushInterval: time.Hour, RetryInterval: time.Hour})

	for ts := int64(1); ts <= 8; ts++ {
		s.add(context.Background(), m(ts))
	}

	if len(p.taken) != 8 || s.Stats().Dropped != 0 {
		t.Fatalf("delivered %v, counted %+v; want all 8 without waiting", p.taken, s.Stats())
	}

	ordered(t, p.taken)
}
