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
	"encoding/json"
	"math"
	"sort"
	"strconv"
	"strings"
	"time"

	gpb "github.com/openconfig/gnmi/proto/gnmi"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
)

// Limits on what one notification becomes.  A metric repeats the keys of the
// lists it is nested in, so a small message could otherwise grow without
// bound.  OpenConfig paths are at most about 20 elements deep, and a metric's
// tags a few hundred bytes; a message of gRPC's default limit of 4 MiB holding
// ordinary data stays well within the total.
const (
	// maxDepth is the most path elements and JSON levels a value may be under.
	maxDepth = 32
	// maxTagBytes is the most the tags of one metric may hold.
	maxTagBytes = 16 << 10
	// maxNotificationBytes is the most the names and tags of all metrics of one notification may hold, and, apart from
	// that, the paths of its updates with the prefix each of them repeats.
	maxNotificationBytes = 64 << 20

	// What a metric, a tag and a field take beside their text, roughly
	metricOverhead = 512
	tagOverhead    = 32
	fieldOverhead  = 16
)

// budget counts what the metrics of one notification hold, and what was left
// out as it would exceed the limits.
type budget struct {
	used    int
	dropped uint64
}

// take counts n more bytes, or a dropped value when they exceed the limit.
func (b *budget) take(n int) bool {
	if n > maxNotificationBytes-b.used {
		b.dropped++

		return false
	}

	b.used += n

	return true
}

// member names a member of a container, whose name starts with prefix.
func (b *budget) member(prefix, name string) (string, bool) {
	if !b.take(len(prefix) + len(name) + fieldOverhead) {
		return "", false
	}

	return prefix + normalize(name), true
}

// subscription is a class and the element names and keys of its path,
// which the paths of updates are matched against.  A key of "*", as in
// interface[name=*], matches any value.
type subscription struct {
	class   string
	tagPath string
	names   []string
	keys    []map[string]string
	keyed   int
}

// Converter turns gNMI notifications of one device into Telegraf metrics,
// named as Telegraf's gNMI input names them, so the Stream plugin's OpenConfig
// gNMI catalogue describes them: the class is the measurement, the leaf path
// relative to the subscription path is the field (dashes as underscores), and
// every path key is a tag, with the device name in source and the
// subscription path in path.
type Converter struct {
	source  string
	subs    []subscription
	dropped uint64
}

// Dropped is how many updates, list entries and values the last Convert left
// out, as they exceeded the limits on one notification.
func (c *Converter) Dropped() uint64 {
	return c.dropped
}

// NewConverter builds a converter for a device's subscriptions.
func NewConverter(source string, classes []Class) (*Converter, error) {
	c := &Converter{source: source}

	for _, cl := range classes {
		p, err := ParsePath(cl.Path)
		if err != nil {
			return nil, err
		}

		module, rest := SplitModule(cl.Path)
		tagPath := rest

		if module != "" {
			tagPath = module + ":" + rest
		}

		sub := subscription{class: cl.Class, tagPath: tagPath, names: elemNames(p.Elem)}

		for _, e := range p.Elem {
			keys := map[string]string{}

			for k, v := range e.GetKey() {
				if v != "*" {
					keys[k] = v
					sub.keyed++
				}
			}

			sub.keys = append(sub.keys, keys)
		}

		c.subs = append(c.subs, sub)
	}

	// The longest path first, so a class nested in another is found first, then the one selecting more keys
	sort.SliceStable(c.subs, func(i, j int) bool {
		if len(c.subs[i].names) != len(c.subs[j].names) {
			return len(c.subs[i].names) > len(c.subs[j].names)
		}

		return c.subs[i].keyed > c.subs[j].keyed
	})

	return c, nil
}

// match finds the subscription a path belongs to: its element names, and
// the key values its path selects.
func (c *Converter) match(names []string, elems []*gpb.PathElem) (subscription, bool) {
	for _, s := range c.subs {
		if len(names) < len(s.names) {
			continue
		}

		ok := true

		for i, n := range s.names {
			if names[i] != n {
				ok = false

				break
			}

			for k, v := range s.keys[i] {
				if elems[i].GetKey()[k] != v {
					ok = false

					break
				}
			}

			if !ok {
				break
			}
		}

		if ok {
			return s, true
		}
	}

	return subscription{}, false
}

