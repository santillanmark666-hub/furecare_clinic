<?php

namespace App\Services\Portal;

use App\Enums\AccessAction;
use App\Mail\PortalCodeMail;
use App\Models\ClinicSettings;
use App\Models\Owner;
use App\Services\AccessLogger;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsProvider;
use App\Support\CurrentClinic;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Passwordless sign-in for owners (SPEC 6.10): a 6-digit code sent to the mobile or email the clinic
 * has on file, valid 10 minutes, five tries. Only owners that front desk enabled can sign in, and the
 * answer is the same whether or not the number or email is known (no guessing who is a client).
 */
final class PortalAuth
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly SmsProvider $sms, private readonly AccessLogger $accessLog, private readonly CurrentClinic $clinic) {}

    /** Sends a code if the identifier belongs to an owner with portal access; returns it (for the demo banner only) or null. */
    public function requestCode(string $identifier): ?string
    {
        $owner = $this->find($identifier);
        if (! $owner) {
            return null;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($this->key($identifier), ['owner' => $owner->id, 'hash' => $this->hash($code), 'attempts' => 0], now()->addMinutes(self::TTL_MINUTES));

        $settings = $this->clinic->settingsOrNull();
        $clinic = $settings instanceof ClinicSettings ? $settings->clinic_name : (string) config('app.name');
        if (str_contains($identifier, '@')) {
            Mail::to($owner->email)->send(new PortalCodeMail($code, $clinic));
        } elseif ($owner->mobile) {
            $this->sms->send(new SmsMessage($owner->mobile, "Your {$clinic} code is {$code}. It expires in ".self::TTL_MINUTES.' minutes.'));
        }

        return $code;
    }

    public function verify(string $identifier, string $code): ?Owner
    {
        $key = $this->key($identifier);
        $entry = Cache::get($key);
        if (! is_array($entry)) {
            return null;
        }
        if ($entry['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);

            return null;
        }
        if (! hash_equals($entry['hash'], $this->hash(trim($code)))) {
            $entry['attempts']++;
            Cache::put($key, $entry, now()->addMinutes(self::TTL_MINUTES));

            return null;
        }
        Cache::forget($key);
        $owner = Owner::query()->find($entry['owner']);
        if (! $owner || $owner->portal_enabled_at === null || $owner->anonymised_at !== null) {
            return null;
        }
        $owner->forceFill(['portal_last_login_at' => now()])->save();
        $this->accessLog->log(AccessAction::LOGIN, $owner, ownerId: $owner->id, details: ['portal' => true]);

        return $owner;
    }

    private function find(string $identifier): ?Owner
    {
        $identifier = trim($identifier);
        $query = Owner::query()->whereNotNull('portal_enabled_at')->whereNull('anonymised_at');
        if (str_contains($identifier, '@')) {
            return $query->where('email', mb_strtolower($identifier))->first();
        }
        $mobile = PhoneNumber::normalize($identifier);

        return $mobile ? $query->where('mobile', $mobile)->first() : null;
    }

    private function key(string $identifier): string
    {
        $id = str_contains($identifier, '@') ? mb_strtolower(trim($identifier)) : (PhoneNumber::normalize($identifier) ?? trim($identifier));

        return 'portal.code.'.hash('sha256', $id);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
