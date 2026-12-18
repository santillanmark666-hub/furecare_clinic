<?php

namespace App\Enums;

enum AttachmentType: string
{
    case LAB_REPORT = 'LAB_REPORT';
    case XRAY = 'XRAY';
    case ULTRASOUND = 'ULTRASOUND';
    case PHOTO = 'PHOTO';
    case CONSENT_FORM = 'CONSENT_FORM';
    case OTHER = 'OTHER';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
