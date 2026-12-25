// The WoW Flip Ledger desktop app: a small window and a tray icon around internal/engine, which does
// the work. It uploads what the game wrote once the game has closed (PLAN.md Phase 25).
package main

import (
	"context"
	"embed"
	"log"
	"os"
	"path/filepath"
	"slices"
	"sync"
	"time"

	"github.com/wailsapp/wails/v3/pkg/application"
	"github.com/wailsapp/wails/v3/pkg/events"

	"wowflipledger/desktop/internal/client"
	"wowflipledger/desktop/internal/engine"
	"wowflipledger/desktop/internal/logx"
	"wowflipledger/desktop/internal/winsys"
)

const (
	appName = "WoW Flip Ledger"
	// The Run registry value; windows/installer.nsi deletes it by this name.
	autostartID = "WoWFlipLedger"
	// Start in the tray, without the window.
	hiddenFlag = "--hidden"
	// Undo what the app did outside its own folder, then end; for the uninstaller.
	cleanupFlag = "--cleanup"
	// The event that tells the page to draw a new View.
	statusEvent = "status"
)

// Set by scripts/build-desktop.sh. The site is fixed in the build, so nothing on the PC can point
// the app somewhere else.
var (
	version = "dev"
	site    = "http://localhost:8087"
)

//go:embed assets
var assets embed.FS

//go:embed icon.ico
var icon []byte

//go:embed icon-alert.ico
var alertIcon []byte

// View is what the page draws.
type View struct {
	engine.Status
	Autostart bool   `json:"autostart"`
	Version   string `json:"version"`
}

// App is what the page can call.
type App struct {
	engine  *engine.Engine
	logPath string
	redraw  chan struct{}
	window  *application.WebviewWindow
	tray    *application.SystemTray
	done    sync.WaitGroup
}

func (a *App) View() View {
	on, _ := application.Get().Autostart.IsEnabled()
	return View{Status: a.engine.Status(), Autostart: on, Version: version}
}

func (a *App) Connect() error            { return a.engine.Connect() }
func (a *App) CancelConnect()            { a.engine.CancelConnect() }
func (a *App) OpenLink() error           { return a.engine.OpenLink() }
func (a *App) Disconnect()               { a.engine.Disconnect() }
func (a *App) UploadNow()                { a.engine.UploadNow() }
func (a *App) OpenLedger() error         { return a.engine.OpenLedger() }
func (a *App) OpenDownload() error       { return a.engine.OpenDownload() }
func (a *App) OpenLog() error            { return application.Get().Browser.OpenFile(a.logPath) }
func (a *App) SetOnReload(on bool) error { return a.engine.SetOnReload(on) }

func (a *App) SetSync(on bool) error { return a.engine.SetSync(on) }

func (a *App) SetAccount(game, key string) error { return a.engine.SetAccount(game, key) }

// ChooseWowDir asks for the folder; closing the dialog changes nothing.
func (a *App) ChooseWowDir() error {
	dir, err := application.Get().Dialog.OpenFile().
		CanChooseDirectories(true).CanChooseFiles(false).
		SetTitle("Pick your World of Warcraft folder").
		AttachToWindow(a.window).PromptForSingleSelection()
	if err != nil || dir == "" {
		return nil
	}
	return a.engine.SetWowDir(dir)
}

func (a *App) SetAutostart(on bool) error {
	defer a.changed()
	autostart := application.Get().Autostart
	if !on {
		return autostart.Disable()
	}
	return autostart.EnableWithOptions(application.AutostartOptions{
		Identifier: autostartID,
		Arguments:  []string{hiddenFlag},
	})
}

// changed asks for a redraw without waiting for it.
func (a *App) changed() {
	select {
	case a.redraw <- struct{}{}:
	default:
	}
}

// ServiceStartup runs once Wails is up; ctx ends when the app quits.
func (a *App) ServiceStartup(ctx context.Context, _ application.ServiceOptions) error {
	a.done.Add(1)
	go func() {
		defer a.done.Done()
		a.engine.Run(ctx)
	}()
	go func() {
		attention := false
		for {
			select {
			case <-ctx.Done():
				return
			case <-a.redraw:
			}
			v := a.View()
			application.Get().Event.Emit(statusEvent, v)
			if v.Attention != attention {
				attention = v.Attention
				a.showAttention(attention)
			}
		}
	}()
	return nil
}

