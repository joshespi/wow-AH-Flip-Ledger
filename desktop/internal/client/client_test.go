package client

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func serve(t *testing.T, h http.HandlerFunc) *Client {
	t.Helper()
	srv := httptest.NewServer(h)
	t.Cleanup(srv.Close)
	c, err := New(srv.URL, "1.2.3")
	if err != nil {
		t.Fatal(err)
	}
	return c
}

func TestOnlyALocalSiteMaySkipHttps(t *testing.T) {
	for base, ok := range map[string]bool{
		"https://wowledger.example": true, "https://wowledger.example/": true, "http://localhost:8087": true, "http://127.0.0.1:1": true,
		"http://wowledger.example": false, "http://localhost.evil.example": false, "ftp://localhost": false, "": false,
		"https://a:b@wowledger.example": false, "https://wowledger.example/x": false, "https://wowledger.example?x": false,
	} {
		if _, err := New(base, "1"); (err == nil) != ok {
			t.Errorf("New(%q): %v", base, err)
		}
	}
}

func TestAnswersAndWhatToDoNext(t *testing.T) {
	for status, want := range map[int]Outcome{
		200: OK, 401: Disconnected, 403: Blocked, 404: Blocked, 413: Rejected, 422: Rejected,
		426: UpdateNeeded, 429: Retry, 500: Retry, 503: Retry, 302: Blocked,
	} {
		c := serve(t, func(w http.ResponseWriter, r *http.Request) {
			if r.Header.Get("Authorization") != "Bearer tok" || r.Header.Get("X-Client-Version") != "1.2.3" {
				t.Errorf("headers: %v", r.Header)
			}
			w.Header().Set("Location", "/elsewhere")
			w.Header().Set("Retry-After", "99999999999")
			w.WriteHeader(status)
			_, _ = io.WriteString(w, `{"message":"why"}`)
		})
		r, got := c.Ping(context.Background(), "tok")
		if got != want || r.HTTPStatus != status || r.Message != "why" || r.RetryAfter != time.Hour {
			t.Errorf("%d: outcome %v, %+v", status, got, r)
		}
	}
}

func TestNoAnswerIsARetryWithoutTheToken(t *testing.T) {
	srv := httptest.NewServer(nil)
	c, _ := New(srv.URL, "1")
	srv.Close()
	r, got := c.Upload(context.Background(), "secret-token", []byte("x"), time.Now(), "retail")
	if got != Retry || r.Err == nil || strings.Contains(r.Reason(), "secret-token") {
		t.Errorf("%v %+v", got, r)
	}
}

func TestStartLinkOnlyTakesTheSitesOwnPage(t *testing.T) {
	url := ""
	c := serve(t, func(w http.ResponseWriter, _ *http.Request) {
		_, _ = io.WriteString(w, `{"device_code":"d","user_code":"AAAA-BBBB","url":"`+url+`","expires_in":600,"interval":3}`)
	})
	for u, ok := range map[string]bool{c.Base() + "/link/AAAA-BBBB": true, "https://evil.example/link/AAAA-BBBB": false, "file:///c:/x.exe": false, "": false} {
		url = u
		if _, _, got := c.StartLink(context.Background(), "PC"); (got == OK) != ok {
			t.Errorf("%q: %v", u, got)
		}
	}
}

func TestNewerThanThis(t *testing.T) {
	c, _ := New("https://a.example", "1.9.0")
	for v, want := range map[string]bool{"1.10.0": true, "2.0.0": true, "1.9.0": false, "1.8.9": false, "": false, "2.0": false, "x.y.z": false, "9.9.9; rm": false} {
		if got := c.NewerThanThis(v); got != want {
			t.Errorf("%q: %v", v, got)
		}
	}
}

func TestClaimLink(t *testing.T) {
	good := `{"status":"approved","token":"12|wfl_abcdefghijklmnopqrstuvwxyz","user":"Josh"}`
	for _, c := range []struct {
		status int
		body   string
		want   LinkStatus
	}{
		{202, `{"status":"pending"}`, LinkPending}, {200, good, LinkApproved}, {200, `{"token":"bad\r\nX: y"}`, LinkExpired},
		{403, `{}`, LinkCancelled}, {410, `{}`, LinkExpired}, {500, ``, LinkPending}, {429, ``, LinkPending},
	} {
		cl := serve(t, func(w http.ResponseWriter, _ *http.Request) {
			w.WriteHeader(c.status)
			_, _ = io.WriteString(w, c.body)
		})
		got, token, user := cl.ClaimLink(context.Background(), "d")
		if got != c.want || (got == LinkApproved) != (token != "" && user == "Josh") {
			t.Errorf("%d %s: %v %q %q", c.status, c.body, got, token, user)
		}
	}
}
