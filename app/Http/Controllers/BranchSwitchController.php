<?php

namespace App\Http\Controllers;

use App\Support\CurrentClinic;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Staff with more than one branch pick the one they are working in (SPEC 6.11). */
class BranchSwitchController extends Controller
{
    public function __invoke(Request $request, CurrentClinic $clinic): RedirectResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'string']]);
        abort_unless($clinic->switchTo($data['branch_id']), 403);

        return redirect()->route('dashboard')->with('status', __('branches.switched', ['branch' => $clinic->branch()->name]));
    }
}
