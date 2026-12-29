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
	"fmt"
	"log/slog"
	"runtime"
	"strings"
	"testing"
	"time"

	gpb "github.com/openconfig/gnmi/proto/gnmi"
)

func TestParsePathKeepsSlashesInKeys(t *testing.T) {
	p, err := ParsePath("openconfig-interfaces:/interfaces/interface[name=Ethernet1/1]/state/counters")
	if err != nil {
		t.Fatal(err)
	}

	if got := len(p.Elem); got != 4 {
		t.Fatalf("got %d elements, want 4", got)
	}

	if p.Elem[1].Name != "interface" || p.Elem[1].Key["name"] != "Ethernet1/1" {
		t.Fatalf("unexpected element %v", p.Elem[1])
	}

	for _, bad := range []string{"interfaces", "/a[b=c", "/a]b", "/a[b]"} {
		if _, err := ParsePath(bad); err == nil {
			t.Errorf("ParsePath(%q) succeeded", bad)
		}
	}
}

func elems(path string) []*gpb.PathElem {
	p, err := ParsePath(path)
	if err != nil {
		panic(err)
	}

	return p.Elem
}

func TestConvertNamesFieldsAndTagsAsTelegraf(t *testing.T) {
	c, err := NewConverter("router1", []Class{
		{Class: "ifcounters", Path: "openconfig-interfaces:/interfaces/interface/state/counters"},
		{Class: "cpu", Path: "openconfig-system:/system/cpus/cpu/state"},
	})
	if err != nil {
		t.Fatal(err)
	}

	n := &gpb.Notification{
		Timestamp: int64(1700000000 * time.Second),
		Prefix:    &gpb.Path{Elem: elems("/interfaces/interface[name=Ethernet1]/state/counters")},
		Update: []*gpb.Update{
			{Path: &gpb.Path{Elem: elems("/in-octets")}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: 18446744073709551615}}},
			{Path: &gpb.Path{Elem: elems("/out-octets")}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: 5}}},
		},
	}

	got := c.Convert(n, time.Now())
	if len(got) != 1 {
		t.Fatalf("got %d metrics, want 1: %v", len(got), got)
	}

	m := got[0]
	if m.Name != "ifcounters" || m.Timestamp != 1700000000 {
		t.Fatalf("unexpected metric %+v", m)
	}

	if m.Tags["source"] != "router1" || m.Tags["name"] != "Ethernet1" || m.Tags["path"] != "openconfig-interfaces:/interfaces/interface/state/counters" {
		t.Fatalf("unexpected tags %v", m.Tags)
	}

	if m.Fields["in_octets"] != uint64(18446744073709551615) || m.Fields["out_octets"] != uint64(5) {
		t.Fatalf("unexpected fields %v", m.Fields)
	}

	cpu := c.Convert(&gpb.Notification{Update: []*gpb.Update{{
		Path: &gpb.Path{Elem: elems("/system/cpus/cpu[index=ALL]/state/total/instant")},
		Val:  &gpb.TypedValue{Value: &gpb.TypedValue_DecimalVal{DecimalVal: &gpb.Decimal64{Digits: 1234, Precision: 2}}}, //nolint:staticcheck // devices still send it
	}}}, time.Unix(1, 0))

	if len(cpu) != 1 || cpu[0].Name != "cpu" || cpu[0].Fields["total/instant"] != 12.34 || cpu[0].Tags["index"] != "ALL" || cpu[0].Timestamp != 1 {
		t.Fatalf("unexpected cpu metric %+v", cpu)
	}
}

