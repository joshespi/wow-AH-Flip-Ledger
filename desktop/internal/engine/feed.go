package engine

import (
	"context"
	"errors"
	"path/filepath"
	"slices"
	"time"

	"wowflipledger/desktop/internal/client"
	"wowflipledger/desktop/internal/gamesync"
	"wowflipledger/desktop/internal/wow"
)

// feed is the site's data in one game: written after each upload, at startup and every hour, but only
// while that game is closed, since it reads the file when it starts.
type feed struct {
	game  string
	at    time.Time // written; zero before the first time
	next  time.Time // not before
	fails int
	err   error
}

func (f *feed) note(now time.Time) string {
	switch {
	case errors.Is(f.err, gamesync.ErrNoAddon):
		return "Install the WoW Flip Ledger addon to see your positions in the game."
	case f.err != nil:
		return "Positions and prices could not be put into the game."
	case !f.at.IsZero():
		return "Positions and prices in the game are from " + when(f.at, now) + "."
	}
	return ""
}

// refreshFeed makes a game's data due: an upload changes positions.
func (e *Engine) refreshFeed(game string) {
	e.mu.Lock()
	defer e.mu.Unlock()
	for _, f := range e.feeds {
		if f.game == game {
			f.next, f.fails = time.Time{}, 0
		}
	}
}

// sync writes what is due for the account each game uploads from.
func (e *Engine) sync(ctx context.Context, s *session, games []game, force bool) {
	for _, g := range games {
		in := g.account.Install
		if in.Dir == "" || ctx.Err() != nil {
			continue
		}
		e.mu.Lock()
		f := e.feeds[in.Dir]
		if f == nil {
			f = &feed{game: g.name}
			e.feeds[in.Dir] = f
		}
		due := !e.set.NoSync && !g.running && (force || !e.opts.Now().Before(f.next))
		e.mu.Unlock()
		if !due {
			continue
		}

		text, r, outcome := e.site.Feed(ctx, s.token, g.name)
		if ctx.Err() != nil {
			return
		}
		if outcome != client.OK {
			e.feedFailed(f, r, outcome)
			// Only what is about the whole connection; a refused feed must not stop uploads.
			if (outcome == client.Retry || outcome == client.Disconnected || outcome == client.UpdateNeeded) && !e.answered(ctx, s, r, outcome) {
				return
			}
			continue
		}
		// Looked up again: uploads may have taken minutes, and the game may have started since.
		if e.isRunning(in) {
			continue
		}
		err := e.put(s, in, text)
		if errors.Is(err, errUnwanted) {
			return
		}
		e.mu.Lock()
		if err != nil && (f.err == nil || f.err.Error() != err.Error()) {
			e.log.Printf("%s: data not put into the game: %v", g.name, err)
		}
		f.err, f.fails, f.next = err, 0, e.opts.Now().Add(e.opts.FeedEvery)
		if err == nil {
			f.at = e.opts.Now()
		}
		e.mu.Unlock()
		e.changed()
	}
}

// errUnwanted means the user disconnected or switched it off meanwhile.
var errUnwanted = errors.New("not wanted any more")

// put writes the text into the game. It holds mu, so disconnecting or switching off can't happen halfway.
func (e *Engine) put(s *session, in wow.Install, text string) error {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.session != s || e.set.NoSync {
		return errUnwanted
	}
	// Before the write, so the data can always be found again to take it out.
	if !slices.Contains(e.set.SyncDirs, in.Dir) {
		e.set.SyncDirs = append(e.set.SyncDirs, in.Dir)
		if err := e.save(); err != nil {
			e.set.SyncDirs = e.set.SyncDirs[:len(e.set.SyncDirs)-1]
			return err
		}
	}
	return gamesync.Write(in.Dir, in.Game, text)
}

func (e *Engine) feedFailed(f *feed, r client.Result, outcome client.Outcome) {
	e.mu.Lock()
	defer e.mu.Unlock()
	f.fails++
	wait := max(e.backoff(f.fails), r.RetryAfter)
	if outcome != client.Retry {
		wait = e.opts.BlockedWait
	}
	f.next = e.opts.Now().Add(wait)
	e.log.Printf("%s: no data for the game (%s), next try in %s", f.game, r.Reason(), wait.Round(time.Second))
}

// syncedDirs are the installs the app's addon has to leave: all of them, or while the data is wanted
// only those that are no longer used (another WoW folder was picked). The caller holds mu.
func (e *Engine) syncedDirs(wanted bool) []string {
	var current, dirs []string
	for _, in := range e.installs {
		current = append(current, in.Dir)
	}
	if !wanted {
		dirs = current
	}
	for _, dir := range e.set.SyncDirs {
		if !slices.Contains(current, dir) {
			dirs = append(dirs, dir)
		}
	}
	return dirs
}

// unsync takes the data out of every game that is closed when it is not wanted there: switched off, no
// longer connected (it may be somebody else's ledger next), or not the WoW folder in use.
func (e *Engine) unsync() {
	e.mu.Lock()
	wanted := e.session != nil && !e.set.NoSync
	dirs := e.syncedDirs(wanted)
	if !wanted {
		clear(e.feeds)
	}
	e.mu.Unlock()
	for _, dir := range dirs {
		if !gamesync.Present(dir) || e.isRunning(wow.Install{Dir: dir}) {
			continue
		}
		err := gamesync.Remove(dir)
		e.mu.Lock()
		if err != nil {
			// Tried again at every check, so only a new reason is worth a line.
			if e.stuck[dir] != err.Error() {
				e.log.Printf("%s: data not taken out of the game: %v", filepath.Base(dir), err)
			}
			e.stuck[dir] = err.Error()
		} else {
			e.log.Printf("%s: data taken out of the game", filepath.Base(dir))
			delete(e.stuck, dir)
			e.set.SyncDirs = slices.DeleteFunc(e.set.SyncDirs, func(d string) bool { return d == dir })
			_ = e.save()
		}
		e.mu.Unlock()
	}
}

func (e *Engine) isRunning(in wow.Install) bool {
	programs, err := e.sys.Programs()
	return err != nil || wow.IsRunning(in, programs)
}
