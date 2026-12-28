<?php

namespace App\Enums\Tickets;

enum Decision: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
