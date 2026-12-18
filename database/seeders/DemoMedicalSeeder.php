<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\AttachmentType;
use App\Enums\Species;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\LabPanelTemplate;
use App\Models\Visit;
use App\Models\VisitAddendum;
use App\Models\WeightRecord;
use App\Services\Labs\LabEntry;
use App\Services\Records\Attachments;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;

/**
 * Milestone 3 demo data (fake only, never in production): sample reference ranges,
 * signed visits for past appointments, lab panels, an addendum and PDF lab reports.
 */
class DemoMedicalSeeder extends Seeder
{
    /** Sample ranges for trying the app. The admin page warns to replace them. */
    private const DEMO_RANGES = [
        'DOG' => [
            'CBC' => ['RBC' => [5.5, 8.5], 'Hemoglobin' => [120, 180], 'Hematocrit' => [37, 55], 'MCV' => [60, 77], 'MCHC' => [320, 360],
                'WBC' => [6, 17], 'Neutrophils' => [3, 11.5], 'Lymphocytes' => [1, 4.8], 'Monocytes' => [0.15, 1.35], 'Eosinophils' => [0.1, 1.25], 'Platelets' => [200, 500]],
            'Blood chemistry' => ['Glucose' => [3.9, 7.9], 'BUN' => [2.5, 9.6], 'Creatinine' => [44, 159], 'ALT' => [10, 125], 'ALP' => [23, 212],
                'Total protein' => [52, 82], 'Albumin' => [23, 40], 'Sodium' => [144, 160], 'Potassium' => [3.5, 5.8]],
        ],
        'CAT' => [
            'CBC' => ['RBC' => [5, 10], 'Hemoglobin' => [80, 150], 'Hematocrit' => [24, 45], 'MCV' => [39, 55], 'MCHC' => [300, 360],
                'WBC' => [5.5, 19.5], 'Neutrophils' => [2.5, 12.5], 'Lymphocytes' => [1.5, 7], 'Monocytes' => [0, 0.85], 'Eosinophils' => [0, 1.5], 'Platelets' => [300, 800]],
            'Blood chemistry' => ['Glucose' => [4.1, 8.8], 'BUN' => [5.7, 12.9], 'Creatinine' => [71, 212], 'ALT' => [12, 130], 'ALP' => [14, 111],
                'Total protein' => [57, 89], 'Albumin' => [22, 40], 'Sodium' => [150, 165], 'Potassium' => [3.5, 5.8]],
        ],
    ];