func TestConvertFlattensJSONAndSkipsUnknownPaths(t *testing.T) {
	c, err := NewConverter("sw1", []Class{{Class: "memory", Path: "/system/memory/state"}})
	if err != nil {
		t.Fatal(err)
	}

	got := c.Convert(&gpb.Notification{Update: []*gpb.Update{
		{
			Path: &gpb.Path{Elem: elems("/system/memory/state")},
			Val:  &gpb.TypedValue{Value: &gpb.TypedValue_JsonIetfVal{JsonIetfVal: []byte(`{"openconfig-system:physical":"17179869184","used":12,"free":1.5,"up":true}`)}},
		},
		{
			Path: &gpb.Path{Elem: elems("/system/state/hostname")},
			Val:  &gpb.TypedValue{Value: &gpb.TypedValue_StringVal{StringVal: "sw1"}},
		},
	}}, time.Unix(1, 0))

	if len(got) != 1 {
		t.Fatalf("got %d metrics, want 1", len(got))
	}

	f := got[0].Fields
	if f["state/physical"] != nil {
		t.Fatalf("a whole-container update must use names relative to the subscription: %v", f)
	}

	if f["physical"] != "17179869184" || f["used"] != int64(12) || f["free"] != 1.5 || f["up"] != 1 {
		t.Fatalf("unexpected fields %v", f)
	}
}

func TestConvertKeepsRepeatedKeysApart(t *testing.T) {
	c, err := NewConverter("r1", []Class{{Class: "bgp_neighbor", Path: "/network-instances/network-instance/protocols/protocol/bgp/neighbors/neighbor/state"}})
	if err != nil {
		t.Fatal(err)
	}

	got := c.Convert(&gpb.Notification{Update: []*gpb.Update{{
		Path: &gpb.Path{Elem: elems("/network-instances/network-instance[name=default]/protocols/protocol[identifier=BGP][name=BGP]/bgp/neighbors/neighbor[neighbor-address=10.0.0.1]/state/messages/received/UPDATE")},
		Val:  &gpb.TypedValue{Value: &gpb.TypedValue_IntVal{IntVal: 7}},
	}}}, time.Unix(1, 0))

	if len(got) != 1 {
		t.Fatalf("got %d metrics", len(got))
	}

	tags := got[0].Tags
	if tags["name"] != "default" || tags["protocol/name"] != "BGP" || tags["neighbor_address"] != "10.0.0.1" || tags["identifier"] != "BGP" {
		t.Fatalf("unexpected tags %v", tags)
	}

	if got[0].Fields["messages/received/UPDATE"] != int64(7) {
		t.Fatalf("unexpected fields %v", got[0].Fields)
	}
}

func TestSubscribeRequest(t *testing.T) {
	req, err := SubscribeRequest(Target{Origin: "openconfig", Encoding: "json_ietf", Mode: "sample", SampleInterval: 30, Classes: []Class{{Class: "cpu", Path: "openconfig-system:/system/cpus/cpu/state"}}})
	if err != nil {
		t.Fatal(err)
	}

	list := req.GetSubscribe()
	if list.GetMode() != gpb.SubscriptionList_STREAM || list.GetEncoding() != gpb.Encoding_JSON_IETF || list.GetPrefix().GetOrigin() != "openconfig" {
		t.Fatalf("unexpected list %v", list)
	}

	sub := list.GetSubscription()[0]
	if sub.GetSampleInterval() != uint64(30*time.Second) || sub.GetMode() != gpb.SubscriptionMode_SAMPLE || sub.GetPath().GetElem()[0].GetName() != "system" {
		t.Fatalf("unexpected subscription %v", sub)
	}

	if _, err := SubscribeRequest(Target{}); err == nil {
		t.Fatal("a device without classes must not subscribe")
	}
}

func TestConvertTellsKeyedSubscriptionsApart(t *testing.T) {
	c, err := NewConverter("r1", []Class{
		{Class: "uplink", Path: "/interfaces/interface[name=eth1]/state/counters"},
		{Class: "downlink", Path: "/interfaces/interface[name=eth2]/state/counters"},
		{Class: "ifcounters", Path: "/interfaces/interface[name=*]/state/counters"},
	})
	if err != nil {
		t.Fatal(err)
	}

	classOf := func(name string) string {
		out := c.Convert(&gpb.Notification{Update: []*gpb.Update{{
			Path: &gpb.Path{Elem: []*gpb.PathElem{{Name: "interfaces"}, {Name: "interface", Key: map[string]string{"name": name}}, {Name: "state"}, {Name: "counters"}, {Name: "in-octets"}}},
			Val:  &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: 1}},
		}}}, time.Unix(1, 0))

		if len(out) != 1 {
			return ""
		}

		return out[0].Name
	}

	if got := classOf("eth1"); got != "uplink" {
		t.Fatalf("eth1 went to %q", got)
	}

	if got := classOf("eth2"); got != "downlink" {
		t.Fatalf("eth2 went to %q", got)
	}

	if got := classOf("eth3"); got != "ifcounters" {
		t.Fatalf("eth3 went to %q", got)
	}
}

