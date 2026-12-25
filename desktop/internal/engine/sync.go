package engine

import (
	"context"
	"fmt"
	"math/rand/v2"
	"os"
	"path/filepath"
	"time"

	"wowflipledger/desktop/internal/client"
	"wowflipledger/desktop/internal/fsx"
	"wowflipledger/desktop/internal/state"
	"wowflipledger/desktop/internal/wow"
)

// game is what the last check found for one game.
type game struct {
	name     string
	accounts []wow.Account
	account  wow.Account // the one sent; zero when no account has a data file yet
	running  bool
	files    map[string]*fileState // by path
}

type fileState struct {
	sending bool
	pending bool // differs from what the site has
	fails   int
	next    time.Time // not before
}

// Tick checks everything once and uploads what is due.
func (e *Engine) Tick(ctx context.Context) {
	defer e.changed()
	games := e.look()

	e.mu.Lock()
	s, force := e.session, e.force
	e.force = false
	onReload := e.set.OnReload
	e.mu.Unlock()
	e.unsync()
	if s == nil {
		return
	}
	// Ends with the app or with the session, whichever is first.
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	defer context.AfterFunc(s.ctx, cancel)()

	if !e.ping(ctx, s, force) {
		return
	}
	for _, g := range games {
		if g.running && !onReload && !force {
			continue
		}
		for _, f := range g.account.Files {
			if ctx.Err() != nil {
				return
			}
			if !e.send(ctx, s, g, f, force) {
				return
			}
		}
	}
	e.sync(ctx, s, games, force)
}

// look finds the games, their accounts and whether they are running, and keeps that for Status.
func (e *Engine) look() []game {
	e.mu.Lock()
	picked, pinned := e.set.WowDir, e.set.Accounts
	old := map[string]*fileState{}
	for _, g := range e.games {
		for path, f := range g.files {
			old[path] = f
		}
	}
	e.mu.Unlock()

	roots := []string{picked}
	if picked == "" {
		roots = e.sys.Roots()
	}
	installs := wow.FindInstalls(roots)
	programs, err := e.sys.Programs()
	if err != nil {
		e.log.Printf("list running programs: %v", err)
	}

	var games []game
	for _, name := range wow.Games {
		g := game{name: name, files: map[string]*fileState{}}
		found := false
		for _, in := range installs {
			if in.Game == name {
				found = true
				g.accounts = append(g.accounts, wow.Accounts(in)...)
			}
		}
		if !found {
			continue
		}
		if a, ok := wow.Choose(g.accounts, pinned[name]); ok {
			g.account = a
			// Not knowing what runs counts as running: a file is never read while the game may write it.
			g.running = err != nil || wow.IsRunning(a.Install, programs)
		}
		for _, f := range g.account.Files {
			fs := old[f.Path]
			if fs == nil {
				fs = &fileState{}
			}
			sent, known := e.sent.Get(f.Path)
			e.mu.Lock()
			// A failed upload stays due, also when "Upload now" sent a file the site already had.
			fs.pending = fs.fails > 0 || !known || sent.Mtime != f.Info.ModTime().UnixNano() || sent.Size != f.Info.Size()
			e.mu.Unlock()
			g.files[f.Path] = fs
		}
		games = append(games, g)
	}

	root := picked
	if root == "" && len(installs) > 0 {
		root = filepath.Dir(installs[0].Dir)
	}
	if len(installs) == 0 {
		root = ""
	}
	e.mu.Lock()
	if root != e.root {
		e.log.Printf("WoW folder: %d games found", len(games))
	}
	e.games, e.root, e.installs = games, root, installs
	e.mu.Unlock()
	return games
}

// ping checks the connection now and then, so a disconnect made on the site shows without an upload.
// False means there is no point in uploading now.
func (e *Engine) ping(ctx context.Context, s *session, force bool) bool {
	e.mu.Lock()
	every := e.opts.PingEvery
	if e.problem == offline {
		every = min(every, e.opts.OfflinePing)
	}
	due := force || e.opts.Now().Sub(s.pinged) >= every
	stopped := e.problem == updateNeeded || e.problem == blocked
	if due {
		s.pinged = e.opts.Now()
	}
	e.mu.Unlock()
	if !due {
		// Waiting is over when the next ping gets through.
		return !stopped
	}
	r, outcome := e.site.Ping(ctx, s.token)
	if outcome == client.OK {
		e.mu.Lock()
		if e.session == s && r.User != "" && r.User != e.set.User {
			e.set.User = r.User
			_ = e.save()
		}
		e.latest = ""
		if e.site.NewerThanThis(r.Latest) {
			e.latest = r.Latest
		}
		e.mu.Unlock()
	}
	return e.answered(ctx, s, r, outcome)
}

