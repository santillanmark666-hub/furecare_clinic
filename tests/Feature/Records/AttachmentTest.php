<?php

use App\Enums\AccessAction;
use App\Enums\AttachmentType;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\Attachment;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\Pets\PetTimeline;
use App\Services\Records\Attachments;
use App\Services\Visits\VisitRecorder;
use App\Support\CurrentClinic;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('private');
    seedClinic();
    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    $this->makePdf = function (string $name = 'cbc.pdf'): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, $this->pdf);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    };
});

it('stores uploads encrypted and serves them only through a signed link with a policy check', function () {
    $this->actingAs(staff(Role::VET));
    $attachment = app(Attachments::class)->upload(($this->makePdf)(), $this->owner, $this->pet, AttachmentType::LAB_REPORT, 'CBC report');

    expect($attachment)->encrypted->toBeTrue()->mime_type->toBe('application/pdf')->sha256->toBe(hash('sha256', $this->pdf))
        ->and(Storage::disk('private')->get($attachment->path))->not->toContain('%PDF');

    $this->get(route('attachments.file', $attachment))->assertForbidden();

    $response = $this->get(app(Attachments::class)->fileUrl($attachment));
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->streamedContent())->toBe($this->pdf)
        ->and(AccessLog::query()->where('action', AccessAction::VIEW)->where('entity_id', $attachment->id)->exists())->toBeTrue();

    $this->get(app(Attachments::class)->fileUrl($attachment, download: true))->assertHeader('Content-Disposition', 'attachment; filename="cbc.pdf"');
});

it('expires signed links after 5 minutes', function () {
    $this->actingAs(staff(Role::VET));
    $attachment = app(Attachments::class)->upload(($this->makePdf)(), $this->owner, $this->pet, AttachmentType::LAB_REPORT, 'CBC');
    $url = app(Attachments::class)->fileUrl($attachment);

    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();
});

it('checks the real file type, not the extension', function () {
    $this->actingAs(staff(Role::VET));
    $path = tempnam(sys_get_temp_dir(), 'fake');
    file_put_contents($path, "MZ\x90\x00 this is not a pdf");

    expect(fn () => app(Attachments::class)->upload(new UploadedFile($path, 'report.pdf', 'application/pdf', null, true),
        $this->owner, $this->pet, AttachmentType::LAB_REPORT, 'Fake'))->toThrow(InvalidArgumentException::class);
    expect(Attachment::query()->count())->toBe(0);
});

it('follows the front desk setting for files', function () {
    $this->actingAs(staff(Role::VET));
    $attachment = app(Attachments::class)->upload(($this->makePdf)(), $this->owner, $this->pet, AttachmentType::LAB_REPORT, 'CBC');
    $url = app(Attachments::class)->fileUrl($attachment);

    $this->actingAs(staff(Role::FRONT_DESK))->get($url)->assertOk();

    app(CurrentClinic::class)->settings()->forceFill(['front_desk_can_view_attachments' => false])->save();
    app(CurrentClinic::class)->forget();
    $this->get($url)->assertForbidden();
    $this->get(route('attachments.show', $attachment))->assertForbidden();
});

it('uploads from the owner page and shows the file in the timeline', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('openUpload')
        ->set('upload', UploadedFile::fake()->createWithContent('outside-lab.pdf', $this->pdf))
        ->set('uploadTitle', 'Outside lab CBC')
        ->call('saveUpload')
        ->assertHasNoErrors()
        ->assertSee('Outside lab CBC');

    expect(Attachment::query()->sole())->pet_id->toBe($this->pet->id)->file_name->toBe('outside-lab.pdf');
});

it('builds the timeline newest first and filters by type', function () {
    $vet = staff(Role::VET);
    $this->actingAs($vet);
    $old = app(VisitRecorder::class)->start($this->pet, $vet, 'Old visit');
    $old->forceFill(['started_at' => now()->subYear()])->save();
    app(VisitRecorder::class)->start($this->pet, $vet, 'New visit');
    app(Attachments::class)->upload(($this->makePdf)(), $this->owner, $this->pet, AttachmentType::XRAY, 'Chest x-ray', now()->subMonth());

    $all = app(PetTimeline::class)->for($this->pet, $vet);
    expect($all->pluck('title')->all())->toBe(['New visit', 'Chest x-ray', 'Old visit'])
        ->and(app(PetTimeline::class)->for($this->pet, $vet, 'file')->pluck('title')->all())->toBe(['Chest x-ray']);
});

it('lists a lab report upload under lab results and other files under files', function () {
    $vet = staff(Role::VET);
    $this->actingAs($vet);
    app(Attachments::class)->upload(($this->makePdf)(), $this->owner, $this->pet, AttachmentType::LAB_REPORT, 'CBC outside lab');
    app(Attachments::class)->upload(($this->makePdf)(), $this->owner, $this->pet, AttachmentType::XRAY, 'Chest x-ray');

    $timeline = app(PetTimeline::class);
    expect($timeline->for($this->pet, $vet, 'lab')->pluck('title')->all())->toBe(['CBC outside lab'])
        ->and($timeline->for($this->pet, $vet, 'file')->pluck('title')->all())->toBe(['Chest x-ray'])
        ->and($timeline->for($this->pet, $vet, 'lab')->first()['href'])->toContain('/files/');
});

it('hides typed-in lab panels when they are switched off', function () {
    config(['vet.lab_panels' => false]);
    $vet = staff(Role::VET);
    $this->actingAs($vet);
    $visit = app(VisitRecorder::class)->start($this->pet, $vet, 'Vomiting');

    Livewire::test('pages::visits.show', ['visit' => $visit])->assertDontSee(__('records.labs.title'))->call('newLab')->assertNotFound();
    $this->actingAs(staff(Role::ADMIN));
    Livewire::test('pages::admin.lab-templates')->assertNotFound();
});
