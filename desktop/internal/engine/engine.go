// Package engine is the app without its window: it connects this PC to the site, notices when a game
// has closed, and uploads what that game wrote.
//
// It also keeps the addon's data in the game fresh (feed.go).
//
// One rule decides every upload: the file differs from what the site last got, and its game is not
// running. It is checked every few seconds, so it also catches up after a crash, a reboot or being
// offline. The game only writes these files on /reload, logout and exit.
package engine

import (
	"context"
	"errors"
	"sync"
	"time"

	"wowflipledger/desktop/internal/client"
	"wowflipledger/desktop/internal/gamesync"
	"wowflipledger/desktop/internal/state"
	"wowflipledger/desktop/internal/wow"
)

// Options are the timings; the zero value of a field means its default.
type Options struct {
	Poll           time.Duration // between checks
	StableInterval time.Duration // a file must not change for StableChecks of these before it is read
	StableChecks   int
	StableTimeout  time.Duration
	PingEvery      time.Duration // notices a disconnect made on the site
	OfflinePing    time.Duration // the same while the site can't be reached
	BackoffBase    time.Duration
	BackoffMax     time.Duration
	BlockedWait    time.Duration
	FeedEvery      time.Duration // fresh prices for the game, while it is closed
	LinkInterval   time.Duration // overrides the site's; for tests
	MaxBytes       int64
	Now            func() time.Time
}

func (o Options) withDefaults() Options {
	def := func(d *time.Duration, v time.Duration) {
		if *d == 0 {
			*d = v
		}
	}
	def(&o.Poll, 10*time.Second)
	def(&o.StableInterval, 2*time.Second)
	def(&o.StableTimeout, time.Minute)
	def(&o.PingEvery, 30*time.Minute)
	def(&o.OfflinePing, 2*time.Minute)
	def(&o.BackoffBase, 15*time.Second)
	def(&o.BackoffMax, 15*time.Minute)
	def(&o.BlockedWait, time.Hour)
	def(&o.FeedEvery, time.Hour)
	if o.StableChecks == 0 {
		o.StableChecks = 2
	}
	if o.MaxBytes == 0 {
		o.MaxBytes = 48 << 20 // the site's cap on an unpacked file
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	return o
}

// System is what the engine needs from Windows (package winsys) and the window.
type System struct {
	PCName    string
	Roots     func() []string
	Programs  func() ([]string, error)
	Protect   func([]byte) ([]byte, error)
	Unprotect func([]byte) ([]byte, error)
	OpenURL   func(string) error
	// FirstConnect runs once ever, after the first successful connect. May be nil.
	FirstConnect func()
	// Changed runs after anything Status shows may have changed. May be nil; must not block.
	Changed func()
}

type Logger interface {
	Printf(format string, args ...any)
}

type Engine struct {
	dir  string
	site *client.Client
	sys  System
	log  Logger
	opts Options
	sent *state.Store
	wake chan struct{}

	mu       sync.Mutex // guards everything below
	set      settings
	session  *session // nil while not connected
	linking  *linking // nil unless the browser page is waiting for the user
	linkNote string   // why the last try to connect ended
	problem  problem
	force    bool
	root     string // the picked or found WoW folder, "" when there is none
	games    []game
	installs []wow.Install
	feeds    map[string]*feed  // by install folder
	stuck    map[string]string // by install folder: why the data could not be taken out, logged once
	latest   string            // a newer version of the app, "" when this is the newest
}

// session is one connection to the site. Work started under a session that has since ended is dropped.
type session struct {
	ctx    context.Context
	cancel context.CancelFunc
	token  string
	pinged time.Time
}

type linking struct {
	cancel context.CancelFunc
	code   string
	url    string
}

// problem is what keeps every upload from working right now.
type problem int

const (
	noProblem problem = iota
	offline
	updateNeeded
	blocked
)

// New loads what is kept in dir, the app's own folder.
func New(dir string, site *client.Client, sys System, log Logger, opts Options) *Engine {
	e := &Engine{dir: dir, site: site, sys: sys, log: log, opts: opts.withDefaults(), sent: state.Open(dir), wake: make(chan struct{}, 1), feeds: map[string]*feed{}, stuck: map[string]string{}}
	set, err := loadSettings(dir)
	if err != nil {
		log.Printf("settings: %v", err)
	}
	e.set = set
	if len(set.Token) > 0 && set.Site == site.Base() {
		if token, err := sys.Unprotect(set.Token); err == nil {
			e.session = newSession(string(token))
		} else {
			log.Printf("the saved connection cannot be read, connect again: %v", err)
			e.linkNote = "The saved connection could not be read. Connect this PC again."
		}
	}
	return e
}

func newSession(token string) *session {
	ctx, cancel := context.WithCancel(context.Background())
	return &session{ctx: ctx, cancel: cancel, token: token}
}

// Run checks until ctx ends.
func (e *Engine) Run(ctx context.Context) {
	t := time.NewTicker(e.opts.Poll)
	defer t.Stop()
	for {
		e.Tick(ctx)
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		case <-e.wake:
		}
	}
}

