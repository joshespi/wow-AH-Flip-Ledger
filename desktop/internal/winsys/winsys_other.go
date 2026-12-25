//go:build !windows

// Package winsys, for development and tests off Windows: the app only ships for Windows.
package winsys

import (
	"crypto/rand"
	"errors"
	"os"
	"path/filepath"
	"sync"
)

// WowRoots is WFL_DEV_WOW, for trying the app against a fake WoW folder.
func WowRoots() []string {
	if dir := os.Getenv("WFL_DEV_WOW"); dir != "" {
		return []string{dir}
	}
	return nil
}

// Programs lists the running programs' paths.
func Programs() ([]string, error) {
	links, err := filepath.Glob("/proc/[0-9]*/exe")
	var programs []string
	for _, l := range links {
		if p, err := os.Readlink(l); err == nil {
			programs = append(programs, p)
		}
	}
	return programs, err
}

// There is no DPAPI here, so a secret stays in memory and only a handle to it is written down.
var (
	mu      sync.Mutex
	secrets = map[string][]byte{}
)

func Protect(b []byte) ([]byte, error) {
	handle := []byte(rand.Text())
	mu.Lock()
	defer mu.Unlock()
	secrets[string(handle)] = append([]byte(nil), b...)
	return handle, nil
}

func Unprotect(handle []byte) ([]byte, error) {
	mu.Lock()
	defer mu.Unlock()
	if b, ok := secrets[string(handle)]; ok {
		return b, nil
	}
	return nil, errors.New("not kept across restarts off Windows")
}