func TestConvertTakesARootUpdateWithoutAPath(t *testing.T) {
	c, err := NewConverter("r1", []Class{{Class: "everything", Path: "/"}})
	if err != nil {
		t.Fatal(err)
	}

	out := c.Convert(&gpb.Notification{Update: []*gpb.Update{
		{Path: &gpb.Path{}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_JsonIetfVal{JsonIetfVal: []byte(`{"system":{"uptime":5}}`)}}},
		{Path: &gpb.Path{}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: 7}}},
	}}, time.Unix(1, 0))

	if len(out) != 1 || out[0].Fields["system/uptime"] == nil || len(out[0].Fields) != 1 {
		t.Fatalf("unexpected metrics %+v", out)
	}
}

func TestConvertMakesAMetricOfEachEntryOfAJSONList(t *testing.T) {
	c, err := NewConverter("r1", []Class{{Class: "everything", Path: "/"}})
	if err != nil {
		t.Fatal(err)
	}

	out := c.Convert(&gpb.Notification{Update: []*gpb.Update{{
		Path: &gpb.Path{},
		Val: &gpb.TypedValue{Value: &gpb.TypedValue_JsonIetfVal{JsonIetfVal: []byte(`{"interfaces":{"interface":[
			{"name":"eth1","state":{"counters":{"in-octets":10}}},
			{"name":"eth2","state":{"counters":{"in-octets":20}},"subinterfaces":{"subinterface":[{"index":0,"state":{"counters":{"in-octets":5}}}]}}
		]}}`)}},
	}}}, time.Unix(1, 0))

	got := map[string]interface{}{}
	for _, mt := range out {
		key := mt.Tags["name"] + "|" + mt.Tags["index"]
		for f, v := range mt.Fields {
			got[key+"|"+f] = v
		}
	}

	want := map[string]interface{}{
		"eth1||interfaces/interface/state/counters/in_octets":                             int64(10),
		"eth2||interfaces/interface/state/counters/in_octets":                             int64(20),
		"eth2|0|interfaces/interface/subinterfaces/subinterface/state/counters/in_octets": int64(5),
	}

	if len(got) != len(want) {
		t.Fatalf("got %v, want %v", got, want)
	}

	for k, v := range want {
		if got[k] != v {
			t.Fatalf("got %v, want %v", got, want)
		}
	}
}

func TestConvertKeepsTheNumbersOfAFlatJSONListEntryAsFields(t *testing.T) {
	c, err := NewConverter("r1", []Class{{Class: "ports", Path: "/ports"}})
	if err != nil {
		t.Fatal(err)
	}

	out := c.Convert(&gpb.Notification{Update: []*gpb.Update{{
		Path: &gpb.Path{Elem: []*gpb.PathElem{{Name: "ports"}}},
		Val:  &gpb.TypedValue{Value: &gpb.TypedValue_JsonIetfVal{JsonIetfVal: []byte(`{"port":[{"name":"eth1","rx-bytes":10},{"name":"eth2","rx-bytes":20}]}`)}},
	}}}, time.Unix(1, 0))

	if len(out) != 2 {
		t.Fatalf("got %+v", out)
	}

	for _, mt := range out {
		want := map[string]int64{"eth1": 10, "eth2": 20}[mt.Tags["name"]]
		if mt.Fields["port/rx_bytes"] != want || mt.Tags["rx_bytes"] != "" {
			t.Fatalf("got %+v", mt)
		}
	}
}

func TestHashIgnoresHowThePasswordWasSealed(t *testing.T) {
	a := Target{ID: 1, Name: "r1", Password: "same", SealedPassword: "rsa-oaep:one"}
	b := Target{ID: 1, Name: "r1", Password: "same", SealedPassword: "rsa-oaep:two", Secret: "same"}
	c := Target{ID: 1, Name: "r1", Password: "changed", SealedPassword: "rsa-oaep:one"}

	if a.Hash() != b.Hash() {
		t.Fatal("sealing the same password again must not restart the device")
	}

	if a.Hash() == c.Hash() {
		t.Fatal("a new password must restart the device")
	}
}

