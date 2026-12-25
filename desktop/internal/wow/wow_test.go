package wow

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func write(t *testing.T, path string, mtime int64) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Chtimes(path, time.Unix(mtime, 0), time.Unix(mtime, 0)); err != nil {
		t.Fatal(err)
	}
}

func sv(root, folder, account, name string) string {
	return filepath.Join(root, folder, "WTF", "Account", account, "SavedVariables", name)
}

func TestGamesAreFoundOneByOneAcrossDrives(t *testing.T) {
	c, d := t.TempDir(), t.TempDir()
	write(t, sv(c, "_forever_", "A", "WowFlipLedger.lua"), 1)
	write(t, sv(d, "_retail_", "A", "WowFlipLedger.lua"), 1)
	write(t, sv(d, "_forever_", "A", "WowFlipLedger.lua"), 1)
	write(t, sv(d, "_classic_era_", "A", "WowFlipLedger.lua"), 1)
	// Installed but never played.
	if err := os.MkdirAll(filepath.Join(d, "_classic_"), 0o755); err != nil {
		t.Fatal(err)
	}

	got := FindInstalls([]string{"", filepath.Join(c, "missing"), c, d})
	want := []Install{{Retail, filepath.Join(d, "_retail_")}, {Forever, filepath.Join(c, "_forever_")}, {Classic, filepath.Join(d, "_classic_era_")}}
	if len(got) != len(want) {
		t.Fatalf("got %v", got)
	}
	for i := range want {
		if got[i] != want[i] {
			t.Errorf("install %d = %v, want %v", i, got[i], want[i])
		}
	}
}

func TestRootOfAcceptsTheFolderAroundAndInsideWow(t *testing.T) {
	drive := t.TempDir()
	root := filepath.Join(drive, "World of Warcraft")
	write(t, sv(root, "_retail_", "A", "WowFlipLedger.lua"), 1)

	for _, picked := range []string{drive, root, filepath.Join(root, "_retail_"), filepath.Join(root, "_retail_", "WTF")} {
		if got, ok := RootOf(picked); !ok || got != root {
			t.Errorf("RootOf(%q) = %q, %v", picked, got, ok)
		}
	}
	if _, ok := RootOf(t.TempDir()); ok {
		t.Error("an unrelated folder was accepted")
	}
}

func TestAccountsReadOnlyTheTwoRegularFiles(t *testing.T) {
	root := t.TempDir()
	write(t, sv(root, "_retail_", "B#1", "WowFlipLedger.lua"), 5)
	write(t, sv(root, "_retail_", "B#1", "TradeSkillMaster.lua"), 9)
	write(t, sv(root, "_retail_", "B#1", "Secrets.lua"), 9)
	write(t, sv(root, "_retail_", "A#1", "Other.lua"), 9)
	write(t, filepath.Join(root, "_retail_", "WTF", "Account", "SavedVariables", "WowFlipLedger.lua"), 9)
	if err := os.MkdirAll(filepath.Dir(sv(root, "_retail_", "L", "x")), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(sv(root, "_retail_", "B#1", "Secrets.lua"), sv(root, "_retail_", "L", "WowFlipLedger.lua")); err != nil {
		t.Skip(err)
	}

	got := Accounts(Install{Retail, filepath.Join(root, "_retail_")})
	if len(got) != 1 || got[0].Name != "B#1" || len(got[0].Files) != 2 {
		t.Fatalf("got %+v", got)
	}
	a := got[0]
	if !strings.HasSuffix(a.Files[0].Path, "TradeSkillMaster.lua") {
		t.Error("TSM's file has to go first")
	}
	if a.Newest().Unix() != 9 {
		t.Errorf("newest = %v", a.Newest())
	}
	if strings.Contains(a.Key+a.Files[0].Label, "B#1") {
		t.Error("the account folder name must not reach the log")
	}
}

func TestChooseTakesTheLastPlayedUnlessPinned(t *testing.T) {
	root := t.TempDir()
	write(t, sv(root, "_classic_", "A", "WowFlipLedger.lua"), 5)
	write(t, sv(root, "_classic_", "B", "WowFlipLedger.lua"), 9)
	accounts := Accounts(Install{Classic, filepath.Join(root, "_classic_")})

	for pinned, want := range map[string]string{"": "B", accounts[0].Key: "A", "gone": "B"} {
		if got, ok := Choose(accounts, pinned); !ok || got.Name != want {
			t.Errorf("Choose(%q) = %q, want %q", pinned, got.Name, want)
		}
	}
	if _, ok := Choose(nil, ""); ok {
		t.Error("chose from nothing")
	}
}

func TestRunningGoesByFolderNotName(t *testing.T) {
	retail := Install{Retail, `E:/World of Warcraft/_retail_`}
	forever := Install{Forever, `E:/World of Warcraft/_forever_`}
	for _, c := range []struct {
		program         string
		retail, forever bool
	}{
		{`e:/world of warcraft/_RETAIL_/Wow.exe`, true, false},
		{`E:/World of Warcraft/_forever_/Wow.exe`, false, true},
		{`E:/World of Warcraft/_retail_old/Wow.exe`, false, false},
		{`E:/World of Warcraft/World of Warcraft Launcher.exe`, false, false},
		{`Wow.exe`, true, true}, // Windows would not say where it is
		{`explorer.exe`, false, false},
		{`WoWFlipLedger.exe`, false, false}, // this app, run by another Windows user
	} {
		if got := IsRunning(retail, []string{c.program}); got != c.retail {
			t.Errorf("%s: retail = %v", c.program, got)
		}
		if got := IsRunning(forever, []string{c.program}); got != c.forever {
			t.Errorf("%s: forever = %v", c.program, got)
		}
	}
}