// ServiceShutdown lets the engine finish what it is writing. It must not wait for the redraw loop: that
// one needs the main thread, which is here.
func (a *App) ServiceShutdown() error {
	a.done.Wait()
	return nil
}

func (a *App) showAttention(on bool) {
	if on {
		a.tray.SetIcon(alertIcon)
		a.tray.SetTooltip(appName + ": needs your attention")
		return
	}
	a.tray.SetIcon(icon)
	a.tray.SetTooltip(appName)
}

func (a *App) show() {
	if a.window != nil {
		a.window.Show()
		a.window.Restore()
		a.window.Focus()
	}
}

// dataDir is local, not roaming: the connection belongs to this PC. The uninstaller removes it.
func dataDir() (string, error) {
	if dir := os.Getenv("LOCALAPPDATA"); dir != "" {
		return filepath.Join(dir, appName), nil
	}
	dir, err := os.UserConfigDir()
	return filepath.Join(dir, appName), err
}

func main() {
	dir, err := dataDir()
	if err != nil {
		log.Fatal(err)
	}
	logger, err := logx.Open(dir)
	if err != nil {
		log.Fatal(err)
	}
	defer logger.Close()
	logger.Printf("started, version %s", version)

	api, err := client.New(site, version)
	if err != nil {
		log.Fatal(err)
	}
	pc, _ := os.Hostname()
	sys := engine.System{
		PCName:    pc,
		Roots:     winsys.WowRoots,
		Programs:  winsys.Programs,
		Protect:   winsys.Protect,
		Unprotect: winsys.Unprotect,
	}
	if slices.Contains(os.Args[1:], cleanupFlag) {
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		engine.New(dir, api, sys, logger, engine.Options{}).Cleanup(ctx)
		return
	}

	a := &App{logPath: logx.Path(dir), redraw: make(chan struct{}, 1)}
	app := application.New(application.Options{
		Name:     appName,
		Icon:     icon,
		Services: []application.Service{application.NewService(a)},
		Assets:   application.AssetOptions{Handler: application.BundledAssetFileServer(assets)},
		Windows: application.WindowsOptions{
			DisableQuitOnLastWindowClosed: true,
			WebviewUserDataPath:           filepath.Join(dir, "WebView2"),
		},
		SingleInstance: &application.SingleInstanceOptions{
			UniqueID:               "com.joshespi.wowledger.desktop",
			OnSecondInstanceLaunch: func(application.SecondInstanceData) { a.show() },
		},
	})
	// After New: a second instance ends there, before it touches what the first one keeps.
	sys.OpenURL = app.Browser.OpenURL
	sys.Changed = a.changed
	sys.FirstConnect = func() {
		if err := a.SetAutostart(true); err != nil {
			logger.Printf("start with Windows: %v", err)
		}
	}
	a.engine = engine.New(dir, api, sys, logger, engine.Options{})

	a.window = app.Window.NewWithOptions(application.WebviewWindowOptions{
		Title:               appName,
		Width:               480,
		Height:              680,
		DisableResize:       true,
		MaximiseButtonState: application.ButtonDisabled,
		Hidden:              slices.Contains(os.Args[1:], hiddenFlag),
		BackgroundColour:    application.NewRGB(27, 32, 41),
		URL:                 "/",
	})
	// Closing the window keeps the app in the tray.
	a.window.RegisterHook(events.Common.WindowClosing, func(e *application.WindowEvent) {
		a.window.Hide()
		e.Cancel()
	})

	report := func(what string, do func() error) func(*application.Context) {
		return func(*application.Context) {
			if err := do(); err != nil {
				logger.Printf("%s: %v", what, err)
			}
		}
	}
	menu := app.NewMenu()
	menu.Add("Open").OnClick(func(*application.Context) { a.show() })
	menu.Add("Upload now").OnClick(func(*application.Context) {
		// Not connected yet: the window has the button for that.
		if !a.engine.Status().Connected {
			a.show()
			return
		}
		a.UploadNow()
	})
	menu.Add("Open my ledger").OnClick(report("open ledger", a.OpenLedger))
	menu.AddSeparator()
	menu.Add("Quit").OnClick(func(*application.Context) { app.Quit() })

	a.tray = app.SystemTray.New()
	a.tray.SetIcon(icon)
	a.tray.SetTooltip(appName)
	a.tray.SetMenu(menu)
	a.tray.OnClick(a.show)

	if err := app.Run(); err != nil {
		logger.Printf("stopped: %v", err)
		log.Fatal(err)
	}
}
