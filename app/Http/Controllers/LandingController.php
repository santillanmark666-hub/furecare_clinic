<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\ServiceType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Public clinic landing page. Every detail shown comes from the database
 * (branches, clinic_settings, branch_hours, service_types). No personal data is shown.
 */
class LandingController extends Controller
{
    private const DAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public function __invoke(): View|RedirectResponse
    {
        if (auth()->check()) {
            return redirect()->route('dashboard');
        }

        $branch = Branch::query()->where('active', true)->with(['settings', 'hours'])->oldest()->first();

        $services = ServiceType::query()
            ->where('active', true)
            ->where('show_on_website', true)
            ->orderBy('website_sort')
            ->orderBy('name')
            ->get();

        $branches = Branch::query()->where('active', true)->orderBy('created_at')->get();
        $announcements = Announcement::query()->visibleNow()->with('branch:id,name,address')->limit(6)->get();

        return view('landing', [
            'branches' => $branches,
            'announcements' => $announcements,
            'branch' => $branch,
            'settings' => $branch?->settings,
            'hours' => $branch ? $this->groupHours($branch->hours) : [],
            'services' => $services,
        ]);
    }

    /**
     * Groups consecutive days with the same hours: "Monday to Friday 8:00 AM – 6:00 PM".
     *
     * @param  Collection<int, BranchHour>  $hours
     * @return list<array{days: string, time: string}>
     */
    private function groupHours(Collection $hours): array
    {
        $groups = [];

        foreach ($hours as $hour) {
            $time = $hour->closed
                ? 'Closed'.($hour->note ? ' ('.lcfirst($hour->note).')' : '')
                : $this->formatTime($hour->opens_at).' – '.$this->formatTime($hour->closes_at).($hour->note ? ' ('.$hour->note.')' : '');

            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['time'] === $time && $groups[$last]['to'] === $hour->day_of_week - 1) {
                $groups[$last]['to'] = $hour->day_of_week;

                continue;
            }

            $groups[] = ['from' => $hour->day_of_week, 'to' => $hour->day_of_week, 'time' => $time];
        }

        return array_map(fn (array $g): array => [
            'days' => $g['from'] === $g['to']
                ? self::DAY_NAMES[$g['from']]
                : self::DAY_NAMES[$g['from']].' to '.self::DAY_NAMES[$g['to']],
            'time' => $g['time'],
        ], $groups);
    }

    private function formatTime(?string $time): string
    {
        return $time === null ? '' : date('g:i A', (int) strtotime($time));
    }
}