// answered records what a request says about the connection. False means stop for now.
func (e *Engine) answered(ctx context.Context, s *session, r client.Result, outcome client.Outcome) bool {
	if ctx.Err() != nil {
		return false
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.session != s {
		return false
	}
	was := e.problem
	switch outcome {
	case client.OK, client.Rejected:
		e.problem = noProblem
		return true
	case client.Retry:
		if r.HTTPStatus == 429 {
			return true // the site is fine; only this kind of request has to wait
		}
		e.problem = offline
		if was != offline {
			e.log.Printf("site not reachable: %s", r.Reason())
		}
		// No answer at all: the other files would only time out too.
		return r.Err == nil
	case client.Disconnected:
		e.log.Printf("the site disconnected this PC")
		e.end(true)
		return false
	case client.UpdateNeeded:
		e.problem = updateNeeded
	default:
		e.problem = blocked
	}
	if was != e.problem {
		e.log.Printf("the site refused the app: %s", r.Reason())
	}
	// Ask again after BlockedWait, not at the usual pace.
	s.pinged = e.opts.Now().Add(e.opts.BlockedWait - e.opts.PingEvery)
	return false
}

// send uploads one file if it is due. False means stop for now.
func (e *Engine) send(ctx context.Context, s *session, g game, f wow.File, force bool) bool {
	fs := g.files[f.Path]
	e.mu.Lock()
	due := force || (fs.pending && !e.opts.Now().Before(fs.next))
	if due {
		fs.sending = true
	}
	e.mu.Unlock()
	if !due {
		return true
	}
	defer func() {
		e.mu.Lock()
		fs.sending = false
		e.mu.Unlock()
		e.changed()
	}()

	if f.Info.Size() > e.opts.MaxBytes {
		e.done(s, fs, f, f.Info, state.Entry{Rejected: true, Message: fmt.Sprintf("the file is over %d MB", e.opts.MaxBytes>>20)})
		return true
	}
	data, info, ok := e.readStable(ctx, f.Path)
	if !ok {
		return ctx.Err() == nil // still being written: the next check tries again
	}
	sum := fsx.SHA256Hex(data)
	e.mu.Lock()
	retry := fs.fails > 0
	e.mu.Unlock()
	if sent, known := e.sent.Get(f.Path); known && !force && !retry && sent.SHA256 == sum {
		e.done(s, fs, f, info, sent) // saved again without a change
		return true
	}
	e.changed()

	r, outcome := e.site.Upload(ctx, s.token, data, info.ModTime(), g.name)
	switch outcome {
	case client.OK:
		e.log.Printf("%s: uploaded, %d new sales", f.Label, r.Counts.Sales.New)
		e.done(s, fs, f, info, state.Entry{SHA256: sum, NewSales: r.Counts.Sales.New})
		e.refreshFeed(g.name)
	case client.Rejected:
		e.log.Printf("%s: refused by the site: %s", f.Label, r.Reason())
		e.done(s, fs, f, info, state.Entry{SHA256: sum, Rejected: true, Message: r.Message})
	case client.Retry:
		if ctx.Err() == nil {
			e.mu.Lock()
			fs.fails++
			fs.pending = true
			wait := max(e.backoff(fs.fails), r.RetryAfter)
			// From now, not from the start of the upload, which can take a while itself.
			fs.next = e.opts.Now().Add(wait)
			e.mu.Unlock()
			e.log.Printf("%s: upload failed (%s), next try in %s", f.Label, r.Reason(), wait.Round(time.Second))
		}
	}
	return e.answered(ctx, s, r, outcome)
}

// done keeps the outcome for the file as it was read. Nothing is kept for a session that has ended.
func (e *Engine) done(s *session, fs *fileState, f wow.File, info os.FileInfo, entry state.Entry) {
	entry.Mtime, entry.Size = info.ModTime().UnixNano(), info.Size()
	if entry.At.IsZero() {
		entry.At = e.opts.Now()
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.session != s {
		return
	}
	fs.pending, fs.fails, fs.next = false, 0, time.Time{}
	if err := e.sent.Set(f.Path, entry); err != nil {
		e.log.Printf("state not saved: %v", err)
	}
}

func (e *Engine) backoff(fails int) time.Duration {
	d := e.opts.BackoffBase
	for i := 1; i < fails && d < e.opts.BackoffMax; i++ {
		d *= 2
	}
	d = min(d, e.opts.BackoffMax)
	return d + rand.N(d/5+1) // up to +20%, so PCs don't all come back at once
}

// readStable waits until the file has stopped changing, reads it, and checks it did not change
// meanwhile.
func (e *Engine) readStable(ctx context.Context, path string) ([]byte, os.FileInfo, bool) {
	deadline := time.Now().Add(e.opts.StableTimeout)
	var last os.FileInfo
	for same := 0; same < e.opts.StableChecks; {
		info, err := os.Lstat(path)
		if err != nil || !info.Mode().IsRegular() || time.Now().After(deadline) {
			return nil, nil, false
		}
		if last != nil && unchanged(info, last) {
			same++
		} else {
			same = 0
		}
		last = info
		if same < e.opts.StableChecks {
			select {
			case <-ctx.Done():
				return nil, nil, false
			case <-time.After(e.opts.StableInterval):
			}
		}
	}
	if last.Size() > e.opts.MaxBytes {
		return nil, nil, false // grew since it was listed: the next check refuses it by size
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, nil, false
	}
	after, err := os.Lstat(path)
	return data, last, err == nil && unchanged(after, last) && int64(len(data)) == last.Size()
}

func unchanged(a, b os.FileInfo) bool {
	return a.Size() == b.Size() && a.ModTime().Equal(b.ModTime())
}
