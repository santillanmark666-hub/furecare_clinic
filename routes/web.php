<?php

use App\Http\Controllers\AccessLogExportController;
use App\Http\Controllers\AnnouncementImageController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\BillingDocumentController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\ControlledDrugLogExportController;
use App\Http\Controllers\DataRequestExportController;
use App\Http\Controllers\ImportReportController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\PetPhotoController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\Portal\PortalLoginController;
use App\Http\Controllers\PrescriptionPrintController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\ReminderReplyController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\VaccinationCertificateController;
use App\Http\Controllers\VisitPrintController;
use App\Http\Middleware\OwnerPortalEnabled;
use Illuminate\Support\Facades\Route;

Route::get('/', LandingController::class)->name('home');

// Public booking request page (SPEC 6.5): no login; sending is rate limited per IP.
Route::get('book', [PublicBookingController::class, 'create'])->name('booking.create');
Route::post('book', [PublicBookingController::class, 'store'])->middleware('throttle:5,10')->name('booking.store');
Route::get('announcements/{announcement}/image', AnnouncementImageController::class)->middleware('throttle:120,1')->name('announcements.image');
Route::get('book/sent', [PublicBookingController::class, 'thanks'])->name('booking.thanks');

// Reminder reply links (SPEC 6.4): no login, single-use token, rate limited.
Route::get('r/{token}', [ReminderReplyController::class, 'show'])->middleware('throttle:30,1')->name('reminders.reply');
Route::post('r/{token}', [ReminderReplyController::class, 'respond'])->middleware('throttle:10,1')->name('reminders.respond');

Route::middleware('staff')->group(function () {
    Route::livewire('today', 'pages::today')->name('dashboard');
    Route::post('branch', BranchSwitchController::class)->name('branch.switch');

    // Milestone 13: reports (SPEC 6.12). The page lists only the reports the role may open.
    Route::livewire('reports', 'pages::reports.index')->middleware('can:app.use')->name('reports.index');
    Route::get('reports/{report}/export', ReportExportController::class)->middleware('throttle:20,1')->name('reports.export');

    // Milestone 6: billing, payments, receipts, end of day (SPEC 6.7).
    Route::livewire('billing', 'pages::billing.index')->middleware('can:billing.view')->name('billing.index');
    Route::livewire('billing/end-of-day', 'pages::billing.end-of-day')->middleware('can:billing.take-payment')->name('billing.eod');
    Route::livewire('invoices/{invoice}', 'pages::billing.invoice')->middleware('can:billing.view')->name('invoices.show');
    Route::get('invoices/{invoice}/pdf', [BillingDocumentController::class, 'invoice'])->middleware(['can:billing.view', 'throttle:30,1'])->name('invoices.pdf');
    Route::get('payments/{payment}/receipt', [BillingDocumentController::class, 'receipt'])->middleware(['can:billing.view', 'throttle:30,1'])->name('payments.receipt');

    // Milestone 5: inventory, prescriptions, controlled drug log (SPEC 6.6).
    Route::livewire('inventory', 'pages::inventory.index')->middleware('can:inventory.view')->name('inventory.index');
    Route::livewire('inventory/controlled', 'pages::inventory.controlled')->middleware('can:controlled-log.view')->name('inventory.controlled');
    Route::get('inventory/controlled/export', ControlledDrugLogExportController::class)->middleware(['can:controlled-log.export', 'throttle:10,1'])->name('inventory.controlled.export');
    Route::get('prescriptions/{prescription}/print', PrescriptionPrintController::class)->middleware(['can:prescriptions.view', 'throttle:30,1'])->name('prescriptions.print');

    // Milestone 4: vaccines, reminders and certificates (SPEC 6.4).
    Route::livewire('reminders', 'pages::reminders.board')->middleware('can:reminders.view')->name('reminders.index');
    Route::get('pets/{pet}/certificate', VaccinationCertificateController::class)->middleware(['can:care.view', 'throttle:30,1'])->name('pets.certificate');

    // Milestone 2: appointments, walk-in queue and booking requests (SPEC 6.5).
    Route::livewire('calendar', 'pages::appointments.calendar')->middleware('can:appointments.view')->name('calendar');
    Route::livewire('queue', 'pages::appointments.queue')->middleware('can:appointments.view')->name('appointments.queue');
    Route::livewire('booking-requests', 'pages::appointments.requests')->middleware('can:appointments.confirm-online')->name('appointments.requests');

    // Milestone 1: owners and pets (SPEC 6.1, 6.2).
    Route::livewire('owners', 'pages::owners.index')->middleware('can:owners.view')->name('owners.index');
    Route::livewire('owners/new', 'pages::owners.create')->middleware('can:owners.edit')->name('owners.create');
    Route::livewire('owners/{owner}', 'pages::owners.show')->middleware('can:owner-page.view')->name('owners.show');
    Route::get('pets/{pet}/photo', PetPhotoController::class)->middleware('signed')->name('pets.photo');

    // Milestone 3: medical records, lab panels and files (SPEC 6.3).
    Route::livewire('visits/{visit}', 'pages::visits.show')->middleware('can:visits.view-reason')->name('visits.show');
    Route::get('visits/{visit}/print', VisitPrintController::class)->middleware(['can:visits.view-reason', 'throttle:30,1'])->name('visits.print');
    Route::livewire('files/{attachment}', 'pages::records.attachment')->name('attachments.show');
    Route::get('files/{attachment}/content', AttachmentController::class)->middleware('signed')->name('attachments.file');

    Route::prefix('admin')->group(function () {
        Route::livewire('announcements', 'pages::admin.announcements')
            ->middleware('can:announcements.manage')
            ->name('admin.announcements');

        Route::livewire('branches', 'pages::admin.branches')
            ->middleware('can:staff.manage')
            ->name('admin.branches');

        Route::livewire('staff', 'pages::admin.staff')
            ->middleware('can:staff.manage')
            ->name('admin.staff');

        Route::livewire('settings', 'pages::admin.clinic-settings')
            ->middleware('can:settings.manage')
            ->name('admin.settings');

        Route::livewire('sms', 'pages::admin.sms-settings')
            ->middleware('can:reminders.manage')
            ->name('admin.sms');

        Route::livewire('services', 'pages::admin.services')
            ->middleware('can:settings.manage')
            ->name('admin.services');

        Route::livewire('vaccines', 'pages::admin.vaccines')
            ->middleware('can:settings.manage')
            ->name('admin.vaccines');

        Route::livewire('lab-templates', 'pages::admin.lab-templates')
            ->middleware('can:settings.manage')
            ->name('admin.lab-templates');

        Route::livewire('data-requests', 'pages::admin.data-requests')
            ->middleware('can:data-requests.manage')
            ->name('admin.data-requests');

        Route::get('data-requests/{dataRequest}/export', DataRequestExportController::class)
            ->middleware(['can:data-requests.manage', 'throttle:5,1'])
            ->name('admin.data-requests.export');

        Route::livewire('import', 'pages::admin.import')
            ->middleware('can:import.run')
            ->name('admin.import');

        Route::get('import/{run}/reconciliation.{format}', ImportReportController::class)
            ->whereIn('format', ['csv', 'pdf'])
            ->middleware(['can:import.run', 'throttle:20,1'])
            ->name('admin.import.report');

        Route::livewire('access-log', 'pages::admin.access-log')
            ->middleware('can:access-log.view')
            ->name('admin.access-log');

        Route::get('access-log/export', AccessLogExportController::class)
            ->middleware(['can:access-log.export', 'throttle:10,1'])
            ->name('admin.access-log.export');
    });
});

