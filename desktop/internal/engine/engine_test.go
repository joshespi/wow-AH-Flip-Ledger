package engine

import (
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"hash/adler32"
	"io"
	"io/fs"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"wowflipledger/desktop/internal/client"
)

const token = "12|wfl_abcdefghijklmnopqrstuvwxyz"

type sent struct{ game, body, mtime string }

// site is a fake of src/routes/api.php.
type site struct {
	*httptest.Server
	mu      sync.Mutex
	link    int            // status of the next claims
	status  map[string]int // path => status, 200 when missing
	uploads []sent
	calls   map[string]int
	during  func() // runs inside an upload
	claimed func() // runs inside a claim
	latest  string // version the ping names
}

func newSite(t *testing.T) *site {
	s := &site{link: 202, status: map[string]int{}, calls: map[string]int{}}
	s.Server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path := r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v1")
		s.mu.Lock()
		s.calls[path]++
		status, link, during := s.status[path], s.link, s.during
		s.mu.Unlock()
		if status == 0 {
			status = 200
		}
		if !strings.HasSuffix(path, "/link") && path != "POST /link/token" && r.Header.Get("Authorization") != "Bearer "+token {
			status = 401
		}
		if status != 200 {
			w.WriteHeader(status)
			_, _ = io.WriteString(w, `{"message":"no good"}`)
			return
		}
		switch path {
		case "POST /link":
			fmt.Fprintf(w, `{"device_code":"dev","user_code":"AAAA-BBBB","url":"%s/link/AAAA-BBBB","expires_in":600,"interval":3}`, s.URL)
		case "POST /link/token":
			s.mu.Lock()
			claimed := s.claimed
			s.mu.Unlock()
			if claimed != nil {
				claimed()
			}
			w.WriteHeader(link)
			if link == 200 {
				fmt.Fprintf(w, `{"status":"approved","token":"%s","user":"Josh"}`, token)
			}
		case "POST /ingest":
			zr, err := gzip.NewReader(r.Body)
			if err != nil {
				t.Error(err)
				return
			}
			body, _ := io.ReadAll(zr)
			s.mu.Lock()
			s.uploads = append(s.uploads, sent{r.Header.Get("X-Wow-Game"), string(body), r.Header.Get("X-File-Mtime")})
			s.mu.Unlock()
			if during != nil {
				during()
			}
			_, _ = io.WriteString(w, `{"status":"ok","counts":{"sales":{"seen":9,"new":7}}}`)
		case "GET /addon-feed":
			game := r.URL.Query().Get("game")
			body := "WFL1:" + game + ":1:2"
			fmt.Fprintf(w, `{"status":"ok","game":"%s","feed":"%s:%08x"}`, game, body, adler32.Checksum([]byte(body)))
		default:
			s.mu.Lock()
			latest := s.latest
			s.mu.Unlock()
			fmt.Fprintf(w, `{"status":"ok","user":"Josh","latest_version":"%s"}`, latest)
		}
	}))
	t.Cleanup(s.Close)
	return s
}

func (s *site) answer(path string, status int) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.status[path] = status
}

func (s *site) count(path string) int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.calls[path]
}

// got returns the uploads since the last call as "game:body".
func (s *site) got() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	var out []string
	for _, u := range s.uploads {
		out = append(out, u.game+":"+u.body)
	}
	s.uploads = nil
	return strings.Join(out, " ")
}

type lines struct {
	mu sync.Mutex
	b  strings.Builder
}

func (l *lines) Printf(format string, args ...any) {
	l.mu.Lock()
	defer l.mu.Unlock()
	fmt.Fprintf(&l.b, format+"\n", args...)
}

func (l *lines) String() string {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.b.String()
}

type env struct {
	t       *testing.T
	site    *site
	wow     string
	dir     string
	log     *lines
	now     time.Time
	running []string
	scanErr error
	opened  chan string
	firsts  int
	*Engine
}

func newEnv(t *testing.T) *env {
	e := &env{t: t, site: newSite(t), wow: t.TempDir(), dir: t.TempDir(), log: &lines{},
		now: time.Date(2026, 12, 24, 22, 42, 0, 0, time.Local), opened: make(chan string, 9)}
	e.start()
	return e
}

