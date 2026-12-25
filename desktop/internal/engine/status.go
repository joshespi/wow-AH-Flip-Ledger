package engine

import (
	"net/url"
	"path/filepath"
	"strconv"
	"time"

	"wowflipledger/desktop/internal/client"
	"wowflipledger/desktop/internal/wow"
)

// Status is everything the window shows, in the words it shows.
type Status struct {
	Connected bool   `json:"connected"`
	User      string `json:"user"`
	// Linking: the browser page is waiting for the user; Code is on it (empty until the site answered).
	Linking bool   `json:"linking"`
	Code    string `json:"code"`
	// Message is the one line above the games; Attention means the user has to do something.
	Message   string       `json:"message"`
	Attention bool         `json:"attention"`
	Update    bool         `json:"update"`
	Busy      bool         `json:"busy"`
	Games     []GameStatus `json:"games"`
	WowDir    string       `json:"wowDir"`
	OnReload  bool         `json:"onReload"`
	Sync      bool         `json:"sync"`
	// Site is set when the app was built for another site than the real one.
	Site string `json:"site"`
}

type GameStatus struct {
	Game  string `json:"game"`
	Label string `json:"label"`
	Text  string `json:"text"`
	Bad   bool   `json:"bad"`
	// Note is about the data in the game; empty while there is nothing to say.
	Note string `json:"note"`
	// Accounts is only filled when there are several to pick from.
	Accounts []AccountChoice `json:"accounts"`
	Account  string          `json:"account"` // the pinned one, "" for the one played last
}

type AccountChoice struct {
	Key  string `json:"key"`
	Name string `json:"name"`
}

// Status is a snapshot for the window.
func (e *Engine) Status() Status {
	e.mu.Lock()
	defer e.mu.Unlock()

	s := Status{Connected: e.session != nil, User: e.set.User, WowDir: e.root, OnReload: e.set.OnReload, Sync: !e.set.NoSync, Games: []GameStatus{}}
	if u, err := url.Parse(e.site.Base()); err == nil && client.IsLocal(u.Hostname()) {
		s.Site = u.Host
	}
	if e.linking != nil {
		s.Linking, s.Code = true, e.linking.code
	}
	for _, g := range e.games {
		gs := e.gameStatus(g)
		s.Attention = s.Attention || (gs.Bad && s.Connected)
		s.Games = append(s.Games, gs)
		for _, f := range g.files {
			s.Busy = s.Busy || f.sending
		}
	}

	switch {
	case s.Linking:
		s.Message = "Asking the site for a code…"
		if s.Code != "" {
			s.Message = "Click Connect on the page that opened in your browser. Check that it shows this code:"
		}
	case !s.Connected && e.linkNote != "":
		s.Message, s.Attention = e.linkNote, true
	case !s.Connected && e.set.WasConnected:
		s.Message, s.Attention = "The site disconnected this PC. Connect again to keep uploading.", true
	case !s.Connected:
		s.Message = "Connect this PC to your ledger once. After that it uploads by itself when you close WoW."
	case e.problem == updateNeeded:
		s.Message, s.Attention, s.Update = "This version of the app is too old for the site. Download the new one.", true, true
	case e.problem == blocked:
		s.Message, s.Attention = "The site is not accepting uploads from this PC. Open your ledger and check that your email is confirmed.", true
	case e.root == "":
		s.Message, s.Attention = "World of Warcraft was not found on this PC. Pick its folder below.", true
	case e.problem == offline:
		s.Message = "The site can't be reached. The app keeps trying."
	case e.latest != "":
		s.Message, s.Update = "Version "+e.latest+" of the app is out.", true
	}
	return s
}

// gameStatus is one game's line; the caller holds mu.
func (e *Engine) gameStatus(g game) GameStatus {
	s := GameStatus{Game: g.name, Label: wow.GameLabel(g.name), Accounts: []AccountChoice{}}
	if len(g.accounts) > 1 {
		for _, a := range g.accounts {
			s.Accounts = append(s.Accounts, AccountChoice{Key: a.Key, Name: accountName(a, g.accounts)})
			if a.Key == e.set.Accounts[g.name] {
				s.Account = a.Key
			}
		}
	}
	if len(g.account.Files) == 0 {
		s.Text = "Nothing to upload yet. Install the WoW Flip Ledger addon and play once."
		return s
	}
	if f := e.feeds[g.account.Install.Dir]; f != nil && e.session != nil && !e.set.NoSync {
		s.Note = f.note(e.opts.Now())
	}

	var last time.Time
	var sales int
	var refused string
	sending, pending, retrying := false, false, false
	for _, f := range g.account.Files {
		fs := g.files[f.Path]
		sending = sending || fs.sending
		pending = pending || fs.pending
		retrying = retrying || (fs.pending && fs.fails > 0)
		sent, ok := e.sent.Get(f.Path)
		switch {
		case !ok:
		case sent.Rejected:
			refused = sent.Message
			if refused == "" {
				refused = "no reason given"
			}
		default:
			// Files of one session go up moments apart: one line for both.
			if last.IsZero() || absDuration(sent.At.Sub(last)) < 10*time.Minute {
				sales += sent.NewSales
			} else if sent.At.After(last) {
				sales = sent.NewSales
			}
			if sent.At.After(last) {
				last = sent.At
			}
		}
	}

	switch {
	case sending:
		s.Text = "Uploading…"
	case g.running && !e.set.OnReload:
		s.Text = "Waiting for WoW to close"
	case retrying:
		s.Text = "Not uploaded yet, will try again"
	case pending && e.session != nil:
		s.Text = "Waiting to upload"
	case pending:
		s.Text = "Ready to upload"
	case refused != "":
		s.Text, s.Bad = "The site refused the file: "+refused, true
	default:
		s.Text = "Uploaded " + when(last, e.opts.Now()) + ", " + count(sales)
	}
	return s
}

func absDuration(d time.Duration) time.Duration { return max(d, -d) }

func accountName(a wow.Account, all []wow.Account) string {
	for _, b := range all {
		if b.Install.Dir != a.Install.Dir {
			return a.Name + " (" + filepath.Base(a.Install.Dir) + ")"
		}
	}
	return a.Name
}

func when(t, now time.Time) string {
	t, now = t.Local(), now.Local()
	if t.YearDay() == now.YearDay() && t.Year() == now.Year() {
		return t.Format("3:04 PM")
	}
	return t.Format("Jan 2, 3:04 PM")
}

func count(sales int) string {
	switch sales {
	case 0:
		return "no new sales"
	case 1:
		return "1 new sale"
	}
	return strconv.Itoa(sales) + " new sales"
}
