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
	"io"
	"net"
	"sync/atomic"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
)

// startCuttable forwards to a device until cut, after which it passes nothing
// on and closes nothing, as a device that lost power or a firewall that
// forgot the connection does.
func startCuttable(t *testing.T, port int) (int, *atomic.Bool) {
	t.Helper()

	lis, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = lis.Close() })

	cut := &atomic.Bool{}

	forward := func(dst io.Writer, src io.Reader) {
		buf := make([]byte, 32<<10)

		for {
			n, err := src.Read(buf)
			if n > 0 && !cut.Load() {
				_, _ = dst.Write(buf[:n])
			}

			if err != nil {
				return
			}
		}
	}

	go func() {
		for {
			client, err := lis.Accept()
			if err != nil {
				return
			}

			device, err := net.Dial("tcp", (&net.TCPAddr{IP: net.IPv4(127, 0, 0, 1), Port: port}).String())
			if err != nil {
				return
			}

			t.Cleanup(func() { _, _ = client.Close(), device.Close() })

			go forward(device, client)
			go forward(client, device)
		}
	}()

	return lis.Addr().(*net.TCPAddr).Port, cut
}

func TestManagerNoticesADeviceThatVanished(t *testing.T) {
	_, port := startDevice(t)
	proxy, cut := startCuttable(t, port)

	out := make(chan metric.Metric, 10000)

	// 10 seconds is the shortest gRPC pings at
	m := NewManager(out, Options{KeepaliveTime: 10 * time.Second, KeepaliveTimeout: time.Second, StopGrace: 100 * time.Millisecond})
	defer m.StopAll()

	m.Reconcile([]Target{{
		ID: 1, Name: "router1", Address: "127.0.0.1", Port: proxy, TLS: "insecure", Encoding: "proto", Mode: "sample", SampleInterval: 10, State: StateActive,
		Classes: []Class{{Class: "ifcounters", Path: "/interfaces/interface/state/counters"}},
	}})

	select {
	case <-out:
	case <-time.After(5 * time.Second):
		t.Fatal("no metric arrived")
	}

	cut.Store(true)

	for deadline := time.Now().Add(20 * time.Second); time.Now().Before(deadline); time.Sleep(100 * time.Millisecond) {
		if s := m.Statuses(); len(s) == 1 && s[0].Status != StatusStreaming {
			return
		}
	}

	t.Fatal("the device still counts as streaming 20 seconds after it vanished")
}
