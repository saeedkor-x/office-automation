<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

trait ChecksDistinctGrantUse
{
    /** Run the same HTTP contract sequentially or behind the InnoDB lock barrier. */
    private function checkDistinctGrant(User $owner, User $admin, Service $service, Closure $submitPair): void
    {
        config(['service_submissions.weekly_limit' => 1]);
        $version = $service->currentFormVersion;
        $id = $this->actingAs($owner)->postJson("/api/services/$service->id/submissions", ['form_version_id' => $version->id, 'delivery_method' => 'online', 'answers' => ['name' => 'Owner', 'city' => 'First']])->assertCreated()->json('ticket.id');
        $manage = "/api/admin/tickets/$id";
        $this->actingAs($admin)->postJson("$manage/transitions", ['action' => 'start_review'])->assertOk();
        $fields = $version->fields->keyBy('id');
        $request = $this->postJson("$manage/corrections", ['instructions' => 'Update', 'items' => $fields->map(fn ($f) => ['field_id' => $f->id, 'reason' => 'Update'])->values()->all()])->assertCreated()->json('data.id');
        $grant = $this->postJson("$manage/corrections/$request/grants")->assertCreated()->json('data.id');
        $items = $this->getJson("$manage/corrections")->assertOk()->json('data.0.items');
        $this->assertCount(2, $items);
        $url = "/api/me/tickets/$id/corrections/$request/rounds";
        $commands = [];
        foreach ($items as $item) {
            $this->assertSame('needs_correction', $item['state']);
            $key = $fields[$item['field_id']]->key;
            $commands[] = ['actor' => $owner->id, 'uri' => $url, 'method' => 'POST', 'body' => [
                'client_key' => "round-$key", 'grant_id' => $grant, 'items' => [['item_id' => $item['id']]], 'answers' => [$key => 'Corrected'],
            ]];
        }
        $outcomes = $submitPair($owner, ...$commands);
        $winner = $outcomes[0]['status'] === 201 ? 0 : 1;
        $loser = 1 - $winner;
        $this->assertSame(201, $outcomes[$winner]['status']);
        $this->assertSame(409, $outcomes[$loser]['status']);
        $this->assertSame('GRANT_UNAVAILABLE', $outcomes[$loser]['code']);
        $rounds = DB::table('ticket_correction_rounds')->where('request_id', $request);
        $round = (clone $rounds)->sole();
        $this->assertEquals($grant, $round->grant_id);
        $this->assertSame($commands[$winner]['body']['client_key'], $round->client_key);
        $this->actingAs($owner)->postJson($url, $commands[$winner]['body'])->assertCreated()->assertJsonPath('data.id', $round->id);
        $this->assertSame(1, $rounds->count());
        $this->assertSame(0, (clone $rounds)->whereNull('grant_id')->count());
        $this->assertSame(1, $owner->serviceSubmissions()->count());
        $value = DB::table('ticket_correction_values')->where('round_id', $round->id)->sole();
        $this->assertEquals($items[$winner]['id'], $value->item_id);
        $this->assertDatabaseHas('ticket_correction_items', ['id' => $items[$loser]['id'], 'state' => 'needs_correction']);
        $this->assertDatabaseMissing('ticket_correction_values', ['item_id' => $items[$loser]['id']]);
        $event = Ticket::findOrFail($id)->events()->where('kind', 'round_submitted')->sole();
        $this->assertEquals($round->id,$event->details['round_id']);
    }
}