// jsonNote is a notification whose update of /a holds a JSON value.
func jsonNote(raw string) *gpb.Notification {
	return &gpb.Notification{Update: []*gpb.Update{{
		Path: &gpb.Path{Elem: elems("/a")},
		Val:  &gpb.TypedValue{Value: &gpb.TypedValue_JsonIetfVal{JsonIetfVal: []byte(raw)}},
	}}}
}

// jsonList is a list of n entries, each with a key and a counter.
func jsonList(n int) string {
	entries := make([]string, n)
	for i := range entries {
		entries[i] = fmt.Sprintf(`{"k":"%d","s":{"v":%d}}`, i, i)
	}

	return `{"l":[` + strings.Join(entries, ",") + `]}`
}

// convertMeasured converts a notification and returns the memory allocated, in MiB.
func convertMeasured(t *testing.T, c *Converter, n *gpb.Notification) (metrics int, allocated uint64) {
	t.Helper()

	var before, after runtime.MemStats

	runtime.ReadMemStats(&before)
	out := c.Convert(n, time.Unix(1, 0))
	runtime.ReadMemStats(&after)

	return len(out), (after.TotalAlloc - before.TotalAlloc) >> 20
}

func TestConvertBoundsWhatOneNotificationBecomes(t *testing.T) {
	// Every list nested in an entry of another carries the keys of all entries above it
	nested := `{"s":{"v":1}}` + strings.Repeat(`]}`, 2000)
	for i := 0; i < 2000; i++ {
		nested = fmt.Sprintf(`{"s":{"v":1},"k%d":"x","l":[`, i) + nested
	}

	long := strings.Repeat("x", 100000)

	// The path elements and keys of a prefix are repeated in each of its updates
	prefixed := &gpb.Notification{Prefix: &gpb.Path{Elem: elems("/a")}}
	for i := 0; i < 3000; i++ {
		prefixed.Prefix.Elem = append(prefixed.Prefix.Elem, &gpb.PathElem{Name: "b", Key: map[string]string{fmt.Sprintf("k%d", i): "x"}})
		prefixed.Update = append(prefixed.Update, &gpb.Update{Path: &gpb.Path{Elem: []*gpb.PathElem{{Name: "v", Key: map[string]string{"i": fmt.Sprint(i)}}}}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_IntVal{IntVal: 1}}})
	}

	for name, n := range map[string]*gpb.Notification{
		"nested lists":              jsonNote(nested),
		"a long key above a list":   jsonNote(`{"o":[{"k":"` + long + `","c":` + jsonList(5000) + `}]}`),
		"a long name above members": jsonNote(`{"` + long + `":{` + strings.TrimSuffix(manyMembers(5000), ",") + `}}`),
		"many keys in the prefix":   prefixed,
	} {
		c, err := NewConverter("r1", []Class{{Class: "x", Path: "/a"}})
		if err != nil {
			t.Fatal(err)
		}

		metrics, allocated := convertMeasured(t, c, n)

		if allocated > 200 {
			t.Errorf("%s: %d metrics took %d MiB", name, metrics, allocated)
		}

		if c.Dropped() == 0 {
			t.Errorf("%s: nothing was counted as dropped", name)
		}
	}
}

// manyMembers is n JSON object members, each followed by a comma.
func manyMembers(n int) string {
	var b strings.Builder
	for i := 0; i < n; i++ {
		fmt.Fprintf(&b, `"m%d":1,`, i)
	}

	return b.String()
}

