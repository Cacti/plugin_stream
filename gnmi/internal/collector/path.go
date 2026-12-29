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
	"strings"

	gpb "github.com/openconfig/gnmi/proto/gnmi"
)

// SplitModule separates the module (or origin) prefix of a catalogue path,
// such as "openconfig-interfaces:/interfaces/interface", from the path.  The
// prefix only names the class in the path tag; it is not sent to the device.
func SplitModule(path string) (module, rest string) {
	if i := strings.Index(path, ":/"); i > 0 && !strings.Contains(path[:i], "/") {
		return path[:i], path[i+1:]
	}

	return "", path
}

// ParsePath parses a gNMI path in its string form, such as
// /interfaces/interface[name=Ethernet1/1]/state, into path elements.  Slashes
// inside a key value do not split elements.
func ParsePath(path string) (*gpb.Path, error) {
	_, path = SplitModule(strings.TrimSpace(path))

	if !strings.HasPrefix(path, "/") {
		return nil, fmt.Errorf("path %q must start with /", path)
	}

	var elems []*gpb.PathElem
	var current strings.Builder

	depth := 0

	flush := func() error {
		text := current.String()
		current.Reset()

		if text == "" {
			return nil
		}

		elem, err := parseElem(text)
		if err != nil {
			return err
		}

		elems = append(elems, elem)

		return nil
	}

	for _, r := range path[1:] {
		switch {
		case r == '[':
			depth++
		case r == ']':
			depth--

			if depth < 0 {
				return nil, fmt.Errorf("path %q has an unbalanced ]", path)
			}
		case r == '/' && depth == 0:
			if err := flush(); err != nil {
				return nil, err
			}

			continue
		}

		current.WriteRune(r)
	}

	if depth != 0 {
		return nil, fmt.Errorf("path %q has an unbalanced [", path)
	}

	if err := flush(); err != nil {
		return nil, err
	}

	return &gpb.Path{Elem: elems}, nil
}

// parseElem parses one element, such as interface[name=Ethernet1/1].
func parseElem(text string) (*gpb.PathElem, error) {
	i := strings.Index(text, "[")
	if i < 0 {
		return &gpb.PathElem{Name: text}, nil
	}

	elem := &gpb.PathElem{Name: text[:i], Key: map[string]string{}}
	rest := text[i:]

	for rest != "" {
		if rest[0] != '[' {
			return nil, fmt.Errorf("element %q is malformed", text)
		}

		end := strings.Index(rest, "]")
		eq := strings.Index(rest, "=")

		if end < 0 || eq < 0 || eq > end {
			return nil, fmt.Errorf("element %q has a key without a value", text)
		}

		elem.Key[rest[1:eq]] = rest[eq+1 : end]
		rest = rest[end+1:]
	}

	if elem.Name == "" {
		return nil, fmt.Errorf("element %q has no name", text)
	}

	return elem, nil
}

// elemNames returns the names of path elements, without their keys.
func elemNames(elems []*gpb.PathElem) []string {
	names := make([]string, len(elems))

	for i, e := range elems {
		names[i] = stripModule(e.GetName())
	}

	return names
}

// stripModule removes a YANG module prefix from a name, as json_ietf
// encodes the first member of each module as module:name.
func stripModule(name string) string {
	if i := strings.LastIndex(name, ":"); i >= 0 {
		return name[i+1:]
	}

	return name
}

// normalize names fields and tags as Telegraf's gNMI input does: dashes
// become underscores.
func normalize(name string) string {
	return strings.ReplaceAll(stripModule(name), "-", "_")
}
