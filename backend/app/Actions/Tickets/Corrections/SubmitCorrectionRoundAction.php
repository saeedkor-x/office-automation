<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Corrections;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\TicketCorrectionRound;
use App\Models\TicketCorrectionValue;
use App\Models\User;
use App\Services\Tickets\PrivateFiles;
use App\Services\Tickets\RequestFingerprint;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\WaitingRules;
use App\Services\Tickets\WeeklyQuota;
use App\Support\ServiceSubmissionValidator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SubmitCorrectionRoundAction
{
    public function execute(Ticket $ticket, User $actor, int $id, array $data, array &$paths): TicketCorrectionRound
    {
        $request = $ticket->corrections()->lockForUpdate()->findOrFail($id);
        $items = collect($data['items'])->keyBy('item_id')->sortKeys();
        $fingerprint = RequestFingerprint::make([
            $items->map(fn ($i) => isset($i['expected_value_id']) ? (int) $i['expected_value_id'] : null)->all(),
            $data['answers'] ?? [],
            RequestFingerprint::fileGroups($data['files'] ?? []),
            (int) ($data['grant_id'] ?? 0),
        ]);
        $existing = $request->rounds()->where('client_key', $data['client_key'])->first();
        if ($existing) {
            $event = $ticket->events()->where('kind', 'round_submitted')->where('details->round_id', $existing->id)->first();
            if (($event?->details['fingerprint'] ?? null) !== $fingerprint) {
                throw new TicketConflict('IDEMPOTENCY_CONFLICT');
            }

            return $existing;
        }
        if ($request->ended_at || $request->due_at->lte(now('UTC'))) {
            throw new TicketConflict('CORRECTION_ENDED_OR_OVERDUE');
        }
        $selected = $request->items()->with('field')->withMax('values', 'id')->whereKey($items->keys()->all())->orderBy('id')->lockForUpdate()->get();
        abort_unless($selected->count() === $items->count(), 404);
        foreach ($selected as $item) {
            abort_unless($item->field->form_version_id === $ticket->submission->form_version_id, 404);
            if ($item->state !== 'needs_correction' || (int) $item->values_max_id !== (int) ($items[$item->id]['expected_value_id'] ?? 0)) {
                throw new TicketConflict('STALE_CORRECTION_ITEM');
            }
            // A correction must supply a value even if the original field was optional.
            $item->field->is_required = true;
        }
        $validator = Validator::make([], []);
        $answers = $data['answers'] ?? [];
        $uploads = app(ServiceSubmissionValidator::class)->validate($selected->pluck('field'), $answers, [], $data['files'] ?? [], $validator);
        if ($validator->errors()->isNotEmpty()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
        $grant = null;
        if (isset($data['grant_id'])) {
            $grant = $request->grants()->lockForUpdate()->findOrFail($data['grant_id']);
            if ($grant->revoked_at || $grant->round()->exists()) {
                throw new TicketConflict('GRANT_UNAVAILABLE');
            }
        }
        $quota = app(WeeklyQuota::class);
        if ($quota->available($actor->id)) {
            $grant = null;
        } elseif (! $grant) {
            $quota->exhausted();
        }
        $round = new TicketCorrectionRound;
        $round->forceFill(['grant_id' => $grant?->id, 'client_key' => $data['client_key'], 'created_at' => now('UTC')]);
        $request->rounds()->save($round);
        foreach ($selected as $item) {
            $key = $item->field->key;
            $value = new TicketCorrectionValue;
            $value->forceFill(['item_id' => $item->id, 'value' => app(ServiceSubmissionValidator::class)->normalizeAnswerValue($item->field, $answers[$key] ?? null)]);
            $round->values()->save($value);
            app(PrivateFiles::class)->attach($value, $uploads[$key] ?? [], $paths);
            $item->state = 'pending_review';
            $item->save();
        }
        TicketHistory::record($ticket, $actor, EventKind::RoundSubmitted, ['round_id' => $round->id, 'fingerprint' => $fingerprint]);
        WaitingRules::update($ticket, 'admin');

        return $round;
    }
}