func (e *Engine) poke() {
	select {
	case e.wake <- struct{}{}:
	default:
	}
}

func (e *Engine) changed() {
	if e.sys.Changed != nil {
		e.sys.Changed()
	}
}

// save writes the settings; the caller holds mu.
func (e *Engine) save() error {
	err := e.set.save(e.dir)
	if err != nil {
		e.log.Printf("settings not saved: %v", err)
	}
	return err
}

const claimTimeout = 30 * time.Second

// ErrBusy means a connect is already waiting for the user.
var ErrBusy = errors.New("already connecting")

// Connect asks the site for a code, opens its page in the browser and waits there for the user's
// answer in the background.
func (e *Engine) Connect() error {
	ctx, cancel := context.WithCancel(context.Background())
	l := &linking{cancel: cancel}
	e.mu.Lock()
	if e.linking != nil || e.session != nil {
		e.mu.Unlock()
		cancel()
		return ErrBusy
	}
	e.linking, e.linkNote = l, ""
	e.mu.Unlock()
	e.changed()

	go func() {
		defer cancel()
		note := e.link(ctx, l)
		e.mu.Lock()
		if e.linking == l {
			e.linking, e.linkNote = nil, note
		}
		e.mu.Unlock()
		e.changed()
		e.poke()
	}()
	return nil
}

// link runs one connect and returns what to tell the user when it did not work.
func (e *Engine) link(ctx context.Context, l *linking) string {
	start, r, outcome := e.site.StartLink(ctx, e.sys.PCName)
	switch {
	case ctx.Err() != nil:
		return ""
	case outcome == client.UpdateNeeded:
		return "This version of the app is too old. Download the new one from the site."
	case outcome == client.Retry && r.HTTPStatus == 429:
		return "Too many tries. Wait a while, then click Connect again."
	case outcome == client.Retry:
		e.log.Printf("connect: %s", r.Reason())
		return "The site can't be reached. Check your internet connection, then click Connect again."
	case outcome != client.OK:
		e.log.Printf("connect: %s", r.Reason())
		return "The site is not accepting the app right now. Try again later."
	}

	e.mu.Lock()
	l.code, l.url = start.UserCode, start.URL
	e.mu.Unlock()
	e.changed()
	if err := e.sys.OpenURL(start.URL); err != nil {
		e.log.Printf("open browser: %v", err) // the window has a button for it
	}

	wait := e.opts.LinkInterval
	if wait == 0 {
		wait = time.Duration(min(max(start.Interval, 1), 30)) * time.Second
	}
	deadline := time.After(time.Duration(min(max(start.ExpiresIn, 60), 3600)) * time.Second)
	const expired = "The code ran out. Click Connect to get a new one."
	for {
		select {
		case <-ctx.Done():
			return ""
		case <-deadline:
			return expired
		case <-time.After(wait):
		}
		// Not cut off by Cancel: the site gives the token once, so a lost answer would leave it with a
		// PC nobody has. connected() gives it back.
		claim, stop := context.WithTimeout(context.WithoutCancel(ctx), claimTimeout)
		status, token, user := e.site.ClaimLink(claim, start.DeviceCode)
		stop()
		switch status {
		case client.LinkApproved:
			return e.connected(l, token, user)
		case client.LinkCancelled:
			return "Connecting was cancelled in the browser."
		case client.LinkExpired:
			return expired
		}
	}
}

func (e *Engine) connected(l *linking, token, user string) string {
	secret, err := e.sys.Protect([]byte(token))
	e.mu.Lock()
	if err != nil || e.linking != l {
		// Cancelled at the last moment, or it can't be kept: don't leave the site with a PC nobody has.
		e.mu.Unlock()
		e.site.Disconnect(context.Background(), token)
		if err != nil {
			e.log.Printf("encrypt the connection: %v", err)
			return "Windows could not store the connection safely, so it was not kept."
		}
		return ""
	}
	first := !e.set.AutostartSet
	e.set.Site, e.set.Token, e.set.User = e.site.Base(), secret, user
	e.set.WasConnected, e.set.AutostartSet = false, true
	_ = e.save()
	e.session, e.problem = newSession(token), noProblem
	e.session.pinged = e.opts.Now()
	e.forgetFiles()
	e.mu.Unlock()
	e.log.Printf("connected")
	if first && e.sys.FirstConnect != nil {
		e.sys.FirstConnect()
	}
	return ""
}