func mirror(b []byte) ([]byte, error) { // stands in for DPAPI
	out := make([]byte, len(b))
	for i, c := range b {
		out[i] = c ^ 0x55
	}
	return out, nil
}

// start is a (re)start of the app with what it kept.
func (e *env) start() {
	c, err := client.New(e.site.URL, "1.0.0")
	if err != nil {
		e.t.Fatal(err)
	}
	e.Engine = New(e.dir, c, System{
		PCName: "MY-PC", Roots: func() []string { return []string{e.wow} },
		Programs: func() ([]string, error) { return e.running, e.scanErr },
		Protect:  mirror, Unprotect: mirror,
		OpenURL:      func(u string) error { e.opened <- u; return nil },
		FirstConnect: func() { e.firsts++ },
	}, e.log, Options{StableInterval: time.Millisecond, StableTimeout: 50 * time.Millisecond, LinkInterval: time.Millisecond, Now: func() time.Time { return e.now }})
}

func (e *env) connect() {
	e.t.Helper()
	e.site.mu.Lock()
	e.site.link = 200
	e.site.mu.Unlock()
	if err := e.Connect(); err != nil {
		e.t.Fatal(err)
	}
	e.waitFor(func(s Status) bool { return s.Connected && !s.Linking })
}

func (e *env) waitFor(ok func(Status) bool) Status {
	e.t.Helper()
	for range 2000 {
		if s := e.Status(); ok(s) {
			return s
		}
		time.Sleep(time.Millisecond)
	}
	e.t.Fatalf("never happened; status %+v\nlog:\n%s", e.Status(), e.log)
	return Status{}
}

func (e *env) path(folder, account, file string) string {
	return filepath.Join(e.wow, folder, "WTF", "Account", account, "SavedVariables", file)
}

func (e *env) write(folder, file, body string) { e.writeFor("ME#1", folder, file, body) }

func (e *env) writeFor(account, folder, file, body string) {
	e.t.Helper()
	p := e.path(folder, account, file)
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		e.t.Fatal(err)
	}
	if err := os.WriteFile(p, []byte(body), 0o644); err != nil {
		e.t.Fatal(err)
	}
	if err := os.Chtimes(p, e.now, e.now); err != nil {
		e.t.Fatal(err)
	}
}

func (e *env) run(folder string) { e.running = []string{filepath.Join(e.wow, folder, "Wow.exe")} }

func (e *env) tick(want string) {
	e.t.Helper()
	e.Tick(context.Background())
	if got := e.site.got(); got != want {
		e.t.Fatalf("uploaded %q, want %q\nlog:\n%s", got, want, e.log)
	}
}

func (e *env) text(game, want string) {
	e.t.Helper()
	for _, g := range e.Status().Games {
		if g.Game == game {
			if g.Text != want {
				e.t.Errorf("%s says %q, want %q", game, g.Text, want)
			}
			return
		}
	}
	e.t.Errorf("%s is not listed", game)
}

func (e *env) message(part string, attention bool) {
	e.t.Helper()
	if s := e.Status(); !strings.Contains(s.Message, part) || (part == "") != (s.Message == "") || s.Attention != attention {
		e.t.Errorf("message %q (attention %v), want %q (%v)", s.Message, s.Attention, part, attention)
	}
}

const (
	addon = "WowFlipLedger.lua"
	tsm   = "TradeSkillMaster.lua"
)

func TestConnectThenUploadEverythingOnce(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "a1")
	e.write("_retail_", tsm, "t1")
	e.write("_classic_era_", addon, "c1")
	e.tick("")
	e.message("Connect this PC", false)
	e.text("retail", "Ready to upload")

	e.connect()
	if u := <-e.opened; u != e.site.URL+"/link/AAAA-BBBB" {
		t.Errorf("opened %q", u)
	}
	e.tick("retail:t1 retail:a1 classic:c1")
	e.message("", false)
	e.text("retail", "Uploaded 10:42 PM, 14 new sales")
	e.tick("")

	// A restart remembers the connection and what was sent.
	e.start()
	e.tick("")
	if s := e.Status(); !s.Connected || s.User != "Josh" {
		t.Errorf("after a restart: %+v", s)
	}
	e.now = e.now.Add(24 * time.Hour)
	e.text("retail", "Uploaded Dec 24, 10:42 PM, 14 new sales")
	if e.firsts != 1 {
		t.Errorf("first connect ran %d times", e.firsts)
	}
}

