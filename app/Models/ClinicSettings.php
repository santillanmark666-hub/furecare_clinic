<?php

namespace App\Models;

use App\Enums\SmsProviderName;
use App\Models\Concerns\RecordsAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table clinic_settings (SPEC section 5).
 *
 * @property string $id
 */
class ClinicSettings extends Model
{
    use HasUlids, RecordsAuthor;

    protected $table = 'clinic_settings';

    /** @var list<string> */
    protected $guarded = ['id', 'created_by', 'updated_by'];

    /** @var list<string> */
    protected $hidden = ['sms_api_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'vat_registered' => 'boolean',
            'vat_rate' => 'decimal:2',
            'bir_invoicing_enabled' => 'boolean',
            'session_timeout_minutes' => 'integer',
            'discount_approval_threshold' => 'integer',
            'front_desk_can_view_attachments' => 'boolean',
            'sms_provider' => SmsProviderName::class,
            'sms_api_key' => 'encrypted',
            'care_reminder_offsets_days' => 'array',
            'appointment_reminder_offsets_days' => 'array',
            'missed_dose_follow_up_days' => 'array',
            'monthly_sms_budget' => 'integer',
            'sms_templates' => 'array',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Defaults from SPEC section 3 and 5, used when a branch is created.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'vat_registered' => false,
            'vat_rate' => 12,
            'bir_invoicing_enabled' => false,
            'session_timeout_minutes' => (int) config('vet.auth.default_session_timeout_minutes', 1440),
            'discount_approval_threshold' => 50000,
            'front_desk_can_view_attachments' => true,
            'sms_provider' => 'SEMAPHORE',
            'care_reminder_offsets_days' => [7, 1, 0],
            'appointment_reminder_offsets_days' => [1, 0],
            'reminder_send_time' => '07:00',
            'quiet_hours_start' => '20:00',
            'quiet_hours_end' => '08:00',
            'missed_dose_follow_up_days' => [3, 14],
            'receipt_footer' => 'This is an acknowledgement receipt, not a BIR official receipt.',
            'privacy_notice_text' => __('vet.privacy.default_notice'),
        ];
    }
}
