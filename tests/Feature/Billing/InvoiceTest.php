<?php

use App\Enums\AppointmentStatus;
use App\Enums\ApprovalStatus;
use App\Enums\InvoiceLineSource;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\ClinicSettings;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceSequence;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\ServiceType;
use App\Services\Billing\InvoiceNumbers;
use App\Services\Billing\Invoices;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use App\Services\Prescriptions\Prescriptions;
use App\Services\Visits\VisitRecorder;
use App\Support\CurrentClinic;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->desk = staff(Role::FRONT_DESK);
    $this->admin = staff(Role::ADMIN);
    $this->actingAs($this->vet);
    $this->billing = app(Invoices::class);
    $branch = app(CurrentClinic::class)->branch();

    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->consult = ServiceType::query()->create(['name' => 'Consultation', 'category' => 'CONSULT', 'price' => 50000]);
    $this->xray = ServiceType::query()->create(['name' => 'X-ray', 'category' => 'LAB', 'price' => 120000]);
    $this->drug = InventoryItem::query()->create(['branch_id' => $branch->id, 'name' => 'Amoxicillin 250 mg tablet', 'category' => 'DRUG', 'unit' => 'tablet', 'selling_price' => 2500]);
    $this->food = InventoryItem::query()->create(['branch_id' => $branch->id, 'name' => 'Dog kibble 2 kg', 'category' => 'FOOD', 'unit' => 'bag', 'selling_price' => 65000]);
    app(Stock::class)->receive($this->drug, '100', 'A', today()->addYear()->toDateString(), 800);
    app(Stock::class)->receive($this->food, '5', 'F', today()->addYear()->toDateString(), 40000);

    $appointment = Appointment::query()->create(['branch_id' => $branch->id, 'pet_id' => $this->pet->id, 'owner_id' => $this->owner->id, 'vet_id' => $this->vet->id,
        'service_type_id' => $this->consult->id, 'starts_at' => now(), 'duration_minutes' => 30, 'source' => 'WALK_IN', 'status' => AppointmentStatus::CHECKED_IN]);
    $this->visit = app(VisitRecorder::class)->start($this->pet, $this->vet, 'Limping');
    $this->visit->forceFill(['appointment_id' => $appointment->id])->save();
});

function signedVisitWithItems(object $t): Invoice
{
    app(VisitRecorder::class)->addProcedure($t->visit, $t->xray->id, 1, null);
    $rx = app(Prescriptions::class)->prescribe($t->visit, ['item_id' => $t->drug->id, 'dose' => '250', 'dose_unit' => 'mg', 'frequency' => 'Twice a day (BID)', 'quantity' => '10'], $t->vet);
    app(Prescriptions::class)->dispense($rx, $t->desk);
    app(VisitRecorder::class)->sign($t->visit->refresh(), $t->vet);

    return Invoice::query()->where('visit_id', $t->visit->id)->sole();
}

it('fills a draft invoice from the visit automatically', function () {
    $invoice = signedVisitWithItems($this);

    expect($invoice->status)->toBe(InvoiceStatus::DRAFT)
        ->and($invoice->lines()->pluck('description')->sort()->values()->all())->toBe(['Amoxicillin 250 mg tablet', 'Consultation', 'X-ray'])
        ->and($invoice->total)->toBe(50000 + 120000 + 10 * 2500);

    // Syncing again adds nothing twice.
    $this->billing->syncFromVisit($invoice);
    expect($invoice->lines()->count())->toBe(3);
});

it('numbers invoices per branch and year without gaps or repeats', function () {
    $numbers = app(InvoiceNumbers::class);
    $branch = app(CurrentClinic::class)->branch()->id;

    expect($numbers->next($branch, 2027))->toBe('INV-2027-000001')
        ->and($numbers->next($branch, 2027))->toBe('INV-2027-000002')
        ->and($numbers->next($branch, 2028))->toBe('INV-2028-000001')
        ->and(InvoiceSequence::query()->count())->toBe(2);
});

it('finalises, takes partial and full payments, and shows the owner balance', function () {
    $invoice = signedVisitWithItems($this);
    $this->billing->finalise($invoice, $this->desk);

    expect($invoice->number)->toStartWith('INV-'.now()->year.'-')
        ->and($invoice->status)->toBe(InvoiceStatus::UNPAID)
        ->and(Invoices::ownerBalance($this->owner))->toBe(195000);

    $this->billing->takePayment($invoice, 100000, PaymentMethod::CASH, null, $this->desk);
    expect($invoice->refresh()->status)->toBe(InvoiceStatus::PARTLY_PAID)->and($invoice->balance)->toBe(95000);

    expect(fn () => $this->billing->takePayment($invoice, 95001, PaymentMethod::GCASH, 'X', $this->desk))->toThrow(InvalidArgumentException::class);
    $this->billing->takePayment($invoice, 95000, PaymentMethod::GCASH, 'REF1', $this->desk);
    expect($invoice->refresh()->status)->toBe(InvoiceStatus::PAID)->and(Invoices::ownerBalance($this->owner))->toBe(0);
});

it('locks lines once final', function () {
    $invoice = signedVisitWithItems($this);
    $this->billing->finalise($invoice, $this->desk);

    expect(fn () => $this->billing->addManual($invoice->refresh(), 'Extra', '1', 100))->toThrow(InvalidArgumentException::class);
});

it('takes counter items from stock when the invoice is finalised', function () {
    $sale = $this->billing->draftForOwner($this->owner);
    $this->billing->addItem($sale, $this->food, '2');
    expect(Stock::onHand($this->food))->toBe('5');

    $this->billing->finalise($sale->refresh(), $this->desk);
    expect(Stock::onHand($this->food))->toBe('3')
        ->and($sale->lines()->sole()->stock_deducted)->toBeTrue();
});