// Convert turns a notification into metrics, one per class, tags and time.
func (c *Converter) Convert(n *gpb.Notification, now time.Time) []metric.Metric {
	ts := now.Unix()
	if n.GetTimestamp() > 0 {
		ts = n.GetTimestamp() / int64(time.Second)
	}

	b, paths := &budget{}, &budget{}
	defer func() { c.dropped = b.dropped + paths.dropped }()

	prefix := n.GetPrefix().GetElem()
	prefixBytes := pathBytes(prefix)
	grouped := map[string]*metric.Metric{}
	var order []string

	for _, u := range n.GetUpdate() {
		path := u.GetPath().GetElem()

		size := prefixBytes + pathBytes(path)

		if len(prefix)+len(path) > maxDepth || size > maxTagBytes {
			b.dropped++

			continue
		}

		// Reading an update costs its whole path, also when it adds only a field to a metric
		if !paths.take(size) {
			continue
		}

		elems := append(append([]*gpb.PathElem{}, prefix...), path...)
		names := elemNames(elems)

		sub, ok := c.match(names, elems)
		if !ok {
			continue
		}

		tags := map[string]string{"source": c.source, "path": sub.tagPath}

		for _, e := range elems {
			keys := make([]string, 0, len(e.GetKey()))
			for k := range e.GetKey() {
				keys = append(keys, k)
			}

			sort.Strings(keys)

			for _, k := range keys {
				tag := normalize(k)

				// A repeated key, such as the name of a network instance and of a protocol, is kept under its element
				if _, taken := tags[tag]; taken {
					tag = normalize(e.GetName()) + "/" + tag
				}

				tags[tag] = e.GetKey()[k]
			}
		}

		// A container sent whole at the subscription path has its members named from there
		rel := names[len(sub.names):]
		parts := make([]string, len(rel))

		for i, r := range rel {
			parts[i] = normalize(r)
		}

		prefix := strings.Join(parts, "/")
		field := prefix

		// A root subscription's update may have no path at all; only a container's members can be named then
		if field == "" && len(names) > 0 {
			field = normalize(names[len(names)-1])
		}

		if !b.take(len(field) + fieldOverhead) {
			continue
		}

		fields := map[string]interface{}{}
		var entries []listEntry

		addValue(fields, field, prefix, u.GetVal(), tags, &entries, b, len(elems))
		delete(fields, "")

		// The entries of a list sent as JSON are metrics of their own, tagged by their keys
		groups := append([]listEntry{{tags: tags, fields: fields}}, entries...)

		for i, g := range groups {
			if len(g.fields) == 0 {
				continue
			}

			key := groupKey(sub.class, g.tags)
			m, ok := grouped[key]

			if !ok {
				// The entries of lists were counted as they were read
				if i == 0 && !b.take(metricOverhead+tagBytes(g.tags)) {
					continue
				}

				m = &metric.Metric{Name: sub.class, Tags: g.tags, Fields: map[string]interface{}{}, Timestamp: ts}
				grouped[key] = m
				order = append(order, key)
			}

			for k, v := range g.fields {
				m.Fields[k] = v
			}
		}
	}

	out := make([]metric.Metric, 0, len(order))
	for _, k := range order {
		out = append(out, *grouped[k])
	}

	return out
}

// pathBytes is what the names and keys of path elements hold.
func pathBytes(elems []*gpb.PathElem) int {
	n := 0

	for _, e := range elems {
		n += len(e.GetName()) + tagBytes(e.GetKey())
	}

	return n
}

// tagBytes is what tags hold.
func tagBytes(tags map[string]string) int {
	n := 0

	for k, v := range tags {
		n += len(k) + len(v) + tagOverhead
	}

	return n
}

// groupKey identifies a metric by its class and tags.
func groupKey(class string, tags map[string]string) string {
	keys := make([]string, 0, len(tags))
	for k := range tags {
		keys = append(keys, k)
	}

	sort.Strings(keys)

	var b strings.Builder
	b.WriteString(class)

	for _, k := range keys {
		b.WriteString("\x00" + k + "=" + tags[k])
	}

	return b.String()
}

// listEntry is an entry of a YANG list sent as JSON: its keys as tags and
// its leaves as fields.
type listEntry struct {
	tags   map[string]string
	fields map[string]interface{}
}

// addValue stores a typed value under a field, decoding JSON values into
// one field per leaf, and the entries of JSON lists into entries.  depth is
// the number of path elements above the value.
func addValue(fields map[string]interface{}, field, prefix string, v *gpb.TypedValue, tags map[string]string, entries *[]listEntry, b *budget, depth int) {
	switch val := v.GetValue().(type) {
	case *gpb.TypedValue_IntVal:
		fields[field] = val.IntVal
	case *gpb.TypedValue_UintVal:
		fields[field] = val.UintVal
	case *gpb.TypedValue_DoubleVal:
		addFloat(fields, field, val.DoubleVal)
	case *gpb.TypedValue_FloatVal: //nolint:staticcheck // older devices still send it
		addFloat(fields, field, float64(val.FloatVal))
	case *gpb.TypedValue_DecimalVal: //nolint:staticcheck // older devices still send it
		addFloat(fields, field, float64(val.DecimalVal.GetDigits())/math.Pow10(int(val.DecimalVal.GetPrecision())))
	case *gpb.TypedValue_BoolVal:
		if val.BoolVal {
			fields[field] = 1
		} else {
			fields[field] = 0
		}
	case *gpb.TypedValue_StringVal:
		fields[field] = val.StringVal
	case *gpb.TypedValue_AsciiVal:
		fields[field] = val.AsciiVal
	case *gpb.TypedValue_JsonIetfVal:
		addJSON(fields, field, prefix, val.JsonIetfVal, tags, entries, b, depth)
	case *gpb.TypedValue_JsonVal:
		addJSON(fields, field, prefix, val.JsonVal, tags, entries, b, depth)
	}
}

