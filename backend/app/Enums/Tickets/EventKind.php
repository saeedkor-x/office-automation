<?php

namespace App\Enums\Tickets;

enum EventKind: string
{
    case Created = 'created';
    case StartReview = 'start_review';
    case AwaitContact = 'await_contact';
    case Resume = 'resume';
    case MarkReady = 'mark_ready';
    case Reject = 'reject';
    case Cancel = 'cancel';
    case Reopen = 'reopen';
    case ConfirmOnline = 'confirm_online';
    case ConfirmInPerson = 'confirm_in_person';
    case CloseManually = 'close_manually';
    case Message = 'message';
    case CorrectionRequested = 'correction_requested';
    case DeadlineChanged = 'deadline_changed';
    case RoundSubmitted = 'round_submitted';
    case ValueReviewed = 'value_reviewed';
    case GrantIssued = 'grant_issued';
    case GrantRevoked = 'grant_revoked';
    case ResultPublished = 'result_published';
    case PaymentUpdated = 'payment_updated';
    case Note = 'note';
    case Call = 'call';
    case Visit = 'visit';
}
