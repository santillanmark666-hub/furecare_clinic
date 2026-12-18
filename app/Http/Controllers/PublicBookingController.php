<?php

namespace App\Http\Controllers;

use App\Enums\Species;
use App\Models\Branch;
use App\Services\Appointments\BookingRequests;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Public booking request page (SPEC 6.5): no login, rate limited by the route,
 * and a hidden "website" field that people never fill in but spam robots do.
 */
class PublicBookingController extends Controller
{
    public function create(Request $request): View
    {
        $branches = Branch::query()->where('active', true)->with('settings')->oldest()->get();
        $branch = $branches->first();

        return view('booking', [
            'branch' => $branch,
            'settings' => $branch?->settings,
            // The client picks which branch to visit (UAT feedback); ?branch= preselects one from the website.
            'branches' => $branches,
            'chosenBranch' => (string) old('branch_id', $request->query('branch', $branches->count() === 1 ? $branch?->id : '')),
        ]);
    }

    public function store(Request $request, BookingRequests $bookings): RedirectResponse
    {
        // Honeypot: pretend it worked so robots learn nothing, but save nothing.
        if (filled($request->input('website'))) {
            return redirect()->route('booking.thanks');
        }

        $data = $request->validate([
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('active', true)],
            'owner_name' => ['required', 'string', 'min:2', 'max:120'],
            'mobile' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! PhoneNumber::isValid((string) $value)) {
                    $fail(__('appointments.validation.mobile'));
                }
            }],
            'email' => ['nullable', 'email', 'max:255'],
            'pet_name' => ['required', 'string', 'max:80'],
            'species' => ['nullable', Rule::enum(Species::class)],
            'preferred_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before:'.now()->addMonths(3)->toDateString()],
            'preferred_time' => ['nullable', Rule::in(['MORNING', 'AFTERNOON', 'ANY'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'consent_data' => ['accepted'],
            'consent_reminders' => ['nullable', 'boolean'],
        ], attributes: [
            'branch_id' => __('appointments.booking.branch'),
            'owner_name' => __('appointments.booking.owner_name'),
            'mobile' => __('appointments.booking.mobile'),
            'pet_name' => __('appointments.booking.pet_name'),
            'preferred_date' => __('appointments.booking.preferred_date'),
            'consent_data' => __('appointments.booking.privacy'),
        ]);

        $bookings->submit([
            ...$data,
            'consent_data' => true,
            'consent_reminders' => $request->boolean('consent_reminders'),
        ]);

        return redirect()->route('booking.thanks')->with('booking_mobile', PhoneNumber::display((string) PhoneNumber::normalize($data['mobile'])));
    }

    public function thanks(): View
    {
        $branch = Branch::query()->where('active', true)->with('settings')->oldest()->first();

        return view('booking', [
            'branch' => $branch,
            'settings' => $branch?->settings,
            'thanks' => true,
        ]);
    }
}
