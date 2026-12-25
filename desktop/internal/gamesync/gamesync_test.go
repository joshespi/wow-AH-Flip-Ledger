package gamesync

import (
	"errors"
	"fmt"
	"hash/adler32"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func feedText(body string) string {
	return fmt.Sprintf("%s:%08x", body, adler32.Checksum([]byte(body)))
}

var good = feedText("WFL1:retail:1764300000:1764290000:1764299000:0:12.5:-5:2:3:0:100,5,1,,,,,,-7,p,b,1;0,,1,2,3,,,,,,,")

func install(t *testing.T) (dir, addons string) {
	t.Helper()
	dir = t.TempDir()
	addons = filepath.Join(dir, "Interface", "AddOns")
	if err := os.MkdirAll(filepath.Join(addons, mainAddon), 0o755); err != nil {
		t.Fatal(err)
	}
	put(t, filepath.Join(addons, mainAddon, mainAddon+".toc"), "## Interface: 120007, 16001\r\n## Title: x\r\n")
	return dir, addons
}

func put(t *testing.T, path, content string) {
	t.Helper()
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

func read(t *testing.T, path string) string {
	t.Helper()
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

// The file the site's and the addon's tests share.
func TestCheckTakesTheSitesText(t *testing.T) {
	b, err := os.ReadFile("../../../addon/tests/fixtures/import.txt")
	if err != nil {
		t.Skip(err) // the Windows test run has no repo
	}
	if err := Check(strings.TrimSpace(string(b)), "retail"); err != nil {
		t.Error(err)
	}
}

func TestCheckRefusesEverythingElse(t *testing.T) {
	for name, s := range map[string]string{
		"empty": "", "cut off": good[:len(good)-20], "changed": strings.Replace(good, "100,5", "100,6", 1),
		"other game": feedText("WFL1:forever:1:2"), "quote": feedText(`WFL1:retail:1"..os.exit().."`),
		"newline": feedText("WFL1:retail:1\n2"), "trailing newline": good + "\n", "backslash": feedText(`WFL1:retail:\34`),
		"html": "<html>",
	} {
		if Check(s, "retail") == nil {
			t.Errorf("%s was accepted", name)
		}
		dir, addons := install(t)
		if Write(dir, "retail", s) == nil {
			t.Errorf("%s was written", name)
		}
		if _, err := os.Stat(filepath.Join(addons, folder)); err == nil {
			t.Errorf("%s left a folder", name)
		}
	}
}

func TestWriteThenRemove(t *testing.T) {
	dir, addons := install(t)
	for range 2 {
		if err := Write(dir, "retail", good); err != nil {
			t.Fatal(err)
		}
	}
	own := filepath.Join(addons, folder)
	if got := read(t, filepath.Join(own, dataFile)); got != "WowFlipLedger_SyncData = \""+good+"\"\n" {
		t.Errorf("data %q", got)
	}
	if got := read(t, filepath.Join(own, tocFile)); !strings.HasPrefix(got, "## Interface: 120007, 16001\n") || !strings.HasSuffix(got, "\nData.lua\n") {
		t.Errorf("toc %q", got)
	}
	if entries, _ := os.ReadDir(own); len(entries) != 2 {
		t.Errorf("%v", entries)
	}
	for range 2 {
		if err := Remove(dir); err != nil {
			t.Fatal(err)
		}
	}
	if Present(dir) {
		t.Error("still there")
	}
	if entries, _ := os.ReadDir(addons); len(entries) != 1 {
		t.Errorf("other addons changed: %v", entries)
	}
}

func TestRemoveKeepsWhatIsNotOurs(t *testing.T) {
	dir, addons := install(t)
	if err := Write(dir, "retail", good); err != nil {
		t.Fatal(err)
	}
	mine := filepath.Join(addons, folder, "mine.txt")
	put(t, mine, "x")
	if err := Remove(dir); err != nil {
		t.Fatal(err)
	}
	if read(t, mine) != "x" {
		t.Error("changed")
	}
	if Present(dir) {
		t.Error("nothing of ours is left, so there is nothing to remove again")
	}
}

func TestWithoutTheAddonNothingIsWritten(t *testing.T) {
	dir, addons := install(t)
	if err := os.RemoveAll(filepath.Join(addons, mainAddon)); err != nil {
		t.Fatal(err)
	}
	if err := Write(dir, "retail", good); !errors.Is(err, ErrNoAddon) {
		t.Errorf("err = %v", err)
	}
	if Present(dir) {
		t.Error("left a folder")
	}
	if err := Remove(t.TempDir()); err != nil {
		t.Errorf("removing from a game without addons: %v", err)
	}
}

func TestLinksAreNotFollowed(t *testing.T) {
	outside := t.TempDir()
	put(t, filepath.Join(outside, dataFile), "keep")

	// Our folder is a link.
	dir, addons := install(t)
	if err := os.Symlink(outside, filepath.Join(addons, folder)); err != nil {
		t.Skip(err)
	}
	if Write(dir, "retail", good) == nil || Remove(dir) == nil {
		t.Error("followed a linked folder")
	}

	// AddOns is a link.
	dir2 := t.TempDir()
	if err := os.Mkdir(filepath.Join(dir2, "Interface"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(addons, filepath.Join(dir2, "Interface", "AddOns")); err != nil {
		t.Fatal(err)
	}
	if Write(dir2, "retail", good) == nil {
		t.Error("followed a linked AddOns")
	}

	// A file of ours is a link: it is replaced, not written through.
	dir3, addons3 := install(t)
	if err := os.Mkdir(filepath.Join(addons3, folder), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(outside, dataFile), filepath.Join(addons3, folder, dataFile)); err != nil {
		t.Fatal(err)
	}
	if err := Write(dir3, "retail", good); err != nil {
		t.Fatal(err)
	}
	if read(t, filepath.Join(outside, dataFile)) != "keep" {
		t.Error("wrote outside the game folder")
	}
}
