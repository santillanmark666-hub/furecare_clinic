<?php

namespace App\Livewire\Forms;

use App\Enums\ReminderChannelPreference;
use App\Models\Owner;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

/** Owner details, shared by registration and the edit form on the owner page. */
class OwnerForm extends Form
{
    public string $full_name = '';

    public string $mobile = '';

    public string $email = '';

    public string $address = '';

    public string $preferred_channel = 'SMS';

    public string $secondary_contact_name = '';

    public string $secondary_contact_mobile = '';

    public string $notes = '';

    public function fillFrom(Owner $owner): void
    {
        $this->full_name = $owner->full_name;
        $this->mobile = PhoneNumber::display($owner->mobile);
        $this->email = (string) $owner->email;
        $this->address = (string) $owner->address;
        $this->preferred_channel = $owner->preferred_channel->value;
        $this->secondary_contact_name = (string) $owner->secondary_contact_name;
        $this->secondary_contact_mobile = PhoneNumber::display($owner->secondary_contact_mobile);
        $this->notes = (string) $owner->notes;
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        $mobile = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && trim($value) !== '' && ! PhoneNumber::isValid($value)) {
                $fail(__('owners.validation.mobile'));
            }
        };

        return [
            'full_name' => ['required', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:30', $mobile, 'required_without:email',
                Rule::requiredIf(fn () => in_array($this->preferred_channel, ['SMS', 'BOTH'], true) && trim($this->email) === '')],
            'email' => ['nullable', 'email', 'max:255', 'required_without:mobile',
                Rule::requiredIf(fn () => $this->preferred_channel === 'EMAIL')],
            'address' => ['nullable', 'string', 'max:255'],
            'preferred_channel' => ['required', Rule::enum(ReminderChannelPreference::class)],
            'secondary_contact_name' => ['nullable', 'string', 'max:255'],
            'secondary_contact_mobile' => ['nullable', 'string', 'max:30', $mobile],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'mobile.required_without' => __('owners.validation.contact_needed'),
            'email.required_without' => __('owners.validation.contact_needed'),
            'email.required' => __('owners.validation.email_channel'),
            'mobile.required' => __('owners.validation.mobile_channel'),
        ];
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        return collect(array_keys($this->rules()))
            ->mapWithKeys(fn (string $f) => [$f => mb_strtolower(__('owners.fields.'.$f))])
            ->all();
    }

    /**
     * Validated values ready to save.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $this->validate();

        $blankToNull = fn (string $v): ?string => trim($v) === '' ? null : trim($v);

        return [
            'full_name' => trim($this->full_name),
            'mobile' => PhoneNumber::normalize($this->mobile),
            'email' => $blankToNull(mb_strtolower($this->email)),
            'address' => $blankToNull($this->address),
            'preferred_channel' => ReminderChannelPreference::from($this->preferred_channel),
            'secondary_contact_name' => $blankToNull($this->secondary_contact_name),
            'secondary_contact_mobile' => PhoneNumber::normalize($this->secondary_contact_mobile),
            'notes' => $blankToNull($this->notes),
        ];
    }
}
