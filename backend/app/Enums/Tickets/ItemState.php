<?php

namespace App\Enums\Tickets;

enum ItemState: string
{
    case NeedsCorrection = 'needs_correction';
    case PendingReview = 'pending_review';
    case Accepted = 'accepted';
}