func TestConvertKeepsLargeOpenConfigData(t *testing.T) {
	// A BGP table sent whole: 13 levels deep, 2000 neighbors of 4 address families
	var neighbors []string

	for i := 0; i < 2000; i++ {
		var families []string
		for _, f := range []string{"IPV4_UNICAST", "IPV6_UNICAST", "L3VPN_IPV4_UNICAST", "L2VPN_EVPN"} {
			families = append(families, `{"afi-safi-name":"openconfig-bgp-types:`+f+`","state":{"prefixes":{"received":"10","sent":"20","installed":"30"}}}`)
		}

		neighbors = append(neighbors, fmt.Sprintf(`{"neighbor-address":"2001:db8::%x","state":{"description":"peer %d"},"afi-safis":{"afi-safi":[%s]}}`, i, i, strings.Join(families, ",")))
	}

	raw := `{"network-instances":{"network-instance":[{"name":"default","protocols":{"protocol":[{"identifier":"BGP","name":"65000","bgp":{"neighbors":{"neighbor":[` + strings.Join(neighbors, ",") + `]}}}]}}]}}`

	c, err := NewConverter("r1", []Class{{Class: "x", Path: "/a"}})
	if err != nil {
		t.Fatal(err)
	}

	metrics, _ := convertMeasured(t, c, jsonNote(raw))

	if metrics != 10000 || c.Dropped() != 0 {
		t.Fatalf("%d bytes gave %d metrics and dropped %d, want 10000 and 0", len(raw), metrics, c.Dropped())
	}

	// A large list, and a notification with an update for each of many leaves
	if metrics, _ = convertMeasured(t, c, jsonNote(jsonList(20000))); metrics != 20000 || c.Dropped() != 0 {
		t.Fatalf("a list gave %d metrics and dropped %d", metrics, c.Dropped())
	}

	n := &gpb.Notification{}
	for i := 0; i < 50000; i++ {
		n.Update = append(n.Update, &gpb.Update{Path: &gpb.Path{Elem: elems(fmt.Sprintf("/a/interface[name=Ethernet%d]/state/counters/c%d", i/50, i%50))}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: 1}}})
	}

	if metrics, _ = convertMeasured(t, c, n); metrics != 1000 || c.Dropped() != 0 {
		t.Fatalf("single updates gave %d metrics and dropped %d", metrics, c.Dropped())
	}
}

// Every update repeats the prefix's keys, so many short updates under a long
// prefix are as much work as as many long ones, even when they become one metric.
func TestConvertBoundsTheWorkOfUpdatesUnderALongPrefix(t *testing.T) {
	c, err := NewConverter("r1", []Class{{Class: "x", Path: "/a"}})
	if err != nil {
		t.Fatal(err)
	}

	keys := map[string]string{}
	for i := 0; i < 400; i++ {
		keys[fmt.Sprintf("k%d", i)] = "x"
	}

	const updates = 20000

	n := &gpb.Notification{Prefix: &gpb.Path{Elem: []*gpb.PathElem{{Name: "a", Key: keys}}}}
	for i := 0; i < updates; i++ {
		n.Update = append(n.Update, &gpb.Update{Path: &gpb.Path{Elem: elems("/v")}, Val: &gpb.TypedValue{Value: &gpb.TypedValue_UintVal{UintVal: 1}}})
	}

	if metrics, _ := convertMeasured(t, c, n); metrics != 1 || c.Dropped() < updates/2 || c.Dropped() == updates {
		t.Fatalf("%d updates gave %d metrics and dropped %d", updates, metrics, c.Dropped())
	}
}

func TestDroppedValuesAreLoggedOnceAWhile(t *testing.T) {
	var log strings.Builder

	m := NewManager(nil, Options{Logger: slog.New(slog.NewTextHandler(&log, nil))})
	s := &session{target: Target{Name: "r1"}}
	now := time.Unix(1700000000, 0)

	m.reportDropped(s, 0, now)
	m.reportDropped(s, 3, now)
	m.reportDropped(s, 4, now.Add(time.Second))

	if got := strings.Count(log.String(), "\n"); got != 1 || !strings.Contains(log.String(), "dropped=3") {
		t.Fatalf("logged %d lines: %s", got, log.String())
	}

	m.reportDropped(s, 5, now.Add(dropLogInterval))

	if got := strings.Count(log.String(), "\n"); got != 2 || !strings.Contains(log.String(), "dropped=9") {
		t.Fatalf("logged %d lines: %s", got, log.String())
	}
}