func TestWaitsForThatGameToClose(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.write("_forever_", addon, "f1")
	e.connect()
	e.run("_forever_")
	e.tick("retail:r1")
	e.text("forever", "Waiting for WoW to close")

	// Both open: nothing goes. Then one closes.
	e.now = e.now.Add(time.Minute)
	e.write("_retail_", addon, "r2")
	e.running = append(e.running, filepath.Join(e.wow, "_retail_", "Wow.exe"))
	e.tick("")
	e.run("_retail_")
	e.tick("forever:f1")
	e.running = nil
	e.tick("retail:r2")
}

func TestNotKnowingWhatRunsMeansWaiting(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.scanErr = errors.New("no")
	e.tick("")
	e.scanErr = nil
	e.tick("retail:r1")
}

func TestOnReloadUploadsWhileTheGameRuns(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.run("_retail_")
	e.tick("")
	if err := e.SetOnReload(true); err != nil {
		t.Fatal(err)
	}
	e.tick("retail:r1")
	e.start()
	if !e.Status().OnReload {
		t.Error("the switch was not kept")
	}
}

func TestCatchesUpAfterACrash(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.tick("retail:r1")
	// The game wrote while the app was not running.
	e.now = e.now.Add(time.Hour)
	e.write("_retail_", addon, "r2")
	e.start()
	e.tick("retail:r2")
}

func TestSavedAgainWithoutAChangeIsNotSent(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.tick("retail:r1")
	e.now = e.now.Add(time.Minute)
	e.write("_retail_", addon, "r1")
	e.tick("")
	e.text("retail", "Uploaded 10:42 PM, 7 new sales")
	e.UploadNow()
	e.tick("retail:r1")
}

func TestAFileStillBeingWrittenWaits(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r")
	e.connect()
	stop, done := make(chan struct{}), make(chan struct{})
	go func() {
		defer close(done)
		f, err := os.OpenFile(e.path("_retail_", "ME#1", addon), os.O_APPEND|os.O_WRONLY, 0)
		if err != nil {
			t.Error(err)
			return
		}
		defer f.Close()
		for {
			select {
			case <-stop:
				return
			default:
				_, _ = f.WriteString("x")
			}
		}
	}()
	e.tick("")
	close(stop)
	<-done
	e.Tick(context.Background())
	if got := e.site.got(); !strings.HasPrefix(got, "retail:rx") {
		t.Errorf("got %.20q", got)
	}
}

func TestOfflineThenBack(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.site.answer("POST /ingest", 503)
	e.tick("")
	e.message("can't be reached", false)
	e.text("retail", "Not uploaded yet, will try again")

	e.site.answer("POST /ingest", 200)
	e.tick("") // too soon
	e.now = e.now.Add(20 * time.Second)
	e.tick("retail:r1")
	e.message("", false)
}

func TestOfflineClearsWithNothingToSend(t *testing.T) {
	e := newEnv(t)
	e.connect()
	e.now = e.now.Add(31 * time.Minute)
	e.write("_retail_", addon, "r1")
	e.site.answer("GET /ping", 502)
	e.site.answer("POST /ingest", 502)
	e.tick("")
	e.message("can't be reached", false)
	if err := os.RemoveAll(e.path("_retail_", "ME#1", addon)); err != nil {
		t.Fatal(err)
	}
	e.site.answer("GET /ping", 200)
	e.now = e.now.Add(3 * time.Minute)
	e.tick("")
	e.message("", false)
}

func TestDisconnectedOnTheSite(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.tick("retail:r1")
	e.site.answer("GET /ping", 401)
	e.now = e.now.Add(31 * time.Minute)
	e.tick("")
	e.message("disconnected this PC", true)
	e.start()
	e.message("disconnected this PC", true)
	e.tick("")
	e.text("retail", "Ready to upload")

	// The next account gets everything.
	e.site.answer("GET /ping", 200)
	e.connect()
	e.tick("retail:r1")
	e.message("", false)
}

