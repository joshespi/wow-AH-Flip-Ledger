// Package client talks to the WoW Flip Ledger API (src/routes/api.php).
package client

import (
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
)

const (
	maxResponse = 8 << 20
	// maxRetryAfter caps the site's Retry-After, so a bad proxy header can't stall the app.
	maxRetryAfter = time.Hour
)

// Outcome tells the caller what to do next, independent of the HTTP details.
type Outcome int

const (
	// OK: the site took the request.
	OK Outcome = iota
	// Rejected: this content will never be accepted. Don't send it again until the file changes.
	Rejected
	// Retry: a network problem, server error or rate limit. Try again later.
	Retry
	// Disconnected: the token no longer works.
	Disconnected
	// UpdateNeeded: the site no longer accepts this version of the app.
	UpdateNeeded
	// Blocked: trying again soon won't help (the app is switched off, the email is not confirmed).
	Blocked
)

// Result is the site's JSON reply plus the HTTP details.
type Result struct {
	HTTPStatus int           `json:"-"`
	RetryAfter time.Duration `json:"-"`
	Err        error         `json:"-"` // set when there was no answer at all
	Message    string        `json:"message"`
	User       string        `json:"user"`
	Latest     string        `json:"latest_version"`
	Counts     struct {
		Sales struct {
			New int `json:"new"`
		} `json:"sales"`
	} `json:"counts"`
}

// Reason is why a request failed, for the log.
func (r Result) Reason() string {
	if r.Err != nil {
		return r.Err.Error()
	}
	if r.Message != "" {
		return fmt.Sprintf("HTTP %d: %s", r.HTTPStatus, r.Message)
	}
	return fmt.Sprintf("HTTP %d", r.HTTPStatus)
}

type Client struct {
	base    string
	version string
	http    *http.Client
}

