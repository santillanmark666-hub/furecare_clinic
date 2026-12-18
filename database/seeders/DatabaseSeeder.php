<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Development seed data. Everything here is FAKE (SPEC 7.2): never real names,
 * numbers or addresses. Refuses to run in production.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeders contain fake demo data and must not run in production.');
        }

        $this->call([
            ClinicSeeder::class,
            StaffSeeder::class,
            ServiceTypeSeeder::class,
            LabTemplateSeeder::class,
            VaccineProductSeeder::class,
            DemoOwnerSeeder::class,
            DemoAppointmentSeeder::class,
            DemoMedicalSeeder::class,
            DemoCareSeeder::class,
            DemoInventorySeeder::class,
            DemoBillingSeeder::class,
            DemoPortalSeeder::class,
            DemoBranchSeeder::class,
            DemoAnnouncementSeeder::class,
        ]);
    }
}
