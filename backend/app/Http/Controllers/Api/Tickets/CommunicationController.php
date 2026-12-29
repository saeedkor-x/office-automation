<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tickets;

use App\Actions\Tickets\Messages\SendMessageAction;
use App\Actions\Tickets\Results\PublishTicketResultAction;
use App\Http\Requests\Tickets\TicketContentRequest;
use App\Http\Resources\Tickets\TicketFileResource;
use App\Models\Ticket;
use App\Queries\Tickets\VisibleTicketFiles;
use App\Services\Tickets\TicketMutation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class CommunicationController
{
    public function messages(Request $request, Ticket $ticket): mixed
    {
        return $ticket->messages()->with('files')->orderByDesc('id')->paginate(25)
            ->through(fn ($message) => $message->only('id', 'sender_id', 'reply_to_id', 'body', 'created_at', 'read_at') +
                ['files' => TicketFileResource::collection($message->files)]);
    }

    public function send(TicketContentRequest $request, Ticket $ticket, TicketMutation $mutation, SendMessageAction $action): mixed
    {
        $actor = $request->user();
        $message = $mutation->run($ticket, $actor, $actor->isAdmin(), fn ($t, &$paths) => $action->execute($t, $actor, $request->validated(), $paths));

        return response()->json(['data' => ['id' => $message->id]], 201);
    }

    public function read(Request $request, Ticket $ticket, TicketMutation $mutation): array
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'required|integer|distinct']);
        $actor = $request->user();
        $count = $mutation->run($ticket, $actor, $actor->isAdmin(), function (Ticket $locked) use ($data, $actor) {
            $messages = $locked->messages()->whereIn('id', $data['ids']);
            abort_unless((clone $messages)->count() === count($data['ids']), 404);

            return $messages->where('sender_id', '<>', $actor->id)->whereNull('read_at')->update(['read_at' => now('UTC')]);
        });

        return ['data' => ['marked_read' => $count]];
    }

    public function results(Request $request, Ticket $ticket): mixed
    {
        $input = $request->validate(['per_page' => 'sometimes|integer|min:1|max:50']);
        $query = $ticket->results()->select('id', 'version_number', 'created_at', 'body')->with('files:id,result_id,original_name,mime_type,size_bytes')->orderByDesc('version_number');
        $present = fn ($result) => $result->only('id', 'version_number', 'created_at', 'body') + ['files' => TicketFileResource::collection($result->files)];
        if (! $request->user()->isAdmin()) {
            $query->limit(1);
        } elseif (isset($input['per_page'])) {
            return $query->paginate($input['per_page'])->appends($input)->through($present);
        }

        return ['data' => $query->get()->map($present)];
    }

    public function publish(TicketContentRequest $request, Ticket $ticket, TicketMutation $mutation, PublishTicketResultAction $action): mixed
    {
        $actor = $request->user();
        $result = $mutation->run($ticket, $actor, true, fn ($t, &$paths) => $action->execute($t, $actor, $request->validated(), $paths));

        return response()->json(['data' => $result->only('id', 'version_number')], 201);
    }

    public function download(Request $request, Ticket $ticket, int $file): mixed
    {
        $file = app(VisibleTicketFiles::class)->find($ticket, $file, $request->user()->isAdmin());
        abort_unless($file->disk === 'local' && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->download($file->path, $file->original_name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
