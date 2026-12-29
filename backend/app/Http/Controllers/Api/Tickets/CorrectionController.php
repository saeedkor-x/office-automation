<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tickets;

use App\Actions\Tickets\Corrections\ChangeDeadlineAction;
use App\Actions\Tickets\Corrections\IssueGrantAction;
use App\Actions\Tickets\Corrections\OpenCorrectionAction;
use App\Actions\Tickets\Corrections\ReviewValueAction;
use App\Actions\Tickets\Corrections\RevokeGrantAction;
use App\Actions\Tickets\Corrections\SubmitCorrectionRoundAction;
use App\Enums\Tickets\Decision;
use App\Http\Resources\Tickets\CorrectionResource;
use App\Models\Ticket;
use App\Services\Tickets\TicketMutation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CorrectionController
{
    private const DEADLINE = ['date', 'after:now', 'regex:/(Z|[+-]\d\d:\d\d)$/i'];

    private const ROUND_RELATIONS = [
        'values:id,round_id,item_id,value,decision,review_note,reviewed_at',
        'values.files:id,correction_value_id,original_name,mime_type,size_bytes',
    ];

    public function index(Request $request, Ticket $ticket): mixed
    {
        $filter = $request->validate(['history' => 'sometimes|in:full,summary']);
        $query = $ticket->corrections()->select('id', 'instructions', 'due_at', 'ended_at', 'created_at')->with([
            'items:id,request_id,field_id,reason,state',
            'grants' => fn ($q) => $q->select('id', 'request_id', 'created_at', 'revoked_at')->withExists('round as used'),
        ]);
        if (($filter['history'] ?? 'full') === 'summary') {
            $query->withCount('rounds');
        } else {
            $query->with(['rounds' => fn ($q) => $q->select('id', 'request_id', 'grant_id', 'created_at')->with(self::ROUND_RELATIONS)]);
        }

        return CorrectionResource::collection($query->orderByDesc('id')->paginate(20)->appends($filter));
    }

    public function rounds(Request $request, Ticket $ticket, int $correction): mixed
    {
        $input = $request->validate(['per_page' => 'sometimes|integer|min:1|max:20']);
        $parent = $ticket->corrections()->findOrFail($correction);
        $items = $parent->items()->pluck('id')->flip();

        return $parent->rounds()->select('id', 'request_id', 'grant_id', 'created_at')->with(self::ROUND_RELATIONS)
            ->orderByDesc('id')->paginate($input['per_page'] ?? 10)->appends($input)
            ->through(fn ($round) => CorrectionResource::roundData($round, $items));
    }

    public function open(Request $r, Ticket $ticket, TicketMutation $mutation, OpenCorrectionAction $action): mixed
    {
        $data = $r->validate(['instructions' => 'required|string|max:4000', 'items' => 'required|array|list|min:1|max:100', 'items.*.field_id' => 'required|integer|distinct', 'items.*.reason' => 'required|string|max:2000', 'due_at' => ['sometimes', ...self::DEADLINE]]);
        $request = $mutation->run($ticket, $r->user(), true, fn ($t) => $action->execute($t, $r->user(), $data));

        return response()->json(['data' => ['id' => $request->id]], 201);
    }

    public function submit(Request $r, Ticket $ticket, int $correction, TicketMutation $mutation, SubmitCorrectionRoundAction $action): mixed
    {
        $data = $r->validate(['client_key' => 'required|string|max:64', 'items' => 'required|array|list|min:1|max:100', 'items.*.item_id' => 'required|integer|min:1|distinct', 'items.*.expected_value_id' => 'nullable|integer|min:1',
            'grant_id' => 'nullable|integer|min:1', 'answers' => 'sometimes|array', 'files' => 'sometimes|array']);
        $round = $mutation->run($ticket, $r->user(), false, fn ($t, &$paths) => $action->execute($t, $r->user(), $correction, $data, $paths));

        return response()->json(['data' => ['id' => $round->id]], 201);
    }

    public function review(Request $r, Ticket $ticket, int $correction, int $round, int $value, TicketMutation $mutation, ReviewValueAction $action): array
    {
        $data = $r->validate(['decision' => ['required', Rule::enum(Decision::class)], 'feedback' => 'required_if:decision,rejected|nullable|string|max:2000']);
        $mutation->run($ticket, $r->user(), true, fn ($t) => $action->execute($t, $r->user(), $correction, $round, $value, $data));

        return ['data' => ['id' => $value, 'decision' => $data['decision']]];
    }

    public function deadline(Request $request, Ticket $ticket, int $correction, TicketMutation $mutation, ChangeDeadlineAction $action): array
    {
        $data = $request->validate(['due_at' => ['required', ...self::DEADLINE]]);
        $updated = $mutation->run($ticket, $request->user(), true, fn ($t) => $action->execute($t, $request->user(), $correction, CarbonImmutable::parse($data['due_at'])));

        return ['data' => ['due_at' => $updated->due_at]];
    }

    public function grant(Request $request, Ticket $ticket, int $correction, TicketMutation $mutation, IssueGrantAction $action): mixed
    {
        $grant = $mutation->run($ticket, $request->user(), true, fn ($t) => $action->execute($t, $request->user(), $correction));

        return response()->json(['data' => ['id' => $grant->id]], 201);
    }

    public function revoke(Request $request, Ticket $ticket, int $correction, int $grant, TicketMutation $mutation, RevokeGrantAction $action): array
    {
        $mutation->run($ticket, $request->user(), true, fn ($t) => $action->execute($t, $request->user(), $correction, $grant));

        return ['data' => ['id' => $grant]];
    }
}
