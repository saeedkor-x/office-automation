<?php

namespace App\Enums\Tickets;

enum WaitingParty: string
{
    case Admin = 'admin';
    case Customer = 'customer';
}
