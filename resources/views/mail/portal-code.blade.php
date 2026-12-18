{{ __('portal.mail_body', ['code' => $code, 'minutes' => \App\Services\Portal\PortalAuth::TTL_MINUTES]) }}

{{ $clinicName }}
