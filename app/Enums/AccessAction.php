<?php

namespace App\Enums;

enum AccessAction: string
{
    case VIEW = 'VIEW';
    case CREATE = 'CREATE';
    case UPDATE = 'UPDATE';
    case DELETE = 'DELETE';
    case PRINT = 'PRINT';
    case EXPORT = 'EXPORT';
    case UPLOAD = 'UPLOAD';
    case DOWNLOAD = 'DOWNLOAD';
    case IMPORT = 'IMPORT';
    case LOGIN = 'LOGIN';
    case LOGIN_FAILED = 'LOGIN_FAILED';
    case LOGOUT = 'LOGOUT';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
