<?php

namespace App\Enums;

enum OperationStatus: string
{
    case Valid = 'valid';
    case Cancelled = 'cancelled';
}
