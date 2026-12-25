// Package wow finds the two files the app is allowed to read, per game and WoW account:
// <WoW>/<game folder>/WTF/Account/<account>/SavedVariables/TradeSkillMaster.lua (TSM) and
// .../WowFlipLedger.lua (the addon's own record). It opens nothing else under the WoW folder and never
// writes there; internal/gamesync is the only package that does, in the app's own addon folder.
package wow

import (
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"wowflipledger/desktop/internal/fsx"
)

// The only two file names ever read, in the order they are sent: where TSM has data the site
// prefers it over the addon's.
var fileNames = []struct{ name, suffix string }{
	{"TradeSkillMaster.lua", "tsm"},
	{"WowFlipLedger.lua", "addon"},
}

// Games as the site names them (Support\Game).
const (
	Retail  = "retail"
	Forever = "forever"
	Classic = "classic"
)

// Games in display order.
var Games = []string{Retail, Forever, Classic}

// folders are the installs inside a World of Warcraft folder.
var folders = []struct{ name, game string }{
	{"_retail_", Retail},
	{"_forever_", Forever},
	{"_classic_", Classic},
	{"_classic_era_", Classic},
}

// GameLabel is the display name of a game ("Forever").
func GameLabel(game string) string {
	switch game {
	case Forever:
		return "Forever"
	case Classic:
		return "Classic"
	}
	return "Retail"
}

// Install is one game folder that has been played (it has a WTF/Account folder).
type Install struct {
	Game string
	Dir  string
}

// File is one data file. Info is the Lstat taken when it was found.
type File struct {
	Path  string
	Label string // for the log
	Info  os.FileInfo
}

// Account is one WoW account's data in one install.
type Account struct {
	// Key identifies it in the settings and the log, without the folder name (which resembles a login).
	Key     string
	Name    string // the account folder's name, only ever shown on this PC
	Install Install
	Files   []File // TSM first
}

// Newest is when the account's newest file was written.
func (a Account) Newest() time.Time {
	var t time.Time
	for _, f := range a.Files {
		if f.Info.ModTime().After(t) {
			t = f.Info.ModTime()
		}
	}
	return t
}

func accountsDir(install string) string { return filepath.Join(install, "WTF", "Account") }

// FindInstalls looks for each game folder separately, in the first of roots that has it: games can
// be installed on different drives.
func FindInstalls(roots []string) []Install {
	var found []Install
	for _, f := range folders {
		for _, root := range roots {
			dir := filepath.Join(root, f.name)
			if isDir(accountsDir(dir)) {
				found = append(found, Install{Game: f.game, Dir: dir})
				break
			}
		}
	}
	return found
}

// RootOf turns the folder a user picked into the World of Warcraft folder: that folder itself, one
// inside it (such as _retail_ or its WTF folder), or the one holding it. False when it is none of them.
func RootOf(picked string) (string, bool) {
	picked = filepath.Clean(picked)
	for dir := picked; ; dir = filepath.Dir(dir) {
		if len(FindInstalls([]string{dir})) > 0 {
			return dir, true
		}
		if dir == filepath.Dir(dir) {
			break
		}
	}
	child := filepath.Join(picked, "World of Warcraft")
	return child, len(FindInstalls([]string{child})) > 0
}

// Accounts lists the install's accounts that have at least one data file, by name. Anything that is
// not a regular file is skipped: a link could point the read somewhere else.
func Accounts(in Install) []Account {
	entries, err := os.ReadDir(accountsDir(in.Dir))
	if err != nil {
		return nil
	}
	var accounts []Account
	for _, e := range entries {
		// "SavedVariables" here holds the client's own settings, not an account.
		if !e.IsDir() || e.Name() == "SavedVariables" {
			continue
		}
		a := Account{Key: key(in, e.Name()), Name: e.Name(), Install: in}
		for _, f := range fileNames {
			p := filepath.Join(accountsDir(in.Dir), e.Name(), "SavedVariables", f.name)
			if fi, err := os.Lstat(p); err == nil && fi.Mode().IsRegular() {
				a.Files = append(a.Files, File{Path: p, Label: a.Key + " " + f.suffix, Info: fi})
			}
		}
		if len(a.Files) > 0 {
			accounts = append(accounts, a)
		}
	}
	sort.Slice(accounts, func(i, j int) bool { return accounts[i].Name < accounts[j].Name })
	return accounts
}

func key(in Install, account string) string {
	folder := strings.Trim(filepath.Base(in.Dir), "_")
	return folder + "-" + fsx.SHA256Hex([]byte(account))[:8]
}

// Choose is the account to send: the pinned one while it exists, else the one played last.
func Choose(accounts []Account, pinned string) (Account, bool) {
	var best Account
	for i, a := range accounts {
		if a.Key == pinned {
			return a, true
		}
		if i == 0 || a.Newest().After(best.Newest()) {
			best = a
		}
	}
	return best, len(accounts) > 0
}

// IsRunning reports whether one of the running programs lives inside the install. Retail and Forever
// are both Wow.exe, so the name says nothing. programs are full paths; a bare name is a program
// Windows would not give the path of, and counts for every install when it looks like WoW. This app's
// own name does too, and may run for another Windows user, so it is left out.
func IsRunning(in Install, programs []string) bool {
	dirs := []string{prefix(in.Dir)}
	if real, err := filepath.EvalSymlinks(in.Dir); err == nil {
		dirs = append(dirs, prefix(real))
	}
	for _, p := range programs {
		p = strings.ToLower(filepath.ToSlash(p))
		if !strings.Contains(p, "/") {
			if strings.HasPrefix(p, "wow") && !strings.HasPrefix(p, "wowflipledger") {
				return true
			}
			continue
		}
		for _, d := range dirs {
			if strings.HasPrefix(p, d) {
				return true
			}
		}
	}
	return false
}

func prefix(dir string) string {
	return strings.ToLower(strings.TrimRight(filepath.ToSlash(dir), "/")) + "/"
}

func isDir(p string) bool {
	fi, err := os.Stat(p)
	return err == nil && fi.IsDir()
}