require __DIR__.'/settings.php';

// Owner portal (SPEC 6.10): owners sign in with a one-time code; everything is scoped to that owner.
Route::prefix('portal')->name('portal.')->middleware(OwnerPortalEnabled::class)->group(function () {
    Route::get('login', [PortalLoginController::class, 'show'])->name('login');
    Route::post('login', [PortalLoginController::class, 'request'])->middleware('throttle:5,10')->name('request');
    Route::post('verify', [PortalLoginController::class, 'verify'])->middleware('throttle:10,10')->name('verify');

    Route::middleware('portal')->group(function () {
        Route::get('/', [PortalController::class, 'home'])->name('home');
        Route::post('logout', [PortalLoginController::class, 'logout'])->name('logout');
        Route::get('pets/{pet}', [PortalController::class, 'pet'])->name('pet');
        Route::get('pets/{pet}/certificate', [PortalController::class, 'certificate'])->middleware('throttle:20,1')->name('certificate');
        Route::get('files/{attachment}', [PortalController::class, 'file'])->middleware('throttle:30,1')->name('file');
        Route::get('invoices/{invoice}', [PortalController::class, 'invoice'])->middleware('throttle:30,1')->name('invoice');
        Route::post('invoices/{invoice}/pay', [PortalController::class, 'pay'])->name('pay');
        Route::post('appointments/{appointment}/cancel', [PortalController::class, 'cancel'])->name('cancel');
        Route::post('appointments', [PortalController::class, 'request'])->middleware('throttle:5,10')->name('request-appointment');
        Route::post('profile', [PortalController::class, 'profile'])->name('profile');
    });
});