func TestDisconnectTellsTheSiteAndForgetsTheToken(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.tick("retail:r1")
	e.Disconnect()
	e.message("Connect this PC", false)
	for range 2000 {
		if e.site.count("DELETE /link") > 0 {
			break
		}
		time.Sleep(time.Millisecond)
	}
	if e.site.count("DELETE /link") != 1 {
		t.Error("the site was not told")
	}
	e.start()
	if e.Status().Connected {
		t.Error("still connected after a restart")
	}
}

func TestDisconnectDuringAnUploadKeepsNothing(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.site.during = func() { e.Disconnect() }
	e.Tick(context.Background())
	if s := e.Status(); s.Connected || s.Busy {
		t.Errorf("%+v", s)
	}
	e.text("retail", "Ready to upload")
	if _, known := e.sent.Get(e.path("_retail_", "ME#1", addon)); known {
		t.Error("kept an upload of an ended connection")
	}
}

func TestRefusedByTheSite(t *testing.T) {
	for status, part := range map[int]string{426: "too old", 403: "not accepting", 404: "not accepting"} {
		e := newEnv(t)
		e.write("_retail_", addon, "r1")
		e.connect()
		e.site.answer("POST /ingest", status)
		e.tick("")
		e.message(part, true)
		// It does not keep asking.
		n := e.site.count("POST /ingest") + e.site.count("GET /ping")
		e.now = e.now.Add(10 * time.Minute)
		e.tick("")
		if got := e.site.count("POST /ingest") + e.site.count("GET /ping"); got != n {
			t.Errorf("%d: asked again", status)
		}
		e.site.answer("POST /ingest", 200)
		e.now = e.now.Add(time.Hour)
		e.tick("retail:r1")
		e.message("", false)
	}
}

func TestARefusedFileWaitsForAChange(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "bad")
	e.connect()
	e.site.answer("POST /ingest", 422)
	e.tick("")
	e.text("retail", "The site refused the file: no good")
	if !e.Status().Attention {
		t.Error("a refused file needs attention")
	}
	e.site.answer("POST /ingest", 200)
	e.now = e.now.Add(24 * time.Hour)
	e.tick("")
	e.write("_retail_", addon, "good")
	e.tick("retail:good")
	e.text("retail", "Uploaded 10:42 PM, 7 new sales")
}

func TestATooBigFileIsNotRead(t *testing.T) {
	e := newEnv(t)
	e.opts.MaxBytes = 3
	e.write("_retail_", addon, "12345")
	e.connect()
	e.tick("")
	if e.site.count("POST /ingest") != 0 || !e.Status().Games[0].Bad {
		t.Errorf("%+v", e.Status().Games)
	}
}

func TestSeveralAccounts(t *testing.T) {
	e := newEnv(t)
	e.writeFor("OLD", "_retail_", addon, "old")
	e.now = e.now.Add(time.Minute)
	e.writeFor("NEW", "_retail_", addon, "new")
	e.connect()
	e.tick("retail:new")
	g := e.Status().Games[0]
	if len(g.Accounts) != 2 || g.Accounts[1].Name != "OLD" || g.Account != "" {
		t.Fatalf("%+v", g)
	}
	if err := e.SetAccount("retail", g.Accounts[1].Key); err != nil {
		t.Fatal(err)
	}
	e.tick("retail:old")
	e.start()
	e.tick("")
	if got := e.Status().Games[0].Account; got != g.Accounts[1].Key {
		t.Errorf("pinned %q", got)
	}
	if err := e.SetAccount("retail", ""); err != nil {
		t.Fatal(err)
	}
	e.tick("")
}

func TestPickingTheWowFolder(t *testing.T) {
	e := newEnv(t)
	other := t.TempDir()
	e.connect()
	e.tick("")
	e.message("not found", true)
	if err := e.SetWowDir(other); !errors.Is(err, ErrNotWow) {
		t.Errorf("err = %v", err)
	}
	e.wow = other
	e.write("_retail_", addon, "r1")
	if err := e.SetWowDir(filepath.Join(other, "_retail_")); err != nil {
		t.Fatal(err)
	}
	e.tick("retail:r1")
	if got := e.Status().WowDir; got != other {
		t.Errorf("WoW folder %q", got)
	}
}

