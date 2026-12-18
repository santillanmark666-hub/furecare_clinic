<?php

namespace Database\Seeders;

use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\InventoryItem;
use App\Models\LabPanelTemplate;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\User;
use App\Models\Visit;
use App\Services\Billing\Invoices;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Milestone 6 demo data (fake only): invoices for past visits, mostly paid by various
 * methods, some unpaid or partly paid, one voided, one refunded, one discount waiting
 * for approval, today's payments for the end-of-day summary, a few drafts and a
 * counter sale. Payment dates follow the visit dates.
 */
class DemoBillingSeeder extends Seeder
{
    private const METHODS = [PaymentMethod::CASH, PaymentMethod::CASH, PaymentMethod::GCASH, PaymentMethod::CARD, PaymentMethod::MAYA, PaymentMethod::BANK_TRANSFER];

    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        mt_srand(6);
        $frontDesk = User::query()->where('role', Role::FRONT_DESK)->orderBy('email')->firstOrFail();
        $admin = User::query()->where('role', Role::ADMIN)->orderBy('email')->firstOrFail();
        $billing = app(Invoices::class);

        LabPanelTemplate::query()->where('name', 'CBC')->update(['price' => 85000]);
        LabPanelTemplate::query()->where('name', 'Blood chemistry')->update(['price' => 180000]);
        LabPanelTemplate::query()->where('name', 'Urinalysis')->update(['price' => 45000]);

        $visits = Visit::query()->with('pet')->where('status', VisitStatus::SIGNED)->orderBy('started_at')->get();
        $last = $visits->count() - 1;

        foreach ($visits as $n => $visit) {
            $when = CarbonImmutable::parse($visit->started_at)->addMinutes(45);
            $this->travel($when);
            $invoice = $billing->draftForVisit($visit);

            if ($n >= $last - 2) {
                continue; // today's last visits: drafts for front desk to finish
            }

            if ($n === 4) {
                // A large discount waiting for admin approval.
                $line = $invoice->lines()->firstOrFail();
                $billing->updateLine($line, (string) $line->quantity, $line->unit_price, min($line->unit_price, 60000));
                $billing->requestDiscountApproval($invoice->refresh(), $frontDesk, 'Senior citizen and long-time client (demo)');

                continue;
            }

            if ($n % 9 === 0 && $invoice->lines()->exists()) {
                $line = $invoice->lines()->firstOrFail();
                $billing->updateLine($line, (string) $line->quantity, $line->unit_price, (int) round($line->unit_price * 0.1));
            }

            $billing->finalise($invoice->refresh(), $frontDesk);
            $invoice->refresh();
            if ($invoice->total === 0) {
                continue;
            }

            $method = self::METHODS[$n % count(self::METHODS)];
            $ref = $method === PaymentMethod::CASH ? null : 'DEMO-'.str_pad((string) mt_rand(1, 999999), 6, '0', STR_PAD_LEFT);

            match (true) {
                $n % 11 === 3 => null, // unpaid
                $n % 7 === 2 => $billing->takePayment($invoice, intdiv($invoice->total, 2), $method, $ref, $frontDesk), // partly paid
                default => $billing->takePayment($invoice, $invoice->total, $method, $ref, $frontDesk),
            };

            if ($n === 6) {
                $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
                $billing->refund($payment, $payment->amount, 'Charged twice by mistake (demo)', $admin);
                $billing->void($invoice->refresh(), 'Duplicate invoice (demo)', $admin);
            } elseif ($n === 8) {
                $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();
                $billing->refund($payment, min($payment->amount, 20000), 'Procedure not done (demo)', $admin);
            }
        }

        // A counter sale today.
        $this->travel(($this->realNow ?? CarbonImmutable::now())->setTime(11, 15));
        $owner = Owner::query()->orderBy('created_at')->firstOrFail();
        $sale = $billing->draftForOwner($owner);
        $food = InventoryItem::query()->where('name', 'like', 'Dog kibble%')->first();
        if ($food) {
            $billing->addItem($sale, $food, '1');
        }
        $billing->addManual($sale, 'Nail trim (demo)', '1', 20000);
        $billing->finalise($sale->refresh(), $frontDesk);
        $billing->takePayment($sale->refresh(), $sale->total, PaymentMethod::GCASH, 'DEMO-778899', $frontDesk);

        $this->travelBack();
    }

    private ?CarbonImmutable $realNow = null;

    /** Pretends the billing happened right after each visit, so dates look real. */
    private function travel(CarbonImmutable $to): void
    {
        $this->realNow ??= CarbonImmutable::now();
        CarbonImmutable::setTestNow($to->min($this->realNow));
        Carbon::setTestNow($to->min($this->realNow));
    }

    private function travelBack(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
    }
}
