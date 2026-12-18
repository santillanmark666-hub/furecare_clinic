<?php

use App\Models\Announcement;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\ServiceType;
use Database\Seeders\ServiceTypeSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    seedClinic();
    $this->seed(ServiceTypeSeeder::class);
});

it('shows clinic details from the database', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Furcare Veterinary Clinic and Services')
        ->assertSee('Caring for the pets who care for you.')
        ->assertSee('Jr. Borja Extension, Camaman')
        ->assertSee('+63 906 942 8207')
        ->assertSee('furcareveterinaryclinicmain@gmail.com')
        ->assertSee('facebook.com/FurcareVetClinic');
});

it('lists only active services marked for the website, in order', function () {
    $this->get('/')
        ->assertSeeInOrder(['Consultation', 'Deworming', 'Vaccination', 'Surgeries', 'Grooming', 'Confinement', 'X-ray', 'Fluoroscopy', 'Boarding', 'Supplies'])
        ->assertDontSee('Follow-up consultation');

    ServiceType::query()->where('name', 'Fluoroscopy')->update(['active' => false]);

    $this->get('/')->assertDontSee('Fluoroscopy');
});

it('groups opening hours from the database', function () {
    $this->get('/')
        ->assertSee('Monday to Friday')
        ->assertSee('8:00 AM – 6:00 PM')
        ->assertSee('Saturday')
        ->assertSee('8:00 AM – 3:00 PM')
        ->assertSee('Closed (call for emergencies)');

    BranchHour::query()->where('day_of_week', 3)->update(['closed' => true, 'note' => null]);

    $this->get('/')->assertSee('Monday to Tuesday')->assertSee('Thursday to Friday');
});

it('still works before any clinic is set up', function () {
    DB::table('branch_hours')->delete();
    DB::table('clinic_settings')->delete();
    DB::table('branches')->delete();

    $this->get('/')->assertOk()->assertSee('Please call us for our opening hours.');
});

it('lists every branch with its phone number', function () {
    Branch::query()->create(['name' => 'Tagoloan', 'address' => 'Door #2, Buenvenido Building, Zone 11, Poblacion, Tagoloan', 'phone' => '+639754167314', 'active' => true]);
    Branch::query()->create(['name' => 'Canitoan', 'address' => 'Mauricia N. Roa St., Canitoan', 'phone' => '+639102008559', 'active' => true]);

    $this->get('/')->assertSee('Our branches')->assertSee('Buenvenido Building')->assertSee('+63 975 416 7314')->assertSee('Mauricia N. Roa St., Canitoan')->assertSee('+63 910 200 8559');
});

it('shows announcements that are published and inside their dates', function () {
    $make = fn (array $a) => Announcement::query()->create($a + ['kind' => 'CLOSURE', 'published' => true]);
    $make(['title' => 'We are closed tomorrow', 'body' => 'Year End Thanksgiving. Resume on December 19.', 'show_until' => today()->addDay()]);
    $make(['title' => 'Old news', 'show_until' => today()->subDay()]);
    $make(['title' => 'Coming soon notice', 'show_from' => today()->addDays(3)]);
    $make(['title' => 'Draft notice', 'published' => false]);

    $this->get('/')->assertSee('We are closed tomorrow')->assertSee('Year End Thanksgiving')
        ->assertDontSee('Old news')->assertDontSee('Coming soon notice')->assertDontSee('Draft notice');
});
