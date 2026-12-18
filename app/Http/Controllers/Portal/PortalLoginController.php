<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\PortalAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PortalLoginController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if ($request->session()->has('portal_owner_id')) {
            return redirect()->route('portal.home');
        }

        return view('portal.login', ['identifier' => $request->session()->get('portal_identifier')]);
    }

    public function request(Request $request, PortalAuth $auth): RedirectResponse
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:120']]);
        $code = $auth->requestCode($data['identifier']);

        // The same answer whether or not the number or email is on file.
        return redirect()->route('portal.login')->with('portal_identifier', $data['identifier'])->with('sent', true)
            ->with('demo_code', app()->isProduction() ? null : $code);
    }

    public function verify(Request $request, PortalAuth $auth): RedirectResponse
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:120'], 'code' => ['required', 'digits:6']]);
        $owner = $auth->verify($data['identifier'], $data['code']);
        if (! $owner) {
            return redirect()->route('portal.login')->with('portal_identifier', $data['identifier'])->with('sent', true)
                ->withErrors(['code' => __('portal.bad_code')]);
        }

        $request->session()->regenerate();
        $request->session()->put(['portal_owner_id' => $owner->id, 'portal_seen_at' => now()->timestamp]);

        return redirect()->route('portal.home');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget(['portal_owner_id', 'portal_seen_at']);
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }
}
