// Package state remembers what was last decided for each file, so a restart doesn't send an
// unchanged file again.
package state

import (
	"encoding/json"
	"os"
	"path/filepath"
	"sync"
	"time"

	"wowflipledger/desktop/internal/fsx"
)

const fileName = "state.json"

// Entry is the last outcome for one file: uploaded, or rejected (the site refused this content, so
// it is not sent again until the file changes).
type Entry struct {
	Mtime    int64     `json:"mtime"` // Unix nanoseconds
	Size     int64     `json:"size"`
	SHA256   string    `json:"sha256"`
	Rejected bool      `json:"rejected,omitempty"`
	Message  string    `json:"message,omitempty"`
	NewSales int       `json:"new_sales,omitempty"`
	At       time.Time `json:"at"`
}

type Store struct {
	mu    sync.Mutex
	path  string
	files map[string]Entry
}

// Open reads the state in dir. A missing or damaged file only costs one extra upload, which adds
// nothing on the site, so it is not an error.
func Open(dir string) *Store {
	s := &Store{path: filepath.Join(dir, fileName), files: map[string]Entry{}}
	if b, err := os.ReadFile(s.path); err == nil {
		if json.Unmarshal(b, &s.files) != nil || s.files == nil {
			s.files = map[string]Entry{}
		}
	}
	return s
}

func (s *Store) Get(path string) (Entry, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	e, ok := s.files[path]
	return e, ok
}

func (s *Store) Set(path string, e Entry) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.files[path] = e
	return fsx.WriteJSON(s.path, s.files)
}

// Clear forgets everything: the next account may be another one, which has none of it yet.
func (s *Store) Clear() error {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.files = map[string]Entry{}
	return fsx.WriteJSON(s.path, s.files)
}