    private const NOTES = [
        ['Vomiting twice since last night, still drinking.', 'Alert, mild abdominal discomfort, well hydrated. T 38.9.', 'Acute gastritis, likely dietary indiscretion.', 'Bland diet 3 days, maropitant, recheck if vomiting continues.', 'Acute gastritis'],
        ['Scratching left ear for a week.', 'Left ear canal erythematous with brown discharge. Right ear normal.', 'Otitis externa, left.', 'Ear cleaning, topical drops 7 days, recheck in 10 days.', 'Otitis externa, left ear'],
        ['Annual check-up, owner reports no problems.', 'Body condition 5/9, heart and lungs normal, teeth mild tartar.', 'Healthy adult.', 'Continue current diet, dental check in 6 months.', 'Healthy, routine examination'],
        ['Limping on right hind leg after playing.', 'Mild pain on palpation of right stifle, no drawer sign, weight bearing.', 'Soft tissue strain, right hind limb.', 'Rest 7 days, meloxicam, recheck if not improving.', 'Soft tissue strain, right hind'],
        ['Skin rash and itching on the belly.', 'Papules and erythema ventral abdomen, fleas seen.', 'Flea allergy dermatitis.', 'Flea treatment for all pets at home, antihistamine, recheck 2 weeks.', 'Flea allergy dermatitis'],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        mt_srand(3);
        $this->fillDemoRanges();

        $appointments = Appointment::query()
            ->with(['pet', 'vet', 'serviceType'])
            ->where('status', AppointmentStatus::DONE)
            ->whereNotNull('pet_id')
            ->orderBy('starts_at')
            ->get();

        $labs = app(LabEntry::class);
        $count = 0;

        foreach ($appointments as $appointment) {
            $pet = $appointment->pet;
            [$s, $o, $a, $p, $dx] = self::NOTES[$count % count(self::NOTES)];
            $weight = round((float) ($pet->latestWeight->weight_kg ?? ($pet->species === Species::CAT ? 4 : 15)) * (1 + mt_rand(-3, 3) / 100), 2);

            $visit = Visit::query()->create([
                'branch_id' => $appointment->branch_id,
                'pet_id' => $pet->id,
                'appointment_id' => $appointment->id,
                'vet_id' => $appointment->vet_id,
                'started_at' => $appointment->starts_at,
                'reason' => $appointment->serviceType->name ?? 'Consultation',
                'weight_kg' => $weight,
                'temperature_c' => 38 + mt_rand(0, 15) / 10,
                'heart_rate' => $pet->species === Species::CAT ? mt_rand(150, 200) : mt_rand(70, 130),
                'respiratory_rate' => mt_rand(18, 32),
                'subjective' => $s,
                'objective' => $o,
                'assessment' => $a,
                'plan' => $p,
                'follow_up_date' => $count % 2 ? $appointment->starts_at->addDays(10)->toDateString() : null,
                'status' => VisitStatus::SIGNED,
                'signed_at' => $appointment->starts_at->addMinutes(40),
                'signed_by_id' => $appointment->vet_id,
            ]);
            $visit->diagnoses()->create(['text' => $dx]);
            if ($appointment->service_type_id) {
                $visit->procedures()->create(['service_type_id' => $appointment->service_type_id, 'quantity' => 1]);
            }
            WeightRecord::query()->create([
                'pet_id' => $pet->id,
                'visit_id' => $visit->id,
                'recorded_at' => $appointment->starts_at,
                'weight_kg' => $weight,
                'recorded_by_id' => $appointment->vet_id,
            ]);

            // Every fourth visit gets a CBC; some values out of range.
            if ($count % 4 === 0 && in_array($pet->species, [Species::DOG, Species::CAT], true)) {
                $template = LabPanelTemplate::query()->where('name', 'CBC')->where('species', $pet->species)->first();
                if ($template) {
                    $labs->create($pet, $template, $appointment->starts_at, $this->sampleCbc($pet->species, $count % 8 === 0), $visit);
                }
            }

            if ($count === 2) {
                VisitAddendum::query()->create([
                    'visit_id' => $visit->id,
                    'author_id' => $appointment->vet_id,
                    'text' => 'Owner called the next day: much better, eating normally.',
                ]);
            }

            if ($count < 3) {
                $this->attachReport($visit);
            }

            $count++;
        }
    }

    private function fillDemoRanges(): void
    {
        foreach (self::DEMO_RANGES as $species => $panels) {
            foreach ($panels as $name => $ranges) {
                $template = LabPanelTemplate::query()->where('name', $name)->where('species', $species)->first();
                if (! $template) {
                    continue;
                }
                $template->forceFill(['analytes' => array_map(function (array $an) use ($ranges) {
                    if (isset($ranges[$an['name']])) {
                        [$an['referenceLow'], $an['referenceHigh']] = $ranges[$an['name']];
                    }

                    return $an;
                }, (array) $template->analytes)])->save();
            }
        }
    }

    /** @return array<string, string> */
    private function sampleCbc(Species $species, bool $abnormal): array
    {
        $values = [];
        foreach (self::DEMO_RANGES[$species->value]['CBC'] as $name => [$low, $high]) {
            $value = $low + ($high - $low) * mt_rand(25, 75) / 100;
            $values[$name] = (string) round($value, $value < 10 ? 2 : 0);
        }
        if ($abnormal) {
            $values['WBC'] = (string) round(self::DEMO_RANGES[$species->value]['CBC']['WBC'][1] * 1.4, 1);
            $values['Neutrophils'] = (string) round(self::DEMO_RANGES[$species->value]['CBC']['Neutrophils'][1] * 1.5, 1);
            $values['Hematocrit'] = (string) round(self::DEMO_RANGES[$species->value]['CBC']['Hematocrit'][0] * 0.85);
        }

        return $values;
    }

    private function attachReport(Visit $visit): void
    {
        $visit->loadMissing(['pet.owner', 'labPanels.results', 'labPanels.template']);
        $html = view('demo.lab-report', ['visit' => $visit])->render();
        $path = tempnam(sys_get_temp_dir(), 'demo').'.pdf';
        Pdf::loadHTML($html)->save($path);

        app(Attachments::class)->upload(
            new UploadedFile($path, 'demo-lab-report.pdf', 'application/pdf', null, true),
            $visit->pet->owner,
            $visit->pet,
            AttachmentType::LAB_REPORT,
            'Outside lab report (demo)',
            $visit->started_at,
            $visit,
        );
        @unlink($path);
    }
}
