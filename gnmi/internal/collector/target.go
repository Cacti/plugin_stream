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
	ID             int     `json:"id"`
	Name           string  `json:"name"`
	Address        string  `json:"address"`
	Port           int     `json:"port"`
	Username       string  `json:"username"`
	SealedPassword string  `json:"password"`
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
// when it changes.
func (t Target) Hash() string {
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
