// Package gamesync puts the site's positions and prices into the game. It is the only code that
// writes under a WoW folder, and only in <game>/Interface/AddOns/WowFlipLedger_Sync: an addon of
// two files that hands the import text to the WowFlipLedger addon at login (Import.lua there). It is
// its own folder so an update of that addon never touches it.
//
// The caller makes sure the game is closed. Every WoW account on the PC shares the folder.
package gamesync

import (
	"errors"
	"fmt"
	"hash/adler32"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
)

const (
	mainAddon = "WowFlipLedger"
	folder    = "WowFlipLedger_Sync"
	tocFile   = folder + ".toc"
	dataFile  = "Data.lua"
)

// ownFiles are all the app ever puts in its folder.
var ownFiles = []string{tocFile, tocFile + ".tmp", dataFile, dataFile + ".tmp"}

// ErrNoAddon means WowFlipLedger is not installed in that game, so nothing would read the data.
var ErrNoAddon = errors.New("the WoW Flip Ledger addon is not installed")

// feedRE is every character AddonImportString (src/app/Support) can produce. None of them can end a
// Lua string, so the text can only ever be data.
var (
	feedRE      = regexp.MustCompile(`^WFL1:([a-z]+):[0-9a-z:;,.\-]+$`)
	interfaceRE = regexp.MustCompile(`(?m)^## Interface: *([0-9]+(?: *, *[0-9]+)*)\s*$`)
)

// Check refuses text that is not a complete import text for the game.
func Check(feed, game string) error {
	m := feedRE.FindStringSubmatch(feed)
	if m == nil || m[1] != game {
		return errors.New("the site sent something that is not ledger data")
	}
	i := strings.LastIndexByte(feed, ':')
	if fmt.Sprintf("%08x", adler32.Checksum([]byte(feed[:i]))) != feed[i+1:] {
		return errors.New("the ledger data arrived damaged")
	}
	return nil
}

// Write stores a checked feed for the game installed in dir.
func Write(dir, game, feed string) error {
	if err := Check(feed, game); err != nil {
		return err
	}
	addons, err := openAddons(dir)
	if errors.Is(err, fs.ErrNotExist) {
		return ErrNoAddon
	}
	if err != nil {
		return err
	}
	defer addons.Close()

	// The same client versions as the main addon, so the game loads both or neither.
	toc, err := addons.ReadFile(mainAddon + "/" + mainAddon + ".toc")
	if err != nil {
		return ErrNoAddon
	}
	versions := interfaceRE.FindSubmatch(toc)
	if versions == nil {
		return errors.New("the WoW Flip Ledger addon has no version numbers")
	}

	if err := addons.Mkdir(folder, 0o755); err != nil && !errors.Is(err, fs.ErrExist) {
		return err
	}
	own, err := openFolder(addons, folder)
	if err != nil {
		return err
	}
	defer own.Close()
	// The data first: without a .toc the game ignores the folder.
	if err := replace(own, dataFile, folder+"Data = \""+feed+"\"\n"); err != nil {
		return err
	}
	return replace(own, tocFile, "## Interface: "+string(versions[1])+"\n"+
		"## Title: WoW Flip Ledger (sync)\n"+
		"## Notes: Your positions and prices, written by the WoW Flip Ledger app for Windows.\n\n"+
		dataFile+"\n")
}

// Remove takes the app's addon out again. Only its own files: anything else in the folder stays, and
// then so does the folder.
func Remove(dir string) error {
	addons, err := openAddons(dir)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	defer addons.Close()
	own, err := openFolder(addons, folder)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	for _, name := range ownFiles {
		if err := own.Remove(name); err != nil && !errors.Is(err, fs.ErrNotExist) {
			own.Close()
			return err
		}
	}
	own.Close()
	if entries, err := fs.ReadDir(addons.FS(), folder); err != nil || len(entries) > 0 {
		return err
	}
	return addons.Remove(folder)
}

// Present reports whether Remove has something to do in the game installed in dir. A folder that only
// holds somebody else's files does not count.
func Present(dir string) bool {
	own := filepath.Join(dir, "Interface", "AddOns", folder)
	entries, err := os.ReadDir(own)
	if err != nil {
		return false
	}
	return len(entries) == 0 || slices.ContainsFunc(entries, func(e fs.DirEntry) bool {
		return slices.Contains(ownFiles, e.Name())
	})
}

// openAddons opens Interface/AddOns. An os.Root can't be led outside its folder, and a link on the way
// is refused, so a write never lands anywhere but in the game's own folder.
func openAddons(dir string) (*os.Root, error) {
	root, err := os.OpenRoot(dir)
	if err != nil {
		return nil, err
	}
	defer root.Close()
	parent, err := openFolder(root, "Interface")
	if err != nil {
		return nil, err
	}
	defer parent.Close()
	return openFolder(parent, "AddOns")
}

func openFolder(in *os.Root, name string) (*os.Root, error) {
	info, err := in.Lstat(name)
	if err != nil {
		return nil, err
	}
	if !info.IsDir() {
		return nil, fmt.Errorf("%s is a link, not a folder", name)
	}
	return in.OpenRoot(name)
}

// replace writes through a temp file and a rename, so the game never finds half a file.
func replace(in *os.Root, name, content string) error {
	tmp := name + ".tmp"
	if err := in.Remove(tmp); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return err
	}
	f, err := in.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o644)
	if err != nil {
		return err
	}
	_, err = f.WriteString(content)
	if err2 := f.Close(); err == nil {
		err = err2
	}
	if err == nil {
		err = in.Rename(tmp, name)
	}
	if err != nil {
		_ = in.Remove(tmp)
	}
	return err
}
