<?php

namespace App\Enums\Tickets;

enum ClosureKind: string
{
    case CustomerConfirmed = 'customer_confirmed';
    case InPerson = 'in_person';
    case AdminManual = 'admin_manual';
}
