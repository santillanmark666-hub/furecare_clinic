<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Billing\Money;
use App\Services\Inventory\StockAlerts;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reports (SPEC 6.12). Each report answers one question for a date range and a set of branches and
 * returns plain tables, so the screen and the CSV export always show the same numbers. Money columns are
 * centavos and listed in `money`. Queries use the query builder with explicit branch filters.
 *
 * @phpstan-type Chart array{type: 'time'|'bar', value: int, skipLast?: bool}
 * @phpstan-type Table array{title: string, columns: list<string>, rows: list<list<string|int|float|null>>, money: list<int>, percent: list<int>, chart: Chart|null}
 * @phpstan-type Stat array{label: string, value: string, note?: string}
 */
final class Reports
{
    /** key => [label, ability needed]. Vets get their own visits only; front desk gets the daily lists. */
    public const KEYS = [
        'visits' => ['Visits per day and per vet', ['reports.all', 'reports.own-workload']],
        'patients_seen' => ['Pets and owners seen per week, month and year', ['reports.all', 'reports.daily-list']],
        'revenue' => ['Revenue by service category and payment method', ['reports.all']],
        'unpaid' => ['Unpaid balances with ageing', ['reports.all', 'reports.daily-list']],
        'vaccines_due' => ['Vaccines due in the next 30 days', ['reports.all', 'reports.daily-list']],
        'reminders' => ['Reminder results', ['reports.all']],
        'sms' => ['SMS credits used per month', ['reports.all']],
        'stock' => ['Stock value and expiring batches', ['reports.all']],
        'no_shows' => ['No-show rate', ['reports.all']],
        'new_owners' => ['New owners per month', ['reports.all']],
    ];

    /**
     * Branch ids for a screen choice: "all" or one branch id, always limited to the branches this user may work in.
     *
     * @return list<string>
     */
    public static function branchIds(string $choice): array
    {
        $allowed = app(CurrentClinic::class)->allowedBranches()->pluck('id')->all();

        return in_array($choice, $allowed, true) ? [$choice] : array_values($allowed);
    }

    /** @return array<string, string> key => label for what this user may open */
    public static function availableTo(User $user): array
    {
        return collect(self::KEYS)
            ->filter(fn (array $def) => collect($def[1])->contains(fn (string $a) => $user->can($a)))
            ->map(fn (array $def) => $def[0])
            ->all();
    }

