// Package winsys is everything the app asks Windows for: where WoW is installed, which programs are
// running, and keeping the token encrypted.
package winsys

import (
	"path/filepath"
	"strings"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

// WowRoots are the folders World of Warcraft may be in, best guess first: where Battle.net says it
// installed it, then the usual places on every fixed drive.
func WowRoots() []string {
	roots := registryRoots()
	for _, drive := range fixedDrives() {
		for _, dir := range []string{`World of Warcraft`, `Games\World of Warcraft`, `Program Files (x86)\World of Warcraft`, `Program Files\World of Warcraft`} {
			roots = append(roots, drive+dir)
		}
	}
	return roots
}

func registryRoots() []string {
	const uninstall = `SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall`
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, uninstall, registry.ENUMERATE_SUB_KEYS|registry.WOW64_32KEY)
	if err != nil {
		return nil
	}
	defer k.Close()
	names, _ := k.ReadSubKeyNames(-1)

	var roots []string
	for _, name := range names {
		if !strings.HasPrefix(name, "World of Warcraft") {
			continue
		}
		game, err := registry.OpenKey(registry.LOCAL_MACHINE, uninstall+`\`+name, registry.QUERY_VALUE|registry.WOW64_32KEY)
		if err != nil {
			continue
		}
		dir, _, err := game.GetStringValue("InstallLocation")
		game.Close()
		if err == nil && filepath.IsAbs(dir) {
			dir = filepath.Clean(dir)
			// Some entries name the game's own folder (_retail_) instead of the one holding it.
			roots = append(roots, dir, filepath.Dir(dir))
		}
	}
	return roots
}

func fixedDrives() []string {
	mask, err := windows.GetLogicalDrives()
	if err != nil {
		return nil
	}
	var drives []string
	for i := range 26 {
		root := string(rune('A'+i)) + `:\`
		if mask&(1<<i) == 0 {
			continue
		}
		p, _ := windows.UTF16PtrFromString(root)
		if windows.GetDriveType(p) == windows.DRIVE_FIXED {
			drives = append(drives, root)
		}
	}
	return drives
}

// Programs lists every running program's full path, or its bare file name when Windows won't tell.
func Programs() ([]string, error) {
	snap, err := windows.CreateToolhelp32Snapshot(windows.TH32CS_SNAPPROCESS, 0)
	if err != nil {
		return nil, err
	}
	defer windows.CloseHandle(snap)

	var programs []string
	buf := make([]uint16, windows.MAX_LONG_PATH)
	e := windows.ProcessEntry32{Size: uint32(unsafe.Sizeof(windows.ProcessEntry32{}))}
	for err = windows.Process32First(snap, &e); err == nil; err = windows.Process32Next(snap, &e) {
		if path := programPath(e.ProcessID, buf); path != "" {
			programs = append(programs, path)
		} else {
			programs = append(programs, windows.UTF16ToString(e.ExeFile[:]))
		}
	}
	if err != windows.ERROR_NO_MORE_FILES {
		return nil, err
	}
	return programs, nil
}

func programPath(pid uint32, buf []uint16) string {
	h, err := windows.OpenProcess(windows.PROCESS_QUERY_LIMITED_INFORMATION, false, pid)
	if err != nil {
		return ""
	}
	defer windows.CloseHandle(h)
	n := uint32(len(buf))
	if windows.QueryFullProcessImageName(h, 0, &buf[0], &n) != nil {
		return ""
	}
	return windows.UTF16ToString(buf[:n])
}

// Protect encrypts b so that only this Windows user on this PC can read it (DPAPI).
func Protect(b []byte) ([]byte, error) {
	var out windows.DataBlob
	if err := windows.CryptProtectData(blob(b), nil, nil, 0, nil, windows.CRYPTPROTECT_UI_FORBIDDEN, &out); err != nil {
		return nil, err
	}
	return take(out), nil
}

// Unprotect undoes Protect.
func Unprotect(b []byte) ([]byte, error) {
	var out windows.DataBlob
	if err := windows.CryptUnprotectData(blob(b), nil, nil, 0, nil, windows.CRYPTPROTECT_UI_FORBIDDEN, &out); err != nil {
		return nil, err
	}
	return take(out), nil
}

func blob(b []byte) *windows.DataBlob {
	if len(b) == 0 {
		return &windows.DataBlob{}
	}
	return &windows.DataBlob{Size: uint32(len(b)), Data: &b[0]}
}

// take copies the blob Windows allocated and frees it.
func take(out windows.DataBlob) []byte {
	defer windows.LocalFree(windows.Handle(unsafe.Pointer(out.Data)))
	return append([]byte(nil), unsafe.Slice(out.Data, out.Size)...)
}
