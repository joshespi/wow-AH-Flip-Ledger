package state

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestEntriesSurviveARestartAndADamagedFile(t *testing.T) {
	dir := t.TempDir()
	want := Entry{Mtime: 5, Size: 6, SHA256: "ab", NewSales: 3, At: time.Unix(7, 0).UTC()}
	if err := Open(dir).Set("a", want); err != nil {
		t.Fatal(err)
	}
	s := Open(dir)
	if got, ok := s.Get("a"); !ok || got != want {
		t.Errorf("got %+v, %v", got, ok)
	}
	if err := s.Clear(); err != nil {
		t.Fatal(err)
	}
	if _, ok := Open(dir).Get("a"); ok {
		t.Error("cleared entry came back")
	}

	for _, damaged := range []string{"{", "null", `{"a":5}`} {
		if err := os.WriteFile(filepath.Join(dir, fileName), []byte(damaged), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := Open(dir).Set("b", want); err != nil {
			t.Errorf("after %q: %v", damaged, err)
		}
	}
}