// addFloat stores a float, leaving out values JSON cannot carry.
func addFloat(fields map[string]interface{}, field string, f float64) {
	if !math.IsNaN(f) && !math.IsInf(f, 0) {
		fields[field] = f
	}
}

// addJSON decodes a JSON value and stores its leaves: a container's members
// under prefix, a single value under field.
func addJSON(fields map[string]interface{}, field, prefix string, raw []byte, tags map[string]string, entries *[]listEntry, b *budget, depth int) {
	var decoded interface{}

	dec := json.NewDecoder(strings.NewReader(string(raw)))
	dec.UseNumber()

	if err := dec.Decode(&decoded); err != nil {
		return
	}

	if _, container := decoded.(map[string]interface{}); container {
		flatten(fields, prefix, decoded, tags, entries, b, depth)
	} else {
		flatten(fields, field, decoded, tags, entries, b, depth)
	}
}

// flatten stores the leaves of a decoded JSON value, a container's members
// under their relative path.  Each entry of a list becomes an entry of its
// own: its scalar members, which in OpenConfig are the list's keys, are its
// tags, and the leaves of its containers its fields.  What exceeds the limits
// on a notification is left out and counted in b.
func flatten(fields map[string]interface{}, field string, v interface{}, tags map[string]string, entries *[]listEntry, b *budget, depth int) {
	if depth > maxDepth {
		b.dropped++

		return
	}

	switch val := v.(type) {
	case map[string]interface{}:
		prefix := ""
		if field != "" {
			prefix = field + "/"
		}

		for k, child := range val {
			if name, ok := b.member(prefix, k); ok {
				flatten(fields, name, child, tags, entries, b, depth+1)
			}
		}
	case []interface{}:
		list := field
		if i := strings.LastIndex(list, "/"); i >= 0 {
			list = list[i+1:]
		}

		outerBytes := tagBytes(tags)

		for _, item := range val {
			entry, ok := item.(map[string]interface{})
			if !ok {
				continue
			}

			keys := make([]string, 0, len(entry))
			for k := range entry {
				keys = append(keys, k)
			}

			sort.Strings(keys)

			// An OpenConfig list entry has its keys beside its containers; a flat entry's numbers are values, not keys
			nested := false

			for _, k := range keys {
				if _, scalar := scalarText(entry[k]); !scalar {
					nested = true

					break
				}
			}

			size := outerBytes

			for _, k := range keys {
				s, scalar := scalarText(entry[k])
				if _, text := entry[k].(string); scalar && (nested || text) {
					size += len(list) + 1 + len(k) + len(s) + tagOverhead
				}
			}

			if size > maxTagBytes {
				b.dropped++

				continue
			}

			if !b.take(metricOverhead + size) {
				continue
			}

			entryTags := make(map[string]string, len(tags)+len(entry))
			for k, t := range tags {
				entryTags[k] = t
			}

			entryFields := map[string]interface{}{}

			for _, k := range keys {
				s, scalar := scalarText(entry[k])
				if !scalar {
					continue
				}

				if _, text := entry[k].(string); !nested && !text {
					if name, ok := b.member(field+"/", k); ok {
						flatten(entryFields, name, entry[k], entryTags, entries, b, depth+1)
					}

					continue
				}

				tag := normalize(k)

				// A key named as an outer one, such as name, is kept under its list
				if _, taken := entryTags[tag]; taken {
					tag = list + "/" + tag
				}

				entryTags[tag] = s
			}

			for _, k := range keys {
				if _, scalar := scalarText(entry[k]); !scalar {
					if name, ok := b.member(field+"/", k); ok {
						flatten(entryFields, name, entry[k], entryTags, entries, b, depth+1)
					}
				}
			}

			*entries = append(*entries, listEntry{tags: entryTags, fields: entryFields})
		}
	case json.Number:
		if i, err := val.Int64(); err == nil {
			fields[field] = i
		} else if u, err := strconv.ParseUint(val.String(), 10, 64); err == nil {
			fields[field] = u
		} else if f, err := val.Float64(); err == nil {
			addFloat(fields, field, f)
		}
	case bool:
		if val {
			fields[field] = 1
		} else {
			fields[field] = 0
		}
	case string:
		fields[field] = val
	}
}

// scalarText is the text of a JSON scalar, which a list entry's keys are.
func scalarText(v interface{}) (string, bool) {
	switch val := v.(type) {
	case string:
		return val, true
	case json.Number:
		return val.String(), true
	case bool:
		return strconv.FormatBool(val), true
	}

	return "", false
}
