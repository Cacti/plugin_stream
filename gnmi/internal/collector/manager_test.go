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
	"errors"
	"io"
	"net"
	"sync"
	"testing"
	"time"

	gpb "github.com/openconfig/gnmi/proto/gnmi"
	"google.golang.org/grpc"
	"google.golang.org/grpc/metadata"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
)

// fakeDevice is a gNMI target that streams a counter until the client ends
// the subscription, and records how it ended.
type fakeDevice struct {
	gpb.UnimplementedGNMIServer

	mu        sync.Mutex
	username  string
	password  string
	paths     []string
	active    int
	ended     int
	endedWith []error
}

func (f *fakeDevice) Subscribe(stream gpb.GNMI_SubscribeServer) error {
	req, err := stream.Recv()
	if err != nil {
		return err
	}

	md, _ := metadata.FromIncomingContext(stream.Context())

	f.mu.Lock()
	f.active++
	if v := md.Get("username"); len(v) > 0 {
		f.username = v[0]
	}
	if v := md.Get("password"); len(v) > 0 {
		f.password = v[0]
	}
	for _, s := range req.GetSubscribe().GetSubscription() {
		for _, e := range s.GetPath().GetElem() {
			f.paths = append(f.paths, e.GetName())
		}
	}
	f.mu.Unlock()

	// The client half-closing or cancelling the RPC ends the subscription
	recvDone := make(chan error, 1)
	go func() {
		_, err := stream.Recv()
		recvDone <- err
	}()

	ticker := time.NewTicker(20 * time.Millisecond)
	defer ticker.Stop()

	var counter uint64

	for {
		select {
		case err := <-recvDone:
			f.finish(err)

			return nil
		case <-stream.Context().Done():
			f.finish(stream.Context().Err())

			return nil
		case <-ticker.C:
			counter++

			err := stream.Send(&gpb.SubscribeResponse{Response: &gpb.SubscribeResponse_Update{Update: &gpb.Notification{
				Timestamp: time.Now().UnixNano(),
				Prefix:    &gpb.Path{Elem: elems("/interfaces/interface[name=Ethernet1]/state/counters")},
				Update:    []*gpb.Update{{Path: &gpb.Path{Elem: elems("/in-octets")}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: counter}}}},
			}}})
			if err != nil {
				f.finish(err)

				return nil
			}
		}
	}
}

func (f *fakeDevice) finish(err error) {
	f.mu.Lock()
	defer f.mu.Unlock()

	f.active--
	f.ended++
	f.endedWith = append(f.endedWith, err)
}

func (f *fakeDevice) snapshot() (active, ended int) {
	f.mu.Lock()
	defer f.mu.Unlock()

	return f.active, f.ended
}

func startDevice(t *testing.T) (*fakeDevice, int) {
	t.Helper()

	lis, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}

	dev := &fakeDevice{}
	srv := grpc.NewServer()
	gpb.RegisterGNMIServer(srv, dev)

	go func() { _ = srv.Serve(lis) }()

	t.Cleanup(srv.Stop)

	return dev, lis.Addr().(*net.TCPAddr).Port
}

func waitFor(t *testing.T, what string, cond func() bool) {
	t.Helper()

	deadline := time.Now().Add(5 * time.Second)

	for time.Now().Before(deadline) {
		if cond() {
			return
		}

		time.Sleep(10 * time.Millisecond)
	}

	t.Fatalf("timed out waiting for %s", what)
}

