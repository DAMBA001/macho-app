<?php

namespace App\Enums;

enum AccessDenialReason: string
{
    case UnknownUser = 'unknown_user';
    case BadCredentials = 'bad_credentials';
    case Expired = 'expired';
    case Paused = 'paused';
    case Blocked = 'blocked';
    case NoPackage = 'no_package';
    case WrongRouter = 'wrong_router';
    case DeviceLimit = 'device_limit';
    case DataExhausted = 'data_exhausted';
    case MacMismatch = 'mac_mismatch';
    case WorkspaceSuspended = 'workspace_suspended';
}
