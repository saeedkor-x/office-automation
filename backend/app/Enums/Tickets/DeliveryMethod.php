<?php

namespace App\Enums\Tickets;

enum DeliveryMethod: string
{
    case Online = 'online';
    case InPerson = 'in_person';
}
