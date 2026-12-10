<?php

namespace App\Modules\Identity\Enums;

/** Platform roles. Store-level roles (owner/manager/staff) are separate. */
enum RoleName: string
{
    case Customer = 'customer';
    case Seller = 'seller';
    case Support = 'support';
    case Admin = 'admin';
    case SuperAdmin = 'super_admin';
}
