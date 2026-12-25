<?php

namespace App\Http\Controllers;

use App\Services\DeviceLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/** The browser half of connecting a PC (DeviceLinkService), and disconnecting one from Settings. */
class DeviceController extends Controller
{
    public function __construct(private readonly DeviceLinkService $links) {}

    public function show(string $code): View
    {
        return view('link.show', ['code' => $code, 'pc' => $this->links->pendingName($code) ?? $this->gone()]);
    }

    public function approve(Request $request, string $code): RedirectResponse
    {
        try {
            $pc = $this->links->approve($request->user(), $code) ?? $this->gone();
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return redirect()->route('settings.edit')->with('status', 'pc-approved')->with('pc', $pc);
    }

    public function cancel(Request $request, string $code): RedirectResponse
    {
        try {
            $this->links->cancel($request->user(), $code) ?? $this->gone();
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return redirect()->route('settings.edit')->with('status', 'pc-cancelled');
    }

    public function destroy(Request $request, int $device): RedirectResponse
    {
        abort_unless($this->links->disconnect($request->user(), $device), 404);

        return redirect()->route('settings.edit')->with('status', 'pc-disconnected');
    }

    private function gone(): never
    {
        abort(response()->view('link.gone', status: 404));
    }
}