it('does not finalise when counter stock is short, and changes nothing', function () {
    $sale = $this->billing->draftForOwner($this->owner);
    $this->billing->addItem($sale, $this->food, '9');

    expect(fn () => $this->billing->finalise($sale->refresh(), $this->desk))->toThrow(InsufficientStock::class);
    expect($sale->refresh()->status)->toBe(InvoiceStatus::DRAFT)->and($sale->number)->toBeNull()->and(Stock::onHand($this->food))->toBe('5');
});

it('keeps dispensed items from being changed or removed on the invoice', function () {
    $invoice = signedVisitWithItems($this);
    $line = $invoice->lines()->where('source_type', InvoiceLineSource::ITEM)->sole();

    expect(fn () => $this->billing->removeLine($line))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->billing->updateLine($line, '5', $line->unit_price, 0))->toThrow(InvalidArgumentException::class);

    // Price and discount can still change.
    $this->billing->updateLine($line, '10', 2000, 500);
    expect($line->refresh()->line_total)->toBe(19500);
});

it('needs admin approval for discounts above the threshold', function () {
    $invoice = signedVisitWithItems($this);
    $line = $invoice->lines()->where('description', 'X-ray')->sole();
    $this->billing->updateLine($line, '1', 120000, 60000); // threshold is ₱500

    expect($this->billing->needsDiscountApproval($invoice->refresh()))->toBeTrue()
        ->and(fn () => $this->billing->finalise($invoice, $this->desk))->toThrow(InvalidArgumentException::class);

    $approval = $this->billing->requestDiscountApproval($invoice, $this->desk, 'Loyal client');
    expect($approval->status)->toBe(ApprovalStatus::PENDING);

    $this->billing->decideDiscount($approval, $this->admin, true);
    $this->billing->finalise($invoice->refresh(), $this->desk);
    expect($invoice->refresh()->status)->toBe(InvoiceStatus::UNPAID)->and($invoice->discount_total)->toBe(60000);
});

it('computes VAT inside the total only when the clinic is VAT registered', function () {
    $invoice = signedVisitWithItems($this);
    expect($invoice->vat_amount)->toBe(0);

    ClinicSettings::query()->update(['vat_registered' => true, 'vat_rate' => 12]);
    app(CurrentClinic::class)->forget();
    $this->billing->recalculate($invoice);

    expect($invoice->refresh()->total)->toBe(195000)
        ->and($invoice->vat_amount)->toBe((int) round(195000 * 12 / 112));
});

it('voids only with a reason and after refunds, and keeps the invoice visible', function () {
    $invoice = signedVisitWithItems($this);
    $this->billing->finalise($invoice, $this->desk);
    $payment = $this->billing->takePayment($invoice, 50000, PaymentMethod::CASH, null, $this->desk);

    expect(fn () => $this->billing->void($invoice->refresh(), 'Wrong owner', $this->admin))->toThrow(InvalidArgumentException::class);

    $this->billing->refund($payment, 50000, 'Wrong owner', $this->admin);
    expect($invoice->refresh()->amount_paid)->toBe(0)->and($invoice->status)->toBe(InvoiceStatus::UNPAID);

    expect(fn () => $this->billing->void($invoice, ' ', $this->admin))->toThrow(InvalidArgumentException::class);
    $this->billing->void($invoice, 'Wrong owner', $this->admin);

    expect(Invoice::query()->find($invoice->id))->status->toBe(InvoiceStatus::VOID)->void_reason->toBe('Wrong owner')->balance->toBe(0);
});

it('cannot refund more than was paid', function () {
    $invoice = signedVisitWithItems($this);
    $this->billing->finalise($invoice, $this->desk);
    $payment = $this->billing->takePayment($invoice, 10000, PaymentMethod::CASH, null, $this->desk);
    $this->billing->refund($payment, 6000, 'Part', $this->admin);

    expect(fn () => $this->billing->refund($payment, 4001, 'Too much', $this->admin))->toThrow(InvalidArgumentException::class);
});

it('opens a second draft for items dispensed after the invoice was final', function () {
    $invoice = signedVisitWithItems($this);
    $this->billing->finalise($invoice, $this->desk);

    $rx = app(Prescriptions::class)->prescribe($this->visit, ['item_id' => $this->drug->id, 'dose' => '250', 'dose_unit' => 'mg', 'frequency' => 'Once a day (SID)', 'quantity' => '4'], $this->vet);
    app(Prescriptions::class)->dispense($rx, $this->desk);

    $drafts = Invoice::query()->where('visit_id', $this->visit->id)->where('status', InvoiceStatus::DRAFT)->get();
    expect($drafts)->toHaveCount(1)
        ->and($drafts->first()->lines()->sole()->quantity)->toEqual('4.000');
});

it('shows discount approvals only for the branch being worked in', function () {
    $invoice = signedVisitWithItems($this);
    $line = $invoice->lines()->where('description', 'X-ray')->sole();
    $this->billing->updateLine($line, '1', 120000, 60000);
    $this->billing->requestDiscountApproval($invoice->refresh(), $this->desk, 'Loyal client');

    $main = app(CurrentClinic::class)->branch();
    $north = Branch::query()->create(['name' => 'North demo branch', 'active' => true]);
    $this->admin->forceFill(['branch_ids' => [$main->id, $north->id]])->save();
    $this->actingAs($this->admin);

    expect(Livewire::test('pages::billing.index')->get('approvals'))->toHaveCount(1);

    expect(app(CurrentClinic::class)->switchTo($north->id))->toBeTrue();
    expect(Livewire::test('pages::billing.index')->assertOk()->get('approvals'))->toBeEmpty();
    $this->get(route('billing.index'))->assertOk();
    $this->get(route('dashboard'))->assertOk();
});
