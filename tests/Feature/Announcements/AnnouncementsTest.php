<?php

use App\Enums\Role;
use App\Models\Announcement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    Storage::fake('local');
});

it('lets admin and front desk manage announcements but not vets', function () {
    $this->actingAs(staff(Role::ADMIN))->get(route('admin.announcements'))->assertOk();
    $this->actingAs(staff(Role::FRONT_DESK))->get(route('admin.announcements'))->assertOk();
    $this->actingAs(staff(Role::VET))->get(route('admin.announcements'))->assertForbidden();
});

it('creates an announcement with a picture and shows it to the public', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::admin.announcements')
        ->call('create')->set('kind', 'CLOSURE')->set('title', 'We are closed tomorrow')->set('body', 'Resume on December 19, 2026.')
        ->set('showUntil', today()->addDay()->toDateString())->set('imageAlt', 'Closed tomorrow poster')
        ->set('image', UploadedFile::fake()->image('poster.png', 600, 600))
        ->call('save')->assertHasNoErrors();

    $a = Announcement::query()->firstOrFail();
    expect($a->image_path)->not->toBeNull()->and($a->kind)->toBe('CLOSURE');
    Storage::disk('local')->assertExists($a->image_path);

    auth()->logout();
    $this->get('/')->assertSee('We are closed tomorrow')->assertSee(route('announcements.image', $a), false);
    $this->get(route('announcements.image', $a))->assertOk();
});

it('does not serve the picture of a hidden or ended announcement', function () {
    Storage::disk('local')->put('announcements/x.png', 'img');
    $a = Announcement::query()->create(['kind' => 'INFO', 'title' => 'Hidden', 'image_path' => 'announcements/x.png', 'image_mime' => 'image/png', 'published' => false]);
    $this->get(route('announcements.image', $a))->assertNotFound();

    $a->forceFill(['published' => true, 'show_until' => today()->subDay()])->save();
    $this->get(route('announcements.image', $a))->assertNotFound();
});

it('rejects non-image uploads and backwards dates', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::admin.announcements')->call('create')->set('title', 'x')
        ->set('image', UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf'))->call('save')->assertHasErrors('image');
    Livewire::test('pages::admin.announcements')->call('create')->set('title', 'x')->set('showFrom', '2026-12-20')->set('showUntil', '2026-12-10')->call('save')->assertHasErrors('showUntil');
});

it('can unpublish and remove an announcement', function () {
    $this->actingAs(staff(Role::ADMIN));
    $a = Announcement::query()->create(['kind' => 'INFO', 'title' => 'Notice', 'published' => true]);

    Livewire::test('pages::admin.announcements')->call('togglePublished', $a->id)->call('remove', $a->id);
    expect(Announcement::query()->count())->toBe(0);
});

it('keeps staff signed in for 24 hours by default', function () {
    expect(config('vet.auth.default_session_timeout_minutes'))->toBe(1440)->and(config('session.lifetime'))->toBeGreaterThanOrEqual(1440);
});

it('shows the branded login page with branch contacts', function () {
    $this->get(route('login'))->assertOk()->assertSee('Welcome back')->assertSeeText('FUR CARE')->assertSee('Our branches')->assertSee('images/logo.png', false)->assertSee('You stay signed in for 24 hours');
});