// New checks the site's address: the token travels in a header, so plain http is only for a local site.
func New(base, version string) (*Client, error) {
	u, err := url.Parse(base)
	if err != nil || u.Host == "" || u.User != nil || strings.Trim(u.Path, "/") != "" || u.RawQuery != "" || u.Fragment != "" {
		return nil, fmt.Errorf("%q is not a site address", base)
	}
	if u.Scheme != "https" && (u.Scheme != "http" || !IsLocal(u.Hostname())) {
		return nil, fmt.Errorf("%q must use https", base)
	}
	return &Client{
		base:    u.Scheme + "://" + u.Host,
		version: version,
		http: &http.Client{
			Timeout: 2 * time.Minute,
			// The token must never follow a redirect.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}, nil
}

// IsLocal reports whether host is this PC.
func IsLocal(host string) bool {
	ip := net.ParseIP(host)
	return host == "localhost" || (ip != nil && ip.IsLoopback())
}

// NewerThanThis reports whether v is a version (x.y.z) after this app's own.
func (c *Client) NewerThanThis(v string) bool {
	theirs, ok := parseVersion(v)
	ours, known := parseVersion(c.version)
	return ok && known && slices.Compare(theirs, ours) > 0
}

func parseVersion(v string) ([]int, bool) {
	parts := strings.Split(v, ".")
	if len(parts) != 3 {
		return nil, false
	}
	var n []int
	for _, p := range parts {
		i, err := strconv.Atoi(p)
		if err != nil || i < 0 {
			return nil, false
		}
		n = append(n, i)
	}
	return n, true
}

// Base is the site's address, without a slash at the end.
func (c *Client) Base() string { return c.base }

// Link is a started request to connect this PC.
type Link struct {
	DeviceCode string `json:"device_code"`
	UserCode   string `json:"user_code"`
	URL        string `json:"url"`
	ExpiresIn  int    `json:"expires_in"`
	Interval   int    `json:"interval"`
}

// StartLink asks the site for a code. The page it names is opened in the browser, so it has to be
// the site's own.
func (c *Client) StartLink(ctx context.Context, pc string) (Link, Result, Outcome) {
	var link Link
	r, body, outcome := c.send(ctx, http.MethodPost, "/api/v1/link", "", jsonBody(map[string]string{"name": pc}), nil)
	if outcome != OK {
		return link, r, outcome
	}
	if json.Unmarshal(body, &link) != nil || link.DeviceCode == "" || link.UserCode == "" || link.URL != c.base+"/link/"+link.UserCode {
		r.Message = "the site sent an unexpected answer"
		return Link{}, r, Blocked
	}
	return link, r, OK
}

// LinkStatus is what the user decided about a started link.
type LinkStatus int

const (
	LinkPending LinkStatus = iota
	LinkApproved
	LinkCancelled
	LinkExpired
)

var tokenRE = regexp.MustCompile(`^\d+\|[A-Za-z0-9_]{20,}$`)

// ClaimLink asks whether the user has decided. The token comes back once. A failed request is pending:
// the next one tells.
func (c *Client) ClaimLink(ctx context.Context, device string) (status LinkStatus, token, user string) {
	r, body, _ := c.send(ctx, http.MethodPost, "/api/v1/link/token", "", jsonBody(map[string]string{"device_code": device}), nil)
	switch r.HTTPStatus {
	case http.StatusOK:
		var reply struct{ Token string }
		if json.Unmarshal(body, &reply) != nil || !tokenRE.MatchString(reply.Token) {
			return LinkExpired, "", ""
		}
		return LinkApproved, reply.Token, r.User
	case http.StatusForbidden:
		return LinkCancelled, "", ""
	case http.StatusGone, http.StatusNotFound:
		return LinkExpired, "", ""
	}
	return LinkPending, "", ""
}

// Ping checks the token and version without sending anything.
func (c *Client) Ping(ctx context.Context, token string) (Result, Outcome) {
	r, _, outcome := c.send(ctx, http.MethodGet, "/api/v1/ping", token, nil, nil)
	return r, outcome
}

// Disconnect makes the site forget this PC's token.
func (c *Client) Disconnect(ctx context.Context, token string) (Result, Outcome) {
	r, _, outcome := c.send(ctx, http.MethodDelete, "/api/v1/link", token, nil, nil)
	return r, outcome
}

// Feed gets the text the addon imports for one game. The caller checks it before it goes anywhere.
func (c *Client) Feed(ctx context.Context, token, game string) (string, Result, Outcome) {
	r, body, outcome := c.send(ctx, http.MethodGet, "/api/v1/addon-feed?game="+url.QueryEscape(game), token, nil, nil)
	var reply struct{ Feed string }
	if outcome == OK && json.Unmarshal(body, &reply) != nil {
		r.Message = "the site sent an unexpected answer"
		return "", r, Blocked
	}
	return reply.Feed, r, outcome
}

// Upload sends a data file, gzipped. mtime is when the game wrote it.
func (c *Client) Upload(ctx context.Context, token string, data []byte, mtime time.Time, game string) (Result, Outcome) {
	var buf bytes.Buffer
	zw := gzip.NewWriter(&buf)
	_, _ = zw.Write(data) // a bytes.Buffer does not fail
	_ = zw.Close()
	r, _, outcome := c.send(ctx, http.MethodPost, "/api/v1/ingest", token, &buf, map[string]string{
		"Content-Type": "application/gzip",
		"X-File-Mtime": strconv.FormatInt(mtime.Unix(), 10),
		"X-Wow-Game":   game,
	})
	return r, outcome
}

func jsonBody(v any) io.Reader {
	b, _ := json.Marshal(v)
	return bytes.NewReader(b)
}

func (c *Client) send(ctx context.Context, method, path, token string, body io.Reader, headers map[string]string) (Result, []byte, Outcome) {
	req, err := http.NewRequestWithContext(ctx, method, c.base+path, body)
	if err != nil {
		return Result{Err: errors.New("could not build the request")}, nil, Blocked
	}
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	for k, v := range headers {
		req.Header.Set(k, v)
	}
	if token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "WoWFlipLedger/"+c.version)
	req.Header.Set("X-Client-Version", c.version)

	resp, err := c.http.Do(req)
	if err != nil {
		return Result{Err: err}, nil, Retry
	}
	defer resp.Body.Close()
	reply, _ := io.ReadAll(io.LimitReader(resp.Body, maxResponse))

	var r Result
	_ = json.Unmarshal(reply, &r)
	r.HTTPStatus = resp.StatusCode
	if secs, err := strconv.Atoi(resp.Header.Get("Retry-After")); err == nil && secs > 0 {
		// Capped in seconds first, so a huge value can't overflow the Duration.
		r.RetryAfter = time.Duration(min(secs, int(maxRetryAfter/time.Second))) * time.Second
	}
	return r, reply, classify(resp.StatusCode)
}

func classify(status int) Outcome {
	switch {
	case status >= 200 && status < 300:
		return OK
	case status == http.StatusRequestEntityTooLarge, status == http.StatusUnprocessableEntity:
		return Rejected
	case status == http.StatusTooManyRequests, status == http.StatusRequestTimeout, status >= 500:
		return Retry
	case status == http.StatusUnauthorized:
		return Disconnected
	case status == http.StatusUpgradeRequired:
		return UpdateNeeded
	default:
		return Blocked
	}
}
