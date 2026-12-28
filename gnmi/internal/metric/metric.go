// Package metric holds the metric the gateway sends to Cacti, which is a
// metric of Telegraf's JSON output format: the Stream plugin stores it as it
// stores Telegraf gNMI data, from its OpenConfig gNMI catalogue.
package metric

import "encoding/json"

// Metric is one Telegraf JSON metric: a class (measurement), its tags, its
// fields and the time in Unix seconds.
type Metric struct {
	Name      string                 `json:"name"`
	Tags      map[string]string      `json:"tags"`
	Fields    map[string]interface{} `json:"fields"`
	Timestamp int64                  `json:"timestamp"`
}

// Batch encodes metrics as the body stream.php takes: {"metrics": [...]}.
func Batch(metrics []Metric) ([]byte, error) {
	return json.Marshal(struct {
		Metrics []Metric `json:"metrics"`
	}{metrics})
}
