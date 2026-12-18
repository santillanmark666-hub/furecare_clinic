<?php

namespace App\Livewire\Forms;

use App\Enums\Sex;
use App\Enums\Species;
use App\Models\Pet;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Form;

/** Pet details, shared by registration and the pet form on the owner page. */
class PetForm extends Form
{
    public ?string $petId = null;

    public string $name = '';

    public string $species = 'DOG';

    public string $species_other = '';

    public string $breed = '';

    public string $sex = 'UNKNOWN';

    public bool $neutered = false;

    public string $date_of_birth = '';

    public bool $date_of_birth_estimated = false;

    public string $colour_markings = '';

    public string $microchip_number = '';

    public string $alerts = '';

    public string $allergies = '';

    /** @var TemporaryUploadedFile|null */
    public $photo = null;

    public function fillFrom(Pet $pet): void
    {
        $this->petId = $pet->id;
        $this->name = $pet->name;
        $this->species = $pet->species->value;
        $this->species_other = (string) $pet->species_other;
        $this->breed = (string) $pet->breed;
        $this->sex = $pet->sex->value;
        $this->neutered = $pet->neutered;
        $this->date_of_birth = $pet->date_of_birth?->toDateString() ?? '';
        $this->date_of_birth_estimated = $pet->date_of_birth_estimated;
        $this->colour_markings = (string) $pet->colour_markings;
        $this->microchip_number = (string) $pet->microchip_number;
        $this->alerts = (string) $pet->alerts;
        $this->allergies = (string) $pet->allergies;
        $this->photo = null;
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'species' => ['required', Rule::enum(Species::class)],
            'species_other' => ['nullable', 'required_if:species,OTHER', 'string', 'max:100'],
            'breed' => ['nullable', 'string', 'max:100'],
            'sex' => ['required', Rule::enum(Sex::class)],
            'neutered' => ['boolean'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today', 'after:1980-01-01'],
            'date_of_birth_estimated' => ['boolean'],
            'colour_markings' => ['nullable', 'string', 'max:255'],
            'microchip_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9-]+$/',
                Rule::unique('pets', 'microchip_number')->ignore($this->petId)],
            'alerts' => ['nullable', 'string', 'max:2000'],
            'allergies' => ['nullable', 'string', 'max:2000'],
            // The real type is checked again from the file's contents when it is stored.
            'photo' => ['nullable', 'file', 'max:25600', 'mimes:jpg,jpeg,png,heic,heif'],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return ['microchip_number.unique' => __('owners.pet.microchip_taken')];
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        return [
            'name' => mb_strtolower(__('owners.pet.name')),
            'species_other' => mb_strtolower(__('owners.pet.species_other')),
            'date_of_birth' => mb_strtolower(__('owners.pet.date_of_birth')),
            'microchip_number' => mb_strtolower(__('owners.pet.microchip')),
            'photo' => mb_strtolower(__('owners.pet.photo')),
        ];
    }

    /**
     * Validated values ready to save (the photo is stored separately).
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $this->validate();

        $blankToNull = fn (string $v): ?string => trim($v) === '' ? null : trim($v);

        return [
            'name' => trim($this->name),
            'species' => Species::from($this->species),
            'species_other' => $this->species === 'OTHER' ? $blankToNull($this->species_other) : null,
            'breed' => $blankToNull($this->breed),
            'sex' => Sex::from($this->sex),
            'neutered' => $this->neutered,
            'date_of_birth' => $blankToNull($this->date_of_birth),
            'date_of_birth_estimated' => $this->date_of_birth !== '' && $this->date_of_birth_estimated,
            'colour_markings' => $blankToNull($this->colour_markings),
            'microchip_number' => $blankToNull(mb_strtoupper($this->microchip_number)),
            'alerts' => $blankToNull($this->alerts),
            'allergies' => $blankToNull($this->allergies),
        ];
    }
}