// CancelConnect stops waiting for the browser.
func (e *Engine) CancelConnect() {
	e.mu.Lock()
	if e.linking != nil {
		e.linking.cancel()
		e.linking = nil
	}
	e.mu.Unlock()
	e.changed()
}

// OpenLink opens the site's connect page again.
func (e *Engine) OpenLink() error {
	e.mu.Lock()
	url := ""
	if e.linking != nil {
		url = e.linking.url
	}
	e.mu.Unlock()
	if url == "" {
		return nil
	}
	return e.sys.OpenURL(url)
}

// OpenLedger opens the site.
func (e *Engine) OpenLedger() error { return e.sys.OpenURL(e.site.Base() + "/dashboard") }

// OpenDownload opens the site's page with the newest version.
func (e *Engine) OpenDownload() error { return e.sys.OpenURL(e.site.Base() + "/setup") }

// Disconnect forgets the connection here and on the site.
func (e *Engine) Disconnect() {
	e.mu.Lock()
	s := e.session
	e.end(false)
	e.mu.Unlock()
	e.changed()
	if s == nil {
		return
	}
	e.log.Printf("disconnected")
	go func() {
		ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
		defer cancel()
		if r, outcome := e.site.Disconnect(ctx, s.token); outcome != client.OK && outcome != client.Disconnected {
			e.log.Printf("the site still lists this PC (%s); it can be removed in Settings there", r.Reason())
		}
	}()
}

// Cleanup is for the uninstaller: it takes the app's own addon out of the game folders and
// disconnects this PC.
func (e *Engine) Cleanup(ctx context.Context) {
	e.look()
	e.mu.Lock()
	dirs, s := e.syncedDirs(false), e.session
	e.mu.Unlock()
	for _, dir := range dirs {
		if err := gamesync.Remove(dir); err != nil {
			e.log.Printf("take the data out of the game: %v", err)
		}
	}
	if s != nil {
		e.site.Disconnect(ctx, s.token)
	}
	e.mu.Lock()
	e.end(false)
	e.mu.Unlock()
}

// end drops the session; the caller holds mu.
func (e *Engine) end(bySite bool) {
	if e.session == nil {
		return
	}
	e.session.cancel()
	e.session, e.problem = nil, noProblem
	e.set.Token, e.set.User, e.set.WasConnected = nil, "", bySite
	_ = e.save()
	e.forgetFiles()
}

// forgetFiles makes every file due again: the next account may be another one, which has none of it.
// The caller holds mu.
func (e *Engine) forgetFiles() {
	_ = e.sent.Clear()
	for _, g := range e.games {
		for _, f := range g.files {
			f.pending, f.fails, f.next = true, 0, time.Time{}
		}
	}
}

// UploadNow sends every game's files at once: also unchanged ones, and also while the game runs
// (what it last wrote).
func (e *Engine) UploadNow() {
	e.mu.Lock()
	e.force = true
	e.mu.Unlock()
	e.poke()
}

// SetOnReload switches uploading while the game runs.
func (e *Engine) SetOnReload(on bool) error {
	return e.setting(func() { e.set.OnReload = on })
}

// SetSync switches sending positions and prices to the game; off takes them out again.
func (e *Engine) SetSync(on bool) error {
	return e.setting(func() { e.set.NoSync = !on })
}

// SetAccount pins a game's WoW account, or with "" goes back to the one played last.
func (e *Engine) SetAccount(game, key string) error {
	return e.setting(func() {
		accounts := map[string]string{}
		for g, k := range e.set.Accounts {
			accounts[g] = k
		}
		if key == "" {
			delete(accounts, game)
		} else {
			accounts[game] = key
		}
		e.set.Accounts = accounts
	})
}

// ErrNotWow is shown to the user.
var ErrNotWow = errors.New("That is not a World of Warcraft folder, or the game was never played from it. Pick the folder that has _retail_ in it.") //nolint:staticcheck

// SetWowDir uses the folder the user picked.
func (e *Engine) SetWowDir(picked string) error {
	root, ok := wow.RootOf(picked)
	if !ok {
		return ErrNotWow
	}
	return e.setting(func() { e.set.WowDir = root })
}

func (e *Engine) setting(change func()) error {
	e.mu.Lock()
	change()
	err := e.save()
	e.mu.Unlock()
	e.changed()
	e.poke()
	return err
}