    /**
     * @param  list<string>  $branchIds
     * @return array{title: string, tables: list<Table>, summary: list<Stat>}
     */
    public function run(string $key, CarbonImmutable $from, CarbonImmutable $to, array $branchIds, ?User $user = null): array
    {
        $from = $from->startOfDay();
        $to = $to->endOfDay();

        $tables = match ($key) {
            'visits' => $this->visits($from, $to, $branchIds, $user),
            'patients_seen' => $this->patientsSeen($from, $to, $branchIds),
            'revenue' => $this->revenue($from, $to, $branchIds),
            'unpaid' => $this->unpaid($branchIds),
            'vaccines_due' => $this->vaccinesDue($from),
            'reminders' => $this->reminders($from, $to, $branchIds),
            'sms' => $this->sms($from, $to, $branchIds),
            'stock' => $this->stock($branchIds),
            'no_shows' => $this->noShows($from, $to, $branchIds),
            'new_owners' => $this->newOwners($from, $to),
            default => throw new \InvalidArgumentException('Unknown report.'),
        };

        return ['title' => self::KEYS[$key][0], 'tables' => $tables, 'summary' => $this->summary($key, $tables)];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function visits(CarbonImmutable $from, CarbonImmutable $to, array $branchIds, ?User $user): array
    {
        $own = $user !== null && ! $user->can('reports.all') ? $user->id : null;
        $base = DB::table('visits')->join('users', 'users.id', '=', 'visits.vet_id')
            ->whereIn('visits.branch_id', $branchIds)->whereBetween('visits.started_at', [$from, $to])
            ->when($own, fn ($q) => $q->where('visits.vet_id', $own));

        $perDay = (clone $base)->selectRaw('DATE(visits.started_at) as d, COUNT(*) as n')->groupBy('d')->orderBy('d')->get();
        $perVet = (clone $base)->selectRaw('users.name as vet, COUNT(*) as n, SUM(visits.status = \'SIGNED\') as signed')->groupBy('users.id', 'users.name')->orderByDesc('n')->get();

        return [
            $this->table('Visits per day', ['Date', 'Visits'], $perDay->map(fn ($r) => [$r->d, (int) $r->n])->all(), chart: ['type' => 'time', 'value' => 1]),
            $this->table('Visits per vet', ['Vet', 'Visits', 'Signed'], $perVet->map(fn ($r) => [$r->vet, (int) $r->n, (int) $r->signed])->all(), chart: ['type' => 'bar', 'value' => 1]),
        ];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function revenue(CarbonImmutable $from, CarbonImmutable $to, array $branchIds): array
    {
        $lines = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->leftJoin('service_types as s', fn ($j) => $j->on('s.id', '=', 'l.source_id')->where('l.source_type', 'SERVICE'))
            ->whereIn('i.branch_id', $branchIds)->whereIn('i.status', ['UNPAID', 'PARTLY_PAID', 'PAID'])->whereBetween('i.issued_at', [$from, $to])
            ->selectRaw("CASE WHEN l.source_type = 'SERVICE' THEN COALESCE(s.category, 'OTHER') WHEN l.source_type = 'ITEM' THEN 'Medicines and supplies' ELSE 'Other charges' END as cat, SUM(l.line_total) as total")
            ->groupBy('cat')->orderByDesc('total')->get();

        $paid = DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->whereIn('i.branch_id', $branchIds)->whereBetween('p.paid_at', [$from, $to])
            ->selectRaw('p.method as method, SUM(p.amount) as total, COUNT(*) as n')->groupBy('p.method')->orderByDesc('total')->get();
        $refunds = DB::table('refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->whereIn('i.branch_id', $branchIds)->whereBetween('r.refunded_at', [$from, $to])
            ->selectRaw('p.method as method, SUM(r.amount) as total')->groupBy('p.method')->pluck('total', 'method');

        return [
            $this->table('Invoiced by service category (issued in the period)', ['Category', 'Amount'], $lines->map(fn ($r) => [__('billing.service_categories')[$r->cat] ?? $r->cat, (int) $r->total])->all(), money: [1], chart: ['type' => 'bar', 'value' => 1]),
            $this->table('Collected by payment method (after refunds)', ['Method', 'Payments', 'Amount'], $paid->map(fn ($r) => [__('billing.methods')[$r->method] ?? $r->method, (int) $r->n, (int) $r->total - (int) ($refunds[$r->method] ?? 0)])->all(), money: [2], chart: ['type' => 'bar', 'value' => 2]),
        ];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function unpaid(array $branchIds): array
    {
        $rows = DB::table('invoices as i')->join('owners as o', 'o.id', '=', 'i.owner_id')
            ->whereIn('i.branch_id', $branchIds)->whereIn('i.status', ['UNPAID', 'PARTLY_PAID'])->where('i.balance', '>', 0)
            ->selectRaw('i.number, o.full_name, o.mobile, i.issued_at, DATEDIFF(CURDATE(), DATE(i.issued_at)) as age, i.balance')
            ->orderByDesc('age')->limit(1000)->get();

        $buckets = ['0–30 days' => 0, '31–60 days' => 0, '61–90 days' => 0, 'Over 90 days' => 0];
        $counts = $buckets;
        foreach ($rows as $r) {
            $k = $r->age <= 30 ? '0–30 days' : ($r->age <= 60 ? '31–60 days' : ($r->age <= 90 ? '61–90 days' : 'Over 90 days'));
            $buckets[$k] += (int) $r->balance;
            $counts[$k]++;
        }

        return [
            $this->table('Ageing', ['Age', 'Invoices', 'Balance'], collect($buckets)->map(fn ($v, $k) => [$k, $counts[$k], $v])->values()->all(), money: [2], chart: ['type' => 'bar', 'value' => 2]),
            $this->table('Unpaid invoices (oldest first)', ['Invoice', 'Owner', 'Mobile', 'Issued', 'Days', 'Balance'],
                $rows->map(fn ($r) => [$r->number ?? '—', $r->full_name, $r->mobile, substr((string) $r->issued_at, 0, 10), (int) $r->age, (int) $r->balance])->all(), money: [5]),
        ];
    }

    /** @return list<Table> */
    private function vaccinesDue(CarbonImmutable $from): array
    {
        $today = now()->startOfDay();
        $rows = DB::table('care_records as c')->join('pets as p', 'p.id', '=', 'c.pet_id')->join('owners as o', 'o.id', '=', 'p.owner_id')
            ->leftJoin('vaccine_products as v', 'v.id', '=', 'c.vaccine_product_id')
            ->where('c.kind', 'VACCINE')->where('c.no_follow_up', false)->where('p.status', 'ACTIVE')
            ->whereBetween('c.next_due_date', [$today->toDateString(), $today->addDays(30)->toDateString()])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('care_records as n')->whereColumn('n.pet_id', 'c.pet_id')->where('n.kind', 'VACCINE')
                ->whereRaw('(n.vaccine_product_id <=> c.vaccine_product_id)')->whereColumn('n.given_at', '>', 'c.given_at'))
            ->selectRaw('c.next_due_date, p.name as pet, o.full_name as owner, o.mobile, v.name as vaccine')->orderBy('c.next_due_date')->limit(2000)->get();

        return [$this->table('Vaccines due (all branches: pets are shared)', ['Due', 'Pet', 'Owner', 'Mobile', 'Vaccine'],
            $rows->map(fn ($r) => [$r->next_due_date, $r->pet, $r->owner, $r->mobile, $r->vaccine ?? 'Vaccine'])->all())];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     * @return list<Table>
     */
    private function reminders(CarbonImmutable $from, CarbonImmutable $to, array $branchIds): array
    {
        $rows = DB::table('reminders')->whereIn(DB::raw('COALESCE(branch_id, \''.(string) CurrentClinic::defaultBranchId().'\')'), $branchIds)
            ->whereBetween('scheduled_for', [$from, $to])
            ->selectRaw("kind, COUNT(*) as planned, SUM(status = 'SENT') as sent, SUM(status = 'FAILED') as failed,
                SUM(response_status IN ('CONFIRMED','CALLED_CONFIRMED')) as confirmed,
                SUM(status = 'SENT' AND response_status = 'NONE') as no_response, SUM(response_status = 'OPTED_OUT') as opted_out")
            ->groupBy('kind')->get();

        $came = DB::table('reminders as r')->join('care_records as c', 'c.id', '=', 'r.related_id')
            ->where('r.kind', 'CARE_MISSED')->where('r.status', 'SENT')->whereBetween('r.scheduled_for', [$from, $to])
            ->selectRaw('COUNT(*) as sent, SUM(EXISTS (SELECT 1 FROM care_records n WHERE n.pet_id = c.pet_id AND n.kind = c.kind AND (n.vaccine_product_id <=> c.vaccine_product_id) AND n.given_at > c.given_at)) as back')->first();

        return [
            $this->table('Reminders by type', ['Type', 'Planned', 'Sent', 'Failed', 'Confirmed', 'No response', 'Opted out'],
                $rows->map(fn ($r) => [str_replace('_', ' ', strtolower($r->kind)), (int) $r->planned, (int) $r->sent, (int) $r->failed, (int) $r->confirmed, (int) $r->no_response, (int) $r->opted_out])->all(), chart: ['type' => 'bar', 'value' => 2]),
            $this->table('Missed-dose follow-ups that came back', ['Follow-ups sent', 'Dose recorded afterwards', 'Came back %'],
                [[(int) ($came->sent ?? 0), (int) ($came->back ?? 0), ($came->sent ?? 0) > 0 ? round(100 * (int) $came->back / (int) $came->sent, 1) : 0]], percent: [2]),
        ];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function sms(CarbonImmutable $from, CarbonImmutable $to, array $branchIds): array
    {
        $cost = (int) config('vet.sms.semaphore.credit_cost_centavos', 56);
        $rows = DB::table('reminders')->where('channel', 'SMS')->whereIn('status', ['SENT', 'FAILED'])->whereBetween('sent_at', [$from, $to])
            ->whereIn(DB::raw('COALESCE(branch_id, \''.(string) CurrentClinic::defaultBranchId().'\')'), $branchIds)
            ->selectRaw("DATE_FORMAT(sent_at, '%Y-%m') as ym, COUNT(*) as texts, SUM(COALESCE(credits, 0)) as credits")->groupBy('ym')->orderBy('ym')->get();

        return [$this->table('SMS credits per month', ['Month', 'Texts', 'Credits', 'Estimated cost'], $rows->map(fn ($r) => [$r->ym, (int) $r->texts, (int) $r->credits, (int) $r->credits * $cost])->all(), money: [3], chart: ['type' => 'time', 'value' => 2])];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function stock(array $branchIds): array
    {
        $value = DB::table('stock_batches as b')->join('inventory_items as i', 'i.id', '=', 'b.item_id')->join('branches as br', 'br.id', '=', 'i.branch_id')
            ->whereIn('i.branch_id', $branchIds)->where('b.quantity_on_hand', '>', 0)
            ->selectRaw('br.name as branch, i.category, SUM(b.quantity_on_hand * b.cost_price) as value, SUM(b.quantity_on_hand * i.selling_price) as retail')
            ->groupBy('br.name', 'i.category')->orderBy('br.name')->orderBy('i.category')->get();
        $expiring = DB::table('stock_batches as b')->join('inventory_items as i', 'i.id', '=', 'b.item_id')->join('branches as br', 'br.id', '=', 'i.branch_id')
            ->whereIn('i.branch_id', $branchIds)->where('b.quantity_on_hand', '>', 0)->whereNotNull('b.expiry_date')
            ->whereDate('b.expiry_date', '<=', today()->addDays(StockAlerts::EXPIRY_DAYS))
            ->selectRaw('br.name as branch, i.name, b.lot_number, b.expiry_date, b.quantity_on_hand as qty, b.quantity_on_hand * b.cost_price as value')->orderBy('b.expiry_date')->limit(1000)->get();

        return [
            $this->table('Stock value (at cost) and retail value', ['Branch', 'Category', 'At cost', 'At selling price'], $value->map(fn ($r) => [$r->branch, $r->category, (int) round((float) $r->value), (int) round((float) $r->retail)])->all(), money: [2, 3]),
            $this->table('Expiring within '.StockAlerts::EXPIRY_DAYS.' days, or expired with stock left', ['Branch', 'Item', 'Lot', 'Expiry', 'Quantity', 'Value at cost'],
                $expiring->map(fn ($r) => [$r->branch, $r->name, $r->lot_number, $r->expiry_date, rtrim(rtrim((string) $r->qty, '0'), '.'), (int) round((float) $r->value)])->all(), money: [5]),
        ];
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function noShows(CarbonImmutable $from, CarbonImmutable $to, array $branchIds): array
    {
        $rows = DB::table('appointments as a')->leftJoin('users as u', 'u.id', '=', 'a.vet_id')
            ->whereIn('a.branch_id', $branchIds)->whereBetween('a.starts_at', [$from, $to])->where('a.starts_at', '<', now())
            ->whereIn('a.status', ['DONE', 'NO_SHOW', 'CHECKED_IN', 'IN_CONSULTATION'])
            ->selectRaw("COALESCE(u.name, 'No vet chosen') as vet, COUNT(*) as total, SUM(a.status = 'NO_SHOW') as missed")->groupBy('vet')->orderBy('vet')->get();
        $total = (int) $rows->sum('total');
        $missed = (int) $rows->sum('missed');
        $out = $rows->map(fn ($r) => [$r->vet, (int) $r->total, (int) $r->missed, (int) $r->total > 0 ? round(100 * (int) $r->missed / (int) $r->total, 1) : 0])->all();
        $out[] = ['All vets', $total, $missed, $total > 0 ? round(100 * $missed / $total, 1) : 0];

        return [$this->table('No-shows (appointments that were due to happen)', ['Vet', 'Appointments', 'No-shows', 'No-show %'], $out, percent: [3], chart: ['type' => 'bar', 'value' => 3, 'skipLast' => true])];
    }

    /**
     * How many different pets and owners came in (a pet seen twice counts once per period).
     * First table: this week, this month and this year so far, plus the chosen dates.
     *
     * @param  list<string>  $branchIds
     * @return list<Table>
     */
    private function patientsSeen(CarbonImmutable $from, CarbonImmutable $to, array $branchIds): array
    {
        $base = fn () => DB::table('visits')->join('pets', 'pets.id', '=', 'visits.pet_id')->whereIn('visits.branch_id', $branchIds);
        $counts = 'COUNT(DISTINCT visits.pet_id) as pets, COUNT(DISTINCT pets.owner_id) as owners, COUNT(*) as visits';
        $row = fn (string $label, CarbonImmutable $a, CarbonImmutable $b) => (function () use ($base, $counts, $label, $a, $b) {
            $r = $base()->whereBetween('visits.started_at', [$a, $b])->selectRaw($counts)->first();

            return [$label, (int) ($r->pets ?? 0), (int) ($r->owners ?? 0), (int) ($r->visits ?? 0)];
        })();

        $now = CarbonImmutable::now();
        $glance = [
            $row('This week (from Monday)', $now->startOfWeek(CarbonImmutable::MONDAY), $now->endOfDay()),
            $row('This month', $now->startOfMonth(), $now->endOfDay()),
            $row('This year', $now->startOfYear(), $now->endOfDay()),
            $row('Chosen dates', $from, $to),
        ];

        $grouped = fn (string $expr) => $base()->whereBetween('visits.started_at', [$from, $to])
            ->selectRaw("$expr as p, $counts")->groupBy('p')->orderBy('p')->get();

        $weeks = $grouped('DATE(DATE_SUB(visits.started_at, INTERVAL WEEKDAY(visits.started_at) DAY))')
            ->map(fn ($r) => ['Week of '.CarbonImmutable::parse((string) $r->p)->format('j M Y'), (int) $r->pets, (int) $r->owners, (int) $r->visits])->all();
        $months = $grouped("DATE_FORMAT(visits.started_at, '%Y-%m')")
            ->map(fn ($r) => [(string) $r->p, (int) $r->pets, (int) $r->owners, (int) $r->visits])->all();
        $years = $grouped('YEAR(visits.started_at)')
            ->map(fn ($r) => [(string) $r->p, (int) $r->pets, (int) $r->owners, (int) $r->visits])->all();

        $cols = fn (string $first) => [$first, 'Pets seen', 'Owners', 'Visits'];

        return [
            $this->table('At a glance (each pet and owner counted once per period)', $cols('Period'), $glance),
            $this->table('Per week', $cols('Week'), $weeks, chart: ['type' => 'bar', 'value' => 1]),
            $this->table('Per month', $cols('Month'), $months, chart: ['type' => 'time', 'value' => 1]),
            $this->table('Per year', $cols('Year'), $years, chart: ['type' => 'bar', 'value' => 1]),
        ];
    }

    /** @return list<Table> */
    private function newOwners(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('owners')->whereBetween('created_at', [$from, $to])->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as ym, COUNT(*) as n")->groupBy('ym')->orderBy('ym')->get();

        return [$this->table('New owners (shared by all branches)', ['Month', 'New owners'], $rows->map(fn ($r) => [$r->ym, (int) $r->n])->all(), chart: ['type' => 'time', 'value' => 1])];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<int>  $money
     * @param  list<int>  $percent
     * @param  Chart|null  $chart
     * @return Table
     */
    private function table(string $title, array $columns, array $rows, array $money = [], array $percent = [], ?array $chart = null): array
    {
        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'money' => $money, 'percent' => $percent, 'chart' => $chart];
    }

    /**
     * The few numbers shown above a report, worked out from its own tables so they always agree.
     *
     * @param  list<Table>  $tables
     * @return list<Stat>
     */
    private function summary(string $key, array $tables): array
    {
        $col = fn (int $table, int $index) => collect($tables[$table]['rows'] ?? [])->pluck($index)->map(fn ($v) => (float) $v);
        $num = fn (float|int $v) => number_format((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 1);
        $stat = fn (string $label, string $value) => ['label' => $label, 'value' => $value];

        switch ($key) {
            case 'visits':
                $perDay = $col(0, 1);
                $days = $tables[0]['rows'];
                $busiest = collect($days)->sortByDesc(1)->first();

                return [
                    $stat('Total visits', $num($perDay->sum())),
                    $stat('Signed', $num($col(1, 2)->sum())),
                    $stat('Average on days with visits', $num(round($perDay->avg() ?? 0, 1))),
                    $stat('Busiest day', $busiest ? CarbonImmutable::parse((string) $busiest[0])->format('j M').' ('.$busiest[1].')' : '—'),
                ];
            case 'patients_seen':
                return collect($tables[0]['rows'] ?? [])->map(fn (array $r) => $stat(
                    str_replace(' (from Monday)', '', (string) $r[0]),
                    $num((float) $r[1]).' pets'
                ) + ['note' => $num((float) $r[2]).' owners · '.$num((float) $r[3]).' visits'])->all();
            case 'revenue':
                return [
                    $stat('Invoiced', Money::format((int) $col(0, 1)->sum())),
                    $stat('Collected', Money::format((int) $col(1, 2)->sum())),
                    $stat('Payments', $num($col(1, 1)->sum())),
                ];
            case 'unpaid':
                return [
                    $stat('Unpaid balance', Money::format((int) $col(0, 2)->sum())),
                    $stat('Unpaid invoices', $num($col(0, 1)->sum())),
                    $stat('Oldest', $col(1, 4)->max() !== null ? $num($col(1, 4)->max()).' days' : '—'),
                ];
            case 'vaccines_due':
                return [$stat('Pets due in 30 days', $num(count($tables[0]['rows'])))];
            case 'reminders':
                return [
                    $stat('Planned', $num($col(0, 1)->sum())),
                    $stat('Sent', $num($col(0, 2)->sum())),
                    $stat('Confirmed', $num($col(0, 4)->sum())),
                    $stat('Failed', $num($col(0, 3)->sum())),
                ];
            case 'sms':
                return [
                    $stat('Texts', $num($col(0, 1)->sum())),
                    $stat('Credits', $num($col(0, 2)->sum())),
                    $stat('Estimated cost', Money::format((int) $col(0, 3)->sum())),
                ];
            case 'stock':
                return [
                    $stat('Stock at cost', Money::format((int) $col(0, 2)->sum())),
                    $stat('At selling price', Money::format((int) $col(0, 3)->sum())),
                    $stat('Expiring batches', $num(count($tables[1]['rows'] ?? []))),
                ];
            case 'no_shows':
                $all = end($tables[0]['rows']) ?: [null, 0, 0, 0];

                return [
                    $stat('Appointments', $num((float) $all[1])),
                    $stat('No-shows', $num((float) $all[2])),
                    $stat('No-show rate', $num((float) $all[3]).'%'),
                ];
            case 'new_owners':
                return [$stat('New owners', $num($col(0, 1)->sum()))];
            default:
                return [];
        }
    }
}
