<?php

use App\Enums\AttachmentType;
use App\Enums\DataRequestStatus;
use App\Enums\DataRequestType;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\DataRequest;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\Billing\Invoices;
use App\Services\Privacy\OwnerAnonymiser;
use App\Services\Records\Attachments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    Storage::fake('private');
    $this->owner = Owner::query()->create(['full_name' => 'Pedro Penduko', 'mobile' => '+639001234567', 'email' => 'pedro@example.test', 'address' => '1 Sample St', 'notes' => 'Prefers mornings']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
});

it('sends security headers on every page', function () {
    $response = $this->get('/');

    $response->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'self'")->toContain("frame-ancestors 'self'")
        ->and($response->headers->has('Strict-Transport-Security'))->toBeFalse();

    $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

it('keeps the file viewer’s own stricter policy', function () {
    // The attachment controller sets default-src none; the middleware must not replace it.
    expect(file_get_contents(app_path('Http/Controllers/AttachmentController.php')))->toContain("default-src 'none'");
});

it('exports an owner’s data as a ZIP with the data and files', function () {
    $admin = staff(Role::ADMIN);
    $this->actingAs($admin);
    $upload = UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    app(Attachments::class)->upload($upload, $this->owner, $this->pet, AttachmentType::LAB_REPORT, 'Sample report');
    $request = DataRequest::query()->create(['owner_id' => $this->owner->id, 'type' => DataRequestType::EXPORT, 'status' => DataRequestStatus::OPEN]);

    $response = $this->get(route('admin.data-requests.export', $request))->assertOk();
    $zipPath = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i));
    $data = json_decode((string) $zip->getFromName('data.json'), true);

    expect($names->contains('data.json'))->toBeTrue()
        ->and($names->filter(fn ($n) => str_starts_with($n, 'files/'))->count())->toBe(1)
        ->and($data['owner']['full_name'])->toBe('Pedro Penduko')
        ->and($data['pets'][0]['name'])->toBe('Bantay')
        ->and($request->refresh()->status)->toBe(DataRequestStatus::DONE)
        ->and(AccessLog::query()->where('action', 'EXPORT')->where('owner_id', $this->owner->id)->exists())->toBeTrue();
});

it('anonymises an owner but keeps pets and invoices linked', function () {
    $admin = staff(Role::ADMIN);
    $this->actingAs($admin);
    $billing = app(Invoices::class);
    $invoice = $billing->draftForOwner($this->owner);
    $billing->addManual($invoice, 'Grooming', '1', 35000);
    $billing->finalise($invoice->refresh(), $admin);

    app(OwnerAnonymiser::class)($this->owner);
    $owner = $this->owner->refresh();

    expect($owner->full_name)->toStartWith('Anonymised owner')->and($owner->mobile)->toBeNull()->and($owner->email)->toBeNull()
        ->and($owner->address)->toBeNull()->and($owner->notes)->toBeNull()->and($owner->anonymised_at)->not->toBeNull()
        ->and(Pet::query()->where('owner_id', $owner->id)->count())->toBe(1)
        ->and(Invoice::query()->where('owner_id', $owner->id)->count())->toBe(1);
});

it('lets only admins handle data requests', function () {
    $this->actingAs(staff(Role::VET))->get(route('admin.data-requests'))->assertForbidden();
    $this->actingAs(staff(Role::FRONT_DESK))->get(route('admin.data-requests'))->assertForbidden();

    $this->actingAs(staff(Role::ADMIN));
    Livewire::test('pages::admin.data-requests')
        ->call('pick', $this->owner->id)->set('type', 'ANONYMISE')->call('create')->assertHasNoErrors();
    $request = DataRequest::query()->sole();
    Livewire::test('pages::admin.data-requests')->call('confirmAnonymise', $request->id)->call('anonymise');

    expect($this->owner->refresh()->anonymised_at)->not->toBeNull()->and($request->refresh()->status)->toBe(DataRequestStatus::DONE);
});

it('proves a backup can be opened with the backup test command', function () {
    config(['backup.backup.password' => 'test-archive-password']);
    Storage::fake('backups');
    $path = Storage::disk('backups')->path('Clinic/2026-12-18-01-30-00.zip');
    @mkdir(dirname($path), 0775, true);
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('db-dumps/mysql-vetrecords.sql', str_repeat("CREATE TABLE `t` (id int);\n", 12));
    $zip->addFromString('storage/app/private/attachments/a.enc', 'x');
    $zip->setEncryptionName('db-dumps/mysql-vetrecords.sql', ZipArchive::EM_AES_256, 'test-archive-password');
    $zip->setEncryptionName('storage/app/private/attachments/a.enc', ZipArchive::EM_AES_256, 'test-archive-password');
    $zip->close();

    $this->artisan('backup:restore-test')->assertSuccessful();
    expect(file_get_contents(storage_path('logs/restore-tests.log')))->toContain('OK')->toContain('2026-12-18-01-30-00.zip');
});

it('fails the backup test clearly when there is no archive', function () {
    Storage::fake('backups');
    $this->artisan('backup:restore-test')->assertFailed();
});

it('keeps every non-public route behind sign-in', function () {
    $public = ['/', 'login', 'forgot-password', 'reset-password/{token}', 'two-factor-challenge', 'book', 'r/{token}', 'up', 'files/{attachment}/content',
        'livewire-*', 'livewire/*', 'storage/{path}', 'reset-password', 'flux/*', 'book/sent', 'announcements/{announcement}/image', 'portal/login', 'portal/verify', 'confirm-password', 'email/verify/{id}/{hash}', 'user/confirmed-password-status'];
    $open = collect(Route::getRoutes()->getRoutes())->filter(function ($route) use ($public) {
        $uri = $route->uri();
        if (collect($public)->contains(fn ($p) => $uri === $p || Str::is($p, $uri))) {
            return false;
        }

        return ! collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'auth') || $m === 'staff' || $m === 'portal'));
    })->map(fn ($r) => $r->methods()[0].' '.$r->uri())->values()->all();

    expect($open)->toBe([]);
});
