<?php

namespace App\Enums;

enum Role: string
{
    case Superadmin = 'superadmin';
    case Owner = 'owner';
    case Employee = 'employee';
}