func TestConnectEndings(t *testing.T) {
	e := newEnv(t)
	for _, c := range []struct {
		start, claim int
		part         string
	}{{200, 403, "cancelled"}, {200, 410, "ran out"}, {404, 0, "not accepting"}, {426, 0, "too old"}, {429, 0, "Too many"}, {500, 0, "can't be reached"}} {
		e.site.answer("POST /link", c.start)
		e.site.mu.Lock()
		e.site.link = c.claim
		e.site.mu.Unlock()
		if err := e.Connect(); err != nil {
			t.Fatal(err)
		}
		s := e.waitFor(func(s Status) bool { return !s.Linking })
		if s.Connected || !strings.Contains(s.Message, c.part) || !s.Attention {
			t.Errorf("%d/%d: %+v", c.start, c.claim, s)
		}
	}
}

func TestCancelConnect(t *testing.T) {
	e := newEnv(t)
	if err := e.Connect(); err != nil {
		t.Fatal(err)
	}
	if s := e.waitFor(func(s Status) bool { return s.Code != "" }); s.Code != "AAAA-BBBB" {
		t.Errorf("%+v", s)
	}
	if err := e.Connect(); !errors.Is(err, ErrBusy) {
		t.Errorf("second connect: %v", err)
	}
	e.CancelConnect()
	e.message("Connect this PC", false)
	e.connect() // and it can start over
}

func TestAConnectionWindowsCannotStoreIsGivenBack(t *testing.T) {
	e := newEnv(t)
	e.sys.Protect = func([]byte) ([]byte, error) { return nil, errors.New("no") }
	e.site.mu.Lock()
	e.site.link = 200
	e.site.mu.Unlock()
	if err := e.Connect(); err != nil {
		t.Fatal(err)
	}
	s := e.waitFor(func(s Status) bool { return !s.Linking })
	if s.Connected || !strings.Contains(s.Message, "could not store") || e.site.count("DELETE /link") != 1 {
		t.Errorf("%+v, site told %d times", s, e.site.count("DELETE /link"))
	}
}

func TestRunUploadsWhenPokedAndEndsWithTheApp(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { defer close(done); e.Run(ctx) }()
	e.connect() // pokes: the next check is seconds away
	for range 2000 {
		if e.site.count("GET /addon-feed") > 0 {
			break
		}
		time.Sleep(time.Millisecond)
	}
	if got := e.site.got(); got != "retail:r1" {
		t.Errorf("uploaded %q", got)
	}
	cancel()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Error("still running after the app ended")
	}
}

func TestCancellingWhileTheSiteAnswersLeavesNoPCThere(t *testing.T) {
	e := newEnv(t)
	e.site.mu.Lock()
	e.site.link, e.site.claimed = 200, func() { e.CancelConnect() }
	e.site.mu.Unlock()
	if err := e.Connect(); err != nil {
		t.Fatal(err)
	}
	for range 2000 {
		if e.site.count("DELETE /link") > 0 {
			break
		}
		time.Sleep(time.Millisecond)
	}
	if e.site.count("DELETE /link") != 1 || e.Status().Connected {
		t.Error("the site still lists this PC")
	}
}

func TestAnUnreadableConnectionDoesNotBlameTheSite(t *testing.T) {
	e := newEnv(t)
	e.connect()
	b, err := os.ReadFile(filepath.Join(e.dir, settingsFile))
	if err != nil {
		t.Fatal(err)
	}
	c, _ := client.New(e.site.URL, "1.0.0")
	e.Engine = New(e.dir, c, System{Unprotect: func([]byte) ([]byte, error) { return nil, errors.New("no") }}, e.log, Options{})
	e.message("could not be read", true)
	if after, _ := os.ReadFile(filepath.Join(e.dir, settingsFile)); string(after) != string(b) {
		t.Error("the connection was thrown away")
	}
}

func TestAFailedUploadNowOfAnUnchangedFileIsRetried(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.tick("retail:r1")
	e.site.answer("POST /ingest", 503)
	e.UploadNow()
	e.tick("")
	e.tick("")
	e.text("retail", "Not uploaded yet, will try again")
	e.site.answer("POST /ingest", 200)
	e.now = e.now.Add(time.Minute)
	e.tick("retail:r1")
	e.tick("")
}

func TestATokenForAnotherSiteIsNotUsed(t *testing.T) {
	e := newEnv(t)
	e.connect()
	e.site = newSite(t)
	e.start()
	if e.Status().Connected {
		t.Error("used a token of another site")
	}
}

