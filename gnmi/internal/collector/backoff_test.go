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

package collector

import (
	"net"
	"sync/atomic"
	"testing"
	"time"

	gpb "github.com/openconfig/gnmi/proto/gnmi"
	"google.golang.org/grpc"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
)

// flappingDevice sends one update after lived, then ends the subscription.
type flappingDevice struct {
	gpb.UnimplementedGNMIServer

	lived      time.Duration
	subscribed atomic.Int64
}

func (f *flappingDevice) Subscribe(stream gpb.GNMI_SubscribeServer) error {
	if _, err := stream.Recv(); err != nil {
		return err
	}

	f.subscribed.Add(1)

	if err := stream.Send(&gpb.SubscribeResponse{Response: &gpb.SubscribeResponse_Update{Update: &gpb.Notification{}}}); err != nil {
		return err
	}

	time.Sleep(f.lived)

	return nil
}

// reconnects counts the subscriptions a device that always drops them sees in two seconds.
func reconnects(t *testing.T, dev *flappingDevice, opts Options) int64 {
	t.Helper()

	lis, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}

	srv := grpc.NewServer()
	gpb.RegisterGNMIServer(srv, dev)

	go func() { _ = srv.Serve(lis) }()

	defer srv.Stop()

	m := NewManager(make(chan metric.Metric, 1000), opts)
	m.Reconcile([]Target{{
		ID: 1, Name: "r1", Address: "127.0.0.1", Port: lis.Addr().(*net.TCPAddr).Port, TLS: "insecure", State: StateActive,
		Classes: []Class{{Class: "ifcounters", Path: "/interfaces/interface/state/counters"}},
	}})

	time.Sleep(2 * time.Second)

	n := dev.subscribed.Load()

	m.StopAll()

	return n
}

func TestReconnectsBackOffFromADeviceThatDropsEveryStream(t *testing.T) {
	// Waits of 100, 200, 400, 800 and 1600ms, each at least half of that
	if n := reconnects(t, &flappingDevice{}, Options{MinBackoff: 100 * time.Millisecond, StopGrace: time.Millisecond}); n < 2 || n > 7 {
		t.Fatalf("%d subscriptions in 2 seconds, want a growing wait between them", n)
	}
}

func TestReconnectsStartOverAfterAStreamThatLasted(t *testing.T) {
	dev := &flappingDevice{lived: 20 * time.Millisecond}
	if n := reconnects(t, dev, Options{MinBackoff: 100 * time.Millisecond, StableAfter: 10 * time.Millisecond, StopGrace: time.Millisecond}); n < 10 {
		t.Fatalf("%d subscriptions in 2 seconds, want the shortest wait after streams that lasted", n)
	}
}

func TestJitterSpreadsAWaitWithoutLengtheningIt(t *testing.T) {
	seen := map[time.Duration]bool{}

	for range 100 {
		d := jitter(time.Minute)
		if d < 30*time.Second || d > time.Minute {
			t.Fatalf("jitter(1m) = %v", d)
		}

		seen[d] = true
	}

	if len(seen) < 2 {
		t.Fatal("every wait is the same")
	}
}