func TestManagerStreamsAndStopsRemovedDevices(t *testing.T) {
	dev, port := startDevice(t)

	out := make(chan metric.Metric, 1000)
	m := NewManager(out, Options{MinBackoff: 50 * time.Millisecond, StopTimeout: 2 * time.Second})

	target := Target{
		ID: 7, Name: "router1", Address: "127.0.0.1", Port: port, Username: "cacti", Password: "s3cret",
		TLS: "insecure", Encoding: "proto", Mode: "sample", SampleInterval: 10, State: StateActive,
		Classes: []Class{{Class: "ifcounters", Path: "openconfig-interfaces:/interfaces/interface/state/counters"}},
	}

	if removed := m.Reconcile([]Target{target}); len(removed) != 0 {
		t.Fatalf("nothing should be removed yet: %v", removed)
	}

	select {
	case got := <-out:
		if got.Name != "ifcounters" || got.Tags["source"] != "router1" || got.Tags["name"] != "Ethernet1" {
			t.Fatalf("unexpected metric %+v", got)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("no metric arrived")
	}

	waitFor(t, "the streaming status", func() bool {
		s := m.Statuses()

		return len(s) == 1 && s[0].Status == StatusStreaming && s[0].Updates > 0
	})

	dev.mu.Lock()
	user, pass := dev.username, dev.password
	dev.mu.Unlock()

	if user != "cacti" || pass != "s3cret" {
		t.Fatalf("the device received credentials %q/%q", user, pass)
	}

	// An unchanged configuration keeps the same subscription
	m.Reconcile([]Target{target})

	if active, ended := dev.snapshot(); active != 1 || ended != 0 {
		t.Fatalf("an unchanged device was resubscribed: active %d ended %d", active, ended)
	}

	target.State = StateRemove
	removed := m.Reconcile([]Target{target})

	if len(removed) != 1 || removed[0] != 7 {
		t.Fatalf("removal not confirmed: %v", removed)
	}

	// The subscription has ended on the device by the time the removal is confirmed
	if active, ended := dev.snapshot(); active != 0 || ended != 1 {
		t.Fatalf("the device still streams after the removal was confirmed: active %d ended %d", active, ended)
	}

	// The gateway half-closed the stream, so the device ended the subscription itself rather than seeing it cancelled
	dev.mu.Lock()
	endedWith := dev.endedWith[0]
	dev.mu.Unlock()

	if !errors.Is(endedWith, io.EOF) {
		t.Fatalf("the device saw %v, want the client's half-close (EOF)", endedWith)
	}

	if m.Running(7) || len(m.Statuses()) != 0 {
		t.Fatal("a removed device is still tracked")
	}
}

func TestManagerDisablesAndResubscribesChangedDevices(t *testing.T) {
	dev, port := startDevice(t)

	out := make(chan metric.Metric, 1000)
	go func() {
		for range out {
		}
	}()

	m := NewManager(out, Options{MinBackoff: 50 * time.Millisecond})
	defer m.StopAll()

	target := Target{ID: 1, Name: "r1", Address: "127.0.0.1", Port: port, TLS: "insecure", State: StateActive, SampleInterval: 10,
		Classes: []Class{{Class: "ifcounters", Path: "/interfaces/interface/state/counters"}}}

	m.Reconcile([]Target{target})
	waitFor(t, "the first subscription", func() bool { a, _ := dev.snapshot(); return a == 1 })

	target.SampleInterval = 30
	m.Reconcile([]Target{target})
	waitFor(t, "the resubscription", func() bool { a, e := dev.snapshot(); return a == 1 && e == 1 })

	target.State = StateDisabled
	m.Reconcile([]Target{target})
	waitFor(t, "the disabled device to stop", func() bool { a, e := dev.snapshot(); return a == 0 && e == 2 })

	if s := m.Statuses(); len(s) != 1 || s[0].Status != StatusDisabled {
		t.Fatalf("unexpected statuses %v", s)
	}

	// A device no longer configured is stopped and forgotten
	target.State = StateActive
	m.Reconcile([]Target{target})
	waitFor(t, "the re-enabled device", func() bool { a, _ := dev.snapshot(); return a == 1 })

	m.Reconcile(nil)
	waitFor(t, "the unconfigured device to stop", func() bool { a, _ := dev.snapshot(); return a == 0 })

	if len(m.Statuses()) != 0 {
		t.Fatal("an unconfigured device is still tracked")
	}
}

// Cacti gives credentials only with a device to stream from, so a device
// comes back from Disabled with ones the gateway did not hold meanwhile.
func TestManagerSubscribesAnEnabledDeviceWithTheCredentialsItIsGiven(t *testing.T) {
	dev, port := startDevice(t)

	out := make(chan metric.Metric, 1000)
	go func() {
		for range out {
		}
	}()

	m := NewManager(out, Options{MinBackoff: 50 * time.Millisecond})
	defer m.StopAll()

	target := Target{ID: 1, Name: "r1", Address: "127.0.0.1", Port: port, TLS: "insecure", SampleInterval: 10,
		Classes: []Class{{Class: "ifcounters", Path: "/interfaces/interface/state/counters"}}}

	step := func(state, username, password string) {
		target.State, target.Username, target.Password = state, username, password
		m.Reconcile([]Target{target})
	}

	login := func() string {
		dev.mu.Lock()
		defer dev.mu.Unlock()

		return dev.username + "/" + dev.password
	}

	step(StateActive, "cacti", "first")
	waitFor(t, "the first subscription", func() bool { a, _ := dev.snapshot(); return a == 1 && login() == "cacti/first" })

	step(StateDisabled, "", "")
	waitFor(t, "the disabled device to stop", func() bool { a, e := dev.snapshot(); return a == 0 && e == 1 })

	step(StateActive, "cacti", "second")
	waitFor(t, "the subscription with the credentials given", func() bool { a, _ := dev.snapshot(); return a == 1 && login() == "cacti/second" })
}

func TestManagerReportsUnreachableDevicesAndProblems(t *testing.T) {
	lis, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}

	port := lis.Addr().(*net.TCPAddr).Port
	_ = lis.Close()

	m := NewManager(make(chan metric.Metric, 10), Options{MinBackoff: time.Hour})
	defer m.StopAll()

	m.Reconcile([]Target{
		{ID: 1, Name: "down", Address: "127.0.0.1", Port: port, TLS: "insecure", State: StateActive, Classes: []Class{{Class: "cpu", Path: "/system/cpus/cpu/state"}}},
		{ID: 2, Name: "locked", Address: "127.0.0.1", Port: port, State: StateActive, Problem: "the password was sealed to another key"},
	})

	waitFor(t, "the error status", func() bool {
		s := m.Statuses()

		return len(s) == 2 && s[0].Status == StatusError && s[0].Message != "" && s[1].Status == StatusError && s[1].Message == "the password was sealed to another key"
	})

	if m.Running(2) {
		t.Fatal("a device with a problem must not be dialed")
	}
}

func TestStopTimesOutOnAStuckSession(t *testing.T) {
	m := NewManager(make(chan metric.Metric), Options{StopTimeout: 50 * time.Millisecond})

	s := &session{target: Target{Name: "stuck"}, cancel: func() {}, done: make(chan struct{})}

	start := time.Now()
	m.stop(s)

	if time.Since(start) > time.Second {
		t.Fatal("stop waited past its timeout")
	}
}
