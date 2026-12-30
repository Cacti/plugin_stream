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
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
)

// Desired states of a device, as Cacti sends them.
const (
	StateActive   = "active"
	StateDisabled = "disabled"
	StateRemove   = "remove"
)

// Statuses the gateway reports for a device.
const (
	StatusConnecting = "connecting"
	StatusStreaming  = "streaming"
	StatusError      = "error"
	StatusDisabled   = "disabled"
)

// Class is one subscription: the class name the metrics are stored under and
// its gNMI path, which may start with a module prefix.
type Class struct {
	Class string `json:"class"`
	Path  string `json:"path"`
}

// Target is a gNMI device as Cacti configures it.  Password is the
// password the gateway decrypted; SealedPassword is what Cacti sent.
type Target struct {
	ID             int    `json:"id"`
	Name           string `json:"name"`
	Address        string `json:"address"`
	Port           int    `json:"port"`
	Username       string `json:"username"`
	SealedPassword string `json:"password"`
	// Secret is the password as Stream 1.9 sends it over HTTPS; the gateway seals
	// it to its own key before keeping it, so it is never stored readable.
	Secret         string  `json:"secret,omitempty"`
	Password       string  `json:"-"`
	TLS            string  `json:"tls"`
	TLSServerName  string  `json:"tls_server_name"`
	Origin         string  `json:"origin"`
	Encoding       string  `json:"encoding"`
	Mode           string  `json:"mode"`
	SampleInterval int     `json:"sample_interval"`
	State          string  `json:"state"`
	Classes        []Class `json:"classes"`

	// Problem, when set, keeps the device from being dialed, such as a
	// password that cannot be decrypted.
	Problem string `json:"-"`
}

// Hash identifies everything that needs a new connection or subscription
// when it changes.  The password counts as decrypted: sealing it again,
// which gives another value each time, changes nothing.
func (t Target) Hash() string {
	t.SealedPassword = ""
	t.Secret = ""

	b, _ := json.Marshal(struct {
		Target
		Password string
	}{t, t.Password})

	sum := sha256.Sum256(b)

	return hex.EncodeToString(sum[:])
}

// Status is what the gateway reports to Cacti about a device.
type Status struct {
	ID         int    `json:"id"`
	Status     string `json:"status"`
	Message    string `json:"message"`
	LastUpdate int64  `json:"last_update"`
	Updates    uint64 `json:"updates"`
}
