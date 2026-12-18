<?php

use App\Auth\Permissions;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
| SPEC section 4, written out independently of App\Auth\Permissions so that a
| change to the matrix that does not match the spec fails here.
| A = ADMIN, V = VET, F = FRONT_DESK. OWNER (phase 2 portal) gets nothing in the staff app.
*/
$expected = [
    'owner-page.view' => 'AVF',
    'owner-page.view-medical-full' => 'AV',
    'owner-page.recent-access' => 'A',
    'owners.view' => 'AVF',
    'owners.edit' => 'AVF',
    'pets.view' => 'AVF',
    'pets.edit' => 'AVF',
    'visits.view-notes' => 'AV',
    'visits.view-reason' => 'AVF',
    'visits.create' => 'V',
    'visits.edit' => 'V',
    'visits.sign' => 'V',
    'visits.add-addendum' => 'V',
    'labs.view' => 'AVF',
    'labs.create' => 'V',
    'labs.edit' => 'V',
    'attachments.view' => 'AVF',
    'attachments.upload' => 'AVF',
    'attachments.archive' => 'A',
    'care.view' => 'AVF',
    'care.create' => 'V',
    'care.edit' => 'V',
    'care.set-next-dose' => 'VF',
    'reminders.view' => 'AVF',
    'reminders.manage' => 'A',
    'reminders.mark-response' => 'AF',
    'prescriptions.view' => 'AVF',
    'prescriptions.create' => 'V',
    'prescriptions.dispense' => 'F',
    'appointments.view' => 'AVF',
    'appointments.manage-all' => 'AF',
    'appointments.manage-own' => 'V',
    'appointments.confirm-online' => 'AF',
    'appointments.override-overlap' => 'AF',
    'inventory.view' => 'AVF',
    'inventory.manage' => 'A',
    'inventory.dispense' => 'F',
    'controlled-log.view' => 'A',
    'controlled-log.export' => 'A',
    'billing.view' => 'AVF',
    'billing.create-invoice' => 'AF',
    'billing.take-payment' => 'AF',
    'billing.void' => 'A',
    'billing.refund' => 'A',
    'billing.request-discount' => 'F',
    'billing.approve-discount' => 'A',
    'import.run' => 'A',
    'import.rollback' => 'A',
    'staff.manage' => 'A',
    'settings.manage' => 'A',
    'announcements.manage' => 'AF',
    'access-log.view' => 'A',
    'access-log.export' => 'A',
    'data-requests.manage' => 'A',
    'reports.all' => 'A',
    'reports.own-workload' => 'V',
    'reports.daily-list' => 'F',
    'app.use' => 'AVF',
];

$letters = ['A' => Role::ADMIN, 'V' => Role::VET, 'F' => Role::FRONT_DESK];

it('covers exactly the abilities in the spec', function () use ($expected) {
    expect(Permissions::abilities())->toEqualCanonicalizing(array_keys($expected));
});

$cases = [];
foreach ($expected as $ability => $allowed) {
    foreach ([Role::ADMIN, Role::VET, Role::FRONT_DESK, Role::OWNER] as $role) {
        $letter = array_search($role, $letters, true);
        $cases["{$ability} / {$role->value}"] = [$ability, $role, $letter !== false && str_contains($allowed, $letter)];
    }
}

it('grants each role exactly what the matrix allows', function (string $ability, Role $role, bool $allowed) {
    $user = User::factory()->role($role)->make();

    expect(Gate::forUser($user)->allows($ability))->toBe($allowed);
})->with($cases);

it('denies everything to a deactivated account, whatever its role', function () {
    $admin = User::factory()->admin()->inactive()->make();

    foreach (Permissions::abilities() as $ability) {
        expect(Gate::forUser($admin)->allows($ability))->toBeFalse();
    }
});
