<?php

namespace App\Auth;

use App\Enums\Role;

/**
 * The role matrix from SPEC section 4, as one table of abilities.
 *
 * Every ability is registered as a Gate in AuthServiceProvider, and the model
 * Policies call allows() for their checks, so this file is the single source of
 * truth. Rules that depend on a record (own pets, a visit not yet signed, the
 * front desk attachment setting) live in the Policies.
 *
 * OWNER portal abilities are phase 2 (Milestone 11) and are listed for
 * completeness; the staff app refuses OWNER accounts entirely.
 */
final class Permissions
{
    public const A = Role::ADMIN;

    public const V = Role::VET;

    public const F = Role::FRONT_DESK;

    public const O = Role::OWNER;

    /** @var array<string, list<Role>> */
    public const MATRIX = [
        // Owner profile page and profiles
        'owner-page.view' => [self::A, self::V, self::F],
        'owner-page.view-medical-full' => [self::A, self::V],
        'owner-page.recent-access' => [self::A],
        'owners.view' => [self::A, self::V, self::F],
        'owners.edit' => [self::A, self::V, self::F],
        'pets.view' => [self::A, self::V, self::F],
        'pets.edit' => [self::A, self::V, self::F],

        // Visit notes and diagnoses
        'visits.view-notes' => [self::A, self::V],
        'visits.view-reason' => [self::A, self::V, self::F],
        'visits.create' => [self::V],
        'visits.edit' => [self::V],
        'visits.sign' => [self::V],
        'visits.add-addendum' => [self::V],

        // Lab results
        'labs.view' => [self::A, self::V, self::F],
        'labs.create' => [self::V],
        'labs.edit' => [self::V],

        // Attachments (front desk also depends on a clinic setting)
        'attachments.view' => [self::A, self::V, self::F],
        'attachments.upload' => [self::A, self::V, self::F],
        'attachments.archive' => [self::A],

        // Vaccinations and next dose
        'care.view' => [self::A, self::V, self::F],
        'care.create' => [self::V],
        'care.edit' => [self::V],
        'care.set-next-dose' => [self::V, self::F],

        // Reminders board
        'reminders.view' => [self::A, self::V, self::F],
        'reminders.manage' => [self::A],
        'reminders.mark-response' => [self::A, self::F],

        // Prescriptions
        'prescriptions.view' => [self::A, self::V, self::F],
        'prescriptions.create' => [self::V],
        'prescriptions.dispense' => [self::F],

        // Appointments (vets manage their own schedule: checked in the policy)
        'appointments.view' => [self::A, self::V, self::F],
        'appointments.manage-all' => [self::A, self::F],
        'appointments.manage-own' => [self::V],
        'appointments.confirm-online' => [self::A, self::F],
        'appointments.override-overlap' => [self::A, self::F], // front desk may double-book after asking the vet (U.39)

        // Inventory
        'inventory.view' => [self::A, self::V, self::F],
        'inventory.manage' => [self::A],
        'inventory.dispense' => [self::F],
        'controlled-log.view' => [self::A],
        'controlled-log.export' => [self::A],

        // Billing and payments
        'billing.view' => [self::A, self::V, self::F],
        'billing.create-invoice' => [self::A, self::F],
        'billing.take-payment' => [self::A, self::F],
        'billing.void' => [self::A],
        'billing.refund' => [self::A],
        'billing.request-discount' => [self::F],
        'billing.approve-discount' => [self::A],

        // Data import, staff, settings, access log, data requests
        'import.run' => [self::A],
        'import.rollback' => [self::A],
        'staff.manage' => [self::A],
        'settings.manage' => [self::A],
        'announcements.manage' => [self::A, self::F],
        'access-log.view' => [self::A],
        'access-log.export' => [self::A],
        'data-requests.manage' => [self::A],

        // Reports (phase 2)
        'reports.all' => [self::A],
        'reports.own-workload' => [self::V],
        'reports.daily-list' => [self::F],

        // Staff app itself
        'app.use' => [self::A, self::V, self::F],
    ];

    public static function allows(Role $role, string $ability): bool
    {
        return in_array($role, self::MATRIX[$ability] ?? [], true);
    }

    /** @return list<string> */
    public static function abilities(): array
    {
        return array_keys(self::MATRIX);
    }
}
