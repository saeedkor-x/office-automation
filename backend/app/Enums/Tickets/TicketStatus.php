<?php

namespace App\Enums\Tickets;

enum TicketStatus: string
{
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case AwaitingContact = 'awaiting_contact';
    case Ready = 'ready';
    case Closed = 'closed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
