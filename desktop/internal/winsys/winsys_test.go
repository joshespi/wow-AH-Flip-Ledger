package winsys

import (
	"bytes"
	"os"
	"slices"
	"strings"
	"testing"
)

func TestProtectHidesTheSecretAndGivesItBack(t *testing.T) {
	secret := []byte("12|wfl_abcdefghijklmnopqrstuvwxyz")
	hidden, err := Protect(secret)
	if err != nil {
		t.Fatal(err)
	}
	if bytes.Contains(hidden, secret) || bytes.Contains(hidden, []byte("wfl_")) {
		t.Error("the secret is readable")
	}
	if got, err := Unprotect(hidden); err != nil || !bytes.Equal(got, secret) {
		t.Errorf("got %q, %v", got, err)
	}
	if _, err := Unprotect([]byte("damaged")); err == nil {
		t.Error("a damaged secret was accepted")
	}
}

func TestProgramsHasThisOneWithItsPath(t *testing.T) {
	self, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	programs, err := Programs()
	if err != nil {
		t.Fatal(err)
	}
	if !slices.ContainsFunc(programs, func(p string) bool { return strings.EqualFold(p, self) }) {
		t.Errorf("%s is not in %v", self, programs)
	}
}

func TestWowRootsDoesNotFail(t *testing.T) { t.Log(WowRoots()) }
