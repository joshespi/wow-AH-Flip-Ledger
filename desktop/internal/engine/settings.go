package engine

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"

	"wowflipledger/desktop/internal/fsx"
)

const settingsFile = "settings.json"

// settings is what the app keeps between starts, in its own folder. Token is encrypted by Windows.
type settings struct {
	Site   string `json:"site,omitempty"` // the site the token belongs to
	Token  []byte `json:"token,omitempty"`
	User   string `json:"user,omitempty"`
	WowDir string `json:"wow_dir,omitempty"` // picked by hand; empty means look for it
	// OnReload also uploads while the game runs, after a /reload or logout.
	OnReload bool `json:"on_reload,omitempty"`
	// NoSync leaves the game without the site's positions and prices.
	NoSync bool `json:"no_sync,omitempty"`
	// SyncDirs are the installs that may hold the app's addon, also after another WoW folder was picked.
	SyncDirs []string `json:"sync_dirs,omitempty"`
	// Accounts pins a WoW account per game (wow.Account.Key); none means the one played last.
	Accounts map[string]string `json:"accounts,omitempty"`
	// WasConnected: the site ended the connection, not the user.
	WasConnected bool `json:"was_connected,omitempty"`
	// AutostartSet: start with Windows was switched on once at the first connect; from then on it is the user's.
	AutostartSet bool `json:"autostart_set,omitempty"`
}

// loadSettings never fails on a damaged file: the user connects again.
func loadSettings(dir string) (settings, error) {
	var s settings
	b, err := os.ReadFile(filepath.Join(dir, settingsFile))
	if errors.Is(err, os.ErrNotExist) {
		return s, nil
	}
	if err != nil {
		return s, err
	}
	if err := json.Unmarshal(b, &s); err != nil {
		return settings{}, fmt.Errorf("read %s: %w", settingsFile, err)
	}
	return s, nil
}

func (s settings) save(dir string) error {
	return fsx.WriteJSON(filepath.Join(dir, settingsFile), s)
}
