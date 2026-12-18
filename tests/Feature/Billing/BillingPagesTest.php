<?php

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Mail\BillingDocumentMail;
use App\Models\AccessLog;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Payment;
use App\Services\Billing\Invoices;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->desk = staff(Role::FRONT_DESK);
    $this->actingAs($this->desk);
    $this->owner = Owner::query()->create(['full_name' => 'Ana Reyes', 'mobile' => '+639001234567', 'email' => 'ana@example.test']);
    $this->invoice = app(Invoices::class)->draftForOwner($this->owner);
});

it('lets front desk add lines, finalise and take a payment', function () {
    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice])
        ->set('manualDescription', 'Grooming')
        ->set('manualPrice', '350')
        ->call('addManual')
        ->assertHasNoErrors()
        ->call('finalise')
        ->call('openPayment')
        ->assertSet('payAmount', '350.00')
        ->set('payMethod', 'GCASH')
        ->set('payReference', '')
        ->call('takePayment')
        ->assertHasErrors('payReference')
        ->set('payReference', 'GC123')
        ->call('takePayment')
        ->assertHasNoErrors();

    expect($this->invoice->refresh())->status->toBe(InvoiceStatus::PAID)->total->toBe(35000);
});

it('only lets admins void and refund', function () {
    app(Invoices::class)->addManual($this->invoice, 'Grooming', '1', 35000);
    app(Invoices::class)->finalise($this->invoice->refresh(), $this->desk);
    $payment = app(Invoices::class)->takePayment($this->invoice->refresh(), 35000, PaymentMethod::CASH, null, $this->desk);

    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice])
        ->call('openRefund', $payment->id)->assertForbidden();
    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice])
        ->set('voidReason', 'x')->call('void')->assertForbidden();

    $this->actingAs(staff(Role::ADMIN));
    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice])
        ->call('openRefund', $payment->id)
        ->set('refundReason', 'Customer changed mind')
        ->call('refund')
        ->assertHasNoErrors()
        ->set('voidReason', 'Not needed')
        ->call('void')
        ->assertHasNoErrors();

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::VOID);
});

it('prints and emails receipts, labelled as acknowledgement receipts', function () {
    Mail::fake();
    app(Invoices::class)->addManual($this->invoice, 'Grooming', '1', 35000);
    app(Invoices::class)->finalise($this->invoice->refresh(), $this->desk);
    $payment = app(Invoices::class)->takePayment($this->invoice->refresh(), 35000, PaymentMethod::CASH, null, $this->desk);

    $pdf = $this->get(route('payments.receipt', $payment))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect(substr($pdf, 0, 4))->toBe('%PDF');
    $this->get(route('invoices.pdf', $this->invoice))->assertOk();

    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice])->call('email', 'receipt', $payment->id);
    Mail::assertSent(BillingDocumentMail::class, fn ($m) => $m->hasTo('ana@example.test'));
});

it('renders the acknowledgement wording on the receipt', function () {
    app(Invoices::class)->addManual($this->invoice, 'Grooming', '1', 35000);
    app(Invoices::class)->finalise($this->invoice->refresh(), $this->desk);
    $payment = app(Invoices::class)->takePayment($this->invoice->refresh(), 35000, PaymentMethod::CASH, null, $this->desk);

    $html = view('pdf.receipt', ['payment' => $payment->load(['invoice.owner', 'invoice.lines', 'receivedBy', 'refunds']), 'invoice' => $payment->invoice,
        'settings' => app(CurrentClinic::class)->settings(), 'branch' => app(CurrentClinic::class)->branch(), 'clinicName' => 'Demo'])->render();
    expect($html)->toContain('ACKNOWLEDGEMENT RECEIPT')->toContain('not a BIR official receipt');
});

it('summarises the day by payment method', function () {
    app(Invoices::class)->addManual($this->invoice, 'Grooming', '1', 35000);
    app(Invoices::class)->finalise($this->invoice->refresh(), $this->desk);
    app(Invoices::class)->takePayment($this->invoice->refresh(), 20000, PaymentMethod::CASH, null, $this->desk);
    app(Invoices::class)->takePayment($this->invoice->refresh(), 15000, PaymentMethod::MAYA, 'M1', $this->desk);

    $summary = Livewire::test('pages::billing.end-of-day')->get('summary');
    expect($summary['rows']['CASH'])->toBe(['count' => 1, 'received' => 20000, 'refunded' => 0])
        ->and($summary['rows']['MAYA']['received'])->toBe(15000)
        ->and($summary['invoices'])->toBe(1);
});

it('shows the billing section and balance on the owner page', function () {
    app(Invoices::class)->addManual($this->invoice, 'Grooming', '1', 35000);
    app(Invoices::class)->finalise($this->invoice->refresh(), $this->desk);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->assertSee($this->invoice->refresh()->number)
        ->assertSee('₱350.00')
        ->call('toggleInvoice', $this->invoice->id)
        ->assertSee('Grooming');
});

it('hides billing from vets who may only view it', function () {
    $this->actingAs(staff(Role::VET));
    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice])
        ->set('manualDescription', 'X')->set('manualPrice', '1')->call('addManual')->assertForbidden();
    expect(Payment::query()->count())->toBe(0);
});

it('deletes a draft from the list and from the invoice page, and logs it', function () {
    Livewire::test('pages::billing.index')
        ->assertSeeHtml('data-test="delete-draft-row"')
        ->call('deleteDraft', $this->invoice->id)
        ->assertHasNoErrors();
    expect(Invoice::query()->find($this->invoice->id))->toBeNull()
        ->and(AccessLog::query()->where('entity_id', $this->invoice->id)->where('action', 'DELETE')->exists())->toBeTrue();

    $second = app(Invoices::class)->draftForOwner($this->owner);
    Livewire::test('pages::billing.invoice', ['invoice' => $second])
        ->assertSeeHtml('data-test="delete-draft"')
        ->call('deleteDraft')
        ->assertRedirect(route('billing.index'));
    expect(Invoice::query()->find($second->id))->toBeNull();
});

it('never deletes a finalised invoice', function () {
    $invoices = app(Invoices::class);
    $invoices->addManual($this->invoice, 'Grooming', '1', 35000);
    $invoices->finalise($this->invoice->refresh(), $this->desk);

    Livewire::test('pages::billing.invoice', ['invoice' => $this->invoice->refresh()])
        ->assertDontSeeHtml('data-test="delete-draft"');
    expect(fn () => $invoices->deleteDraft($this->invoice->refresh(), $this->desk))->toThrow(InvalidArgumentException::class);
    expect(Invoice::query()->find($this->invoice->id))->not->toBeNull();
});