func TestTheTokenIsInNoFileAndTheLogNamesNoAccount(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.tick("retail:r1")
	err := filepath.WalkDir(e.dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() {
			return err
		}
		b, err := os.ReadFile(p)
		if strings.Contains(string(b), "wfl_") {
			t.Errorf("token in %s", p)
		}
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	if l := e.log.String(); strings.Contains(l, "wfl_") || strings.Contains(l, "ME#1") {
		t.Errorf("log:\n%s", l)
	}
}

func TestADamagedSettingsFileMeansConnectAgain(t *testing.T) {
	e := newEnv(t)
	e.connect()
	if err := os.WriteFile(filepath.Join(e.dir, settingsFile), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	e.start()
	e.connect()
}

// A full run changes nothing under the WoW folder.
func TestTheWowFolderIsNeverWritten(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.write("_forever_", tsm, "f1")
	before := snapshot(t, e.wow)
	e.connect()
	e.tick("retail:r1 forever:f1")
	e.UploadNow()
	e.tick("retail:r1 forever:f1")
	e.Disconnect()
	if after := snapshot(t, e.wow); after != before {
		t.Errorf("before:\n%s\nafter:\n%s", before, after)
	}
}

func snapshot(t *testing.T, dir string) string {
	t.Helper()
	var b strings.Builder
	err := filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		i, err := d.Info()
		if err != nil {
			return err
		}
		fmt.Fprintln(&b, p, i.Mode(), i.Size(), i.ModTime().UnixNano())
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	return b.String()
}

func TestStatusGivesTheWindowListsNotNull(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.tick("")
	b, err := json.Marshal(e.Status())
	if err != nil || strings.Contains(string(b), "null") {
		t.Errorf("%s, %v", b, err)
	}
}

func (e *env) installAddon(folder string) (data string) {
	e.t.Helper()
	addons := filepath.Join(e.wow, folder, "Interface", "AddOns")
	if err := os.MkdirAll(filepath.Join(addons, "WowFlipLedger"), 0o755); err != nil {
		e.t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(addons, "WowFlipLedger", "WowFlipLedger.toc"), []byte("## Interface: 1\n"), 0o644); err != nil {
		e.t.Fatal(err)
	}
	return filepath.Join(addons, "WowFlipLedger_Sync", "Data.lua")
}

func (e *env) synced(data string, want bool) {
	e.t.Helper()
	if _, err := os.Stat(data); (err == nil) != want {
		e.t.Fatalf("data in the game: %v, want %v\nlog:\n%s", err == nil, want, e.log)
	}
}

func TestDataGoesIntoTheClosedGameAndStaysFresh(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.write("_forever_", addon, "f1")
	retail, forever := e.installAddon("_retail_"), e.installAddon("_forever_")
	e.run("_forever_")
	e.connect()
	e.tick("retail:r1")
	e.synced(retail, true)
	e.synced(forever, false)
	if n := e.Status().Games[0].Note; !strings.Contains(n, "10:42 PM") {
		t.Errorf("note %q", n)
	}

	feeds := func() int { return e.site.count("GET /addon-feed") }
	n := feeds()
	e.tick("")
	if feeds() != n {
		t.Error("asked again at once")
	}
	e.now = e.now.Add(61 * time.Minute)
	e.tick("")
	if feeds() != n+1 {
		t.Errorf("hourly: %d requests, want 1", feeds()-n)
	}
	// After an upload at once.
	n = feeds()
	e.write("_retail_", addon, "r2")
	e.tick("retail:r2")
	if feeds() != n+1 {
		t.Error("not refreshed after an upload")
	}
	e.running = nil
	e.tick("forever:f1")
	e.synced(forever, true)
}

func TestTheGameStartingMeanwhileStopsTheWrite(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	data := e.installAddon("_retail_")
	e.connect()
	e.site.during = func() { e.run("_retail_") }
	e.tick("retail:r1")
	e.synced(data, false)
}

func TestSwitchingSyncOffAndDisconnectingTakeTheDataOut(t *testing.T) {
	for _, stop := range []func(*env){
		func(e *env) { _ = e.SetSync(false) },
		func(e *env) { e.Disconnect() },
		func(e *env) { e.site.answer("GET /ping", 401); e.UploadNow(); e.Tick(context.Background()) },
	} {
		e := newEnv(t)
		e.write("_retail_", addon, "r1")
		data := e.installAddon("_retail_")
		e.connect()
		e.tick("retail:r1")
		e.synced(data, true)
		stop(e)
		e.run("_retail_")
		e.tick("")
		e.synced(data, true) // not while the game runs
		e.running = nil
		e.tick("")
		e.synced(data, false)
		e.now = e.now.Add(2 * time.Hour)
		e.tick("")
		e.synced(data, false)
	}
}

func TestDataThatCannotBeTakenOutIsLoggedOnce(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	data := e.installAddon("_retail_")
	e.connect()
	e.tick("retail:r1")
	// AddOns becomes a link, which is refused.
	addons := filepath.Dir(filepath.Dir(data))
	moved := filepath.Join(t.TempDir(), "AddOns")
	if err := os.Rename(addons, moved); err != nil {
		t.Skip(err)
	}
	if err := os.Symlink(moved, addons); err != nil {
		t.Skip(err)
	}
	if err := e.SetSync(false); err != nil {
		t.Fatal(err)
	}
	for range 3 {
		e.tick("")
	}
	e.synced(data, true)
	if n := strings.Count(e.log.String(), "data not taken out"); n != 1 {
		t.Errorf("logged %d times\n%s", n, e.log)
	}
}

func TestPickingAnotherWowFolderTakesTheDataOutOfTheOldOne(t *testing.T) {
	for _, stop := range []func(*env){
		func(e *env) { e.tick("retail:r2") },
		func(e *env) { e.Disconnect(); e.start(); e.tick("") },
		func(e *env) { e.start(); e.Cleanup(context.Background()) },
	} {
		e := newEnv(t)
		e.write("_retail_", addon, "r1")
		old := e.installAddon("_retail_")
		e.connect()
		e.tick("retail:r1")
		e.synced(old, true)

		e.wow = t.TempDir()
		e.write("_retail_", addon, "r2")
		if err := e.SetWowDir(e.wow); err != nil {
			t.Fatal(err)
		}
		stop(e)
		e.synced(old, false)
	}
}

func TestAFeedProblemDoesNotStopUploads(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	data := e.installAddon("_retail_")
	e.connect()
	e.site.answer("GET /addon-feed", 403)
	e.tick("retail:r1")
	e.message("", false)
	e.write("_retail_", addon, "r22")
	e.tick("retail:r22")
	e.synced(data, false)
	e.site.answer("GET /addon-feed", 200)
	e.now = e.now.Add(2 * time.Hour)
	e.tick("")
	e.synced(data, true)
}

func TestWithoutTheAddonTheNoteSaysSo(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", tsm, "t1")
	e.connect()
	e.tick("retail:t1")
	if g := e.Status().Games[0]; !strings.Contains(g.Note, "Install the WoW Flip Ledger addon") || g.Bad {
		t.Errorf("%+v", g)
	}
}

func TestCleanupLeavesNothingInTheGame(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	data := e.installAddon("_retail_")
	before := snapshotNames(t, e.wow)
	e.connect()
	e.tick("retail:r1")
	e.start()
	e.Cleanup(context.Background())
	e.synced(data, false)
	if after := snapshotNames(t, e.wow); after != before {
		t.Errorf("before:\n%s\nafter:\n%s", before, after)
	}
	if e.site.count("DELETE /link") != 1 || e.Status().Connected {
		t.Error("still connected")
	}
}

func snapshotNames(t *testing.T, dir string) string {
	t.Helper()
	var b strings.Builder
	if err := filepath.WalkDir(dir, func(p string, _ fs.DirEntry, err error) error { fmt.Fprintln(&b, p); return err }); err != nil {
		t.Fatal(err)
	}
	return b.String()
}

func TestANewVersionIsOffered(t *testing.T) {
	e := newEnv(t)
	e.write("_retail_", addon, "r1")
	e.connect()
	e.site.mu.Lock()
	e.site.latest = "1.1.0"
	e.site.mu.Unlock()
	e.now = e.now.Add(31 * time.Minute)
	e.tick("retail:r1")
	e.message("Version 1.1.0", false)
	if !e.Status().Update {
		t.Error("no update button")
	}
}
