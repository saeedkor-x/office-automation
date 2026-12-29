<?php

namespace Tests\Feature\Tickets;

use App\Jobs\CleanDeletedAccountFiles;
use App\Models\Ticket;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ChecksDistinctGrantUse;
use Tests\Feature\ApiTestCase;

class TicketReviewFixesTest extends ApiTestCase
{
    use ChecksDistinctGrantUse;

    public function test_one_grant_cannot_cover_two_eligible_items(): void
    {
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('name'), $this->fieldDefinition('city')]);
        $this->checkDistinctGrant($this->createUser(), $this->createAdmin(), $service, function ($owner, ...$commands) {
            $responses = [];
            foreach ($commands as $cmd) {
                $response = $this->actingAs($owner)->postJson($cmd['uri'], $cmd['body']);
                $responses[] = ['status' => $response->getStatusCode(), 'code' => $response->json('code')];
            }

            return $responses;
        });
    }

    public function test_cleanup_record_failure_rolls_back_and_referenced_files_survive(): void
    {
        $disk = Storage::fake('local');
        $admin = $this->createAdmin();
        $owner = $this->createUser();
        $other = $this->createUser();
        $t = $this->createTicketWithAttachment($owner, 'ticket-files/shared', 'ticket-files/owner');
        $foreign = $this->createTicketWithAttachment($other, 'ticket-files/other-result', 'ticket-files/other-message');
        $field = $foreign->submission->formVersion->fields->firstOrFail();
        $foreign->submission->files()->create(['field_id' => $field->id, 'disk' => 'local', 'path' => 'ticket-files/shared', 'original_name' => 'shared.png', 'size_bytes' => 4]);
        foreach (['shared', 'owner', 'other-result', 'other-message'] as $name) {
            $disk->put("ticket-files/$name", 'test');
        }
        $block = true;
        Event::listen(JobQueueing::class, function ($event) use (&$block) {
            if ($block && $event->job instanceof CleanDeletedAccountFiles) {
                throw new \RuntimeException('synthetic queue failure');
            }
        });
        $this->actingAs($admin)->deleteJson("/api/admin/users/$owner->id")->assertStatus(503);
        $this->assertDatabaseHas('tickets', ['id' => $t->id]);
        $this->assertDatabaseCount('jobs', 0);
        $disk->assertExists('ticket-files/owner');
        $block = false;
        $this->deleteJson("/api/admin/users/$owner->id")->assertOk();
        $disk->assertMissing('ticket-files/owner');
        $disk->assertExists(['ticket-files/shared', 'ticket-files/other-result', 'ticket-files/other-message']);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function documentService()
    {
        return $this->createServiceWithForm([], [
            $this->fieldDefinition('name', ['validation' => ['max_length' => 8]]),
            $this->fieldDefinition('document', ['type' => 'file', 'validation' => ['min_files' => 1, 'max_files' => 1, 'max_size_mb' => 1, 'allowed_mimes' => ['png']]]),
        ]);
    }

    public function test_archived_case_can_be_corrected_using_only_historical_api_identifiers(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->documentService();
        $url = "/api/services/$service->id";
        $v1 = $this->getJson("$url/form")->assertOk()->json();
        $submitted = $this->actingAs($owner)->post("$url/submissions", ['form_version_id' => $v1['form_version_id'], 'delivery_method' => 'online', 'answers' => ['name' => 'Original'], 'files' => ['document' => [$this->fakePng('original.png')]]])->assertCreated();
        $submitted->assertJsonMissingPath('fields.0.field_id');
        $id = $submitted->json('ticket.id');
        $manage = "/api/admin/tickets/$id";
        $me = "/api/me/tickets/$id";
        $old = collect($v1['fields'])->firstWhere('key', 'name');
        $this->actingAs($admin)->putJson("/api/admin/services/$service->id/fields/".$old['id'], $this->fieldDefinition('name', ['label' => 'Changed', 'validation' => ['max_length' => 30]]))->assertOk();
        $new = collect($this->getJson("$url/form")->assertOk()->json('fields'))->firstWhere('key', 'name');
        $this->deleteJson("/api/admin/services/$service->id")->assertSuccessful();
        $this->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        $fields = collect($this->getJson($manage)->assertOk()->json('data.original.fields'))->keyBy('key');
        $this->assertSame(8, $fields['name']['validation']['max_length']);
        $this->assertNotSame($new['id'], $fields['name']['field_id']);
        $this->assertSame(['png'], $fields['document']['validation']['allowed_mimes']);
        $bad = ['instructions' => 'Fix', 'items' => [['field_id' => $new['id'], 'reason' => 'Update']]];
        $this->postJson("$manage/corrections", $bad)->assertUnprocessable();
        $items = $fields->map(fn ($f) => ['field_id' => $f['field_id'], 'reason' => 'Update'])->values()->all();
        $cr = $this->postJson("$manage/corrections", ['instructions' => 'Fix', 'items' => $items])->assertCreated()->json('data.id');
        $this->actingAs($owner);
        $original = $this->getJson($me)->assertOk()->json('data.original.fields');
        $listed = $this->getJson("$me/corrections")->assertOk()->json('data.0.items');
        $requested = collect($listed)->keyBy('field_id');
        $round = ['client_key' => 'rev', 'items' => [], 'answers' => [], 'files' => []];
        foreach ($original as $field) {
            $round['items'][] = ['item_id' => $requested[$field['field_id']]['id']];
            if ($field['type'] === 'file') {
                $round['files'][$field['key']] = [$this->fakePng('replacement.png')];
            } else {
                $round['answers'][$field['key']] = 'Too long for v1';
            }
        }
        $this->post("$me/corrections/$cr/rounds", $round, ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('answers.name');
        $round['answers']['name'] = 'Fixed';
        $r = $this->post("$me/corrections/$cr/rounds", $round)->assertCreated()->json('data.id');
        $values = $this->actingAs($admin)->getJson("$manage/corrections")->assertOk()->json('data.0.rounds.0.values');
        foreach ($values as $v) {
            $this->patchJson("$manage/corrections/$cr/rounds/$r/values/".$v['id'], ['decision' => 'accepted'])->assertOk();
        }
        $detail = $this->actingAs($owner)->getJson($me)->assertOk();
        $this->assertSame($original, $detail->json('data.original.fields'));
        $approved = collect($detail->json('data.approved_corrections'))->keyBy('field_id');
        $this->assertSame('Fixed', $approved[$fields['name']['field_id']]['value']);
        $this->assertSame('replacement.png', $approved[$fields['document']['field_id']]['files'][0]['original_name']);
    }

    public function test_malformed_upload_root_never_consumes_the_only_slot(): void
    {
        config(['service_submissions.weekly_limit' => 1]);
        Storage::fake('local');
        $service = $this->documentService();
        $owner = $this->createUser();
        $this->actingAs($owner);
        $url = "/api/services/$service->id/submissions";
        $body = ['form_version_id' => $service->currentFormVersion->id, 'delivery_method' => 'online', 'answers' => ['name' => 'Owner']];
        foreach ([[], ['Idempotency-Key' => 'example']] as $headers) {
            $this->post($url, $body + ['files' => $this->fakePng()], $headers + ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files');
            foreach (['service_submissions', 'tickets', 'ticket_events'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
        foreach ([1, 2] as $i) {
            $id = $this->post($url, $body + ['files' => ['document' => [$this->fakePng()]]], ['Idempotency-Key' => 'example'])->assertCreated()->json('ticket.id');
            if ($i === 1) {
                $first = $id;
            } else {
                $this->assertSame($first, $id);
            }
        }
        foreach (['service_submissions', 'tickets', 'ticket_events'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_queue_links_keep_validated_filters_zeroes_and_owner_scope(): void
    {
        $this->freezeTime();
        $owner = $this->createUser(['name' => 'Match']);
        $other = $this->createUser(['name' => 'Match']);
        $admin = $this->createAdmin();
        $make = function ($user, $paid = false) {
            $t = Ticket::factory()->create(['is_paid' => $paid]);
            $t->submission->update(['user_id' => $user->id]);

            return $t->id;
        };
        $ids = [$make($owner), $make($owner), $make($owner), $make($other)];
        $make($owner, true);
        $make($this->createUser(['name' => 'Different']));
        foreach ([[$owner, 'me', array_reverse(array_slice($ids, 0, 3))], [$admin, 'admin', array_reverse($ids)]] as [$actor,$prefix,$expected]) {
            $this->actingAs($actor);
            $page = $this->getJson("/api/$prefix/tickets?search=Match&status=submitted&delivery_method=online&waiting_for=admin&sort=oldest_waiting&is_paid=0&overdue=0&per_page=2&secret=discard")->assertOk();
            $next = $page->json('links.next');
            parse_str(parse_url($next, PHP_URL_QUERY), $query);
            $this->assertSame('0', $query['overdue'] ?? null);
            $this->assertSame('0', $query['is_paid'] ?? null);
            $this->assertArrayNotHasKey('secret', $query);
            $second = $this->getJson($next)->assertOk()->assertJsonPath('meta.per_page', 2)->assertJsonPath('status_counts.submitted', count($expected));
            $this->assertSame($expected, array_merge(array_column($page->json('data'), 'id'), array_column($second->json('data'), 'id')));
            $this->getJson($second->json('links.prev'))->assertOk()->assertJsonPath('data', $page->json('data'));
        }
        $url = $this->getJson('/api/admin/tickets/unpaid-customers?per_page=1&secret=discard')->assertOk()->json('next_page_url');
        $this->assertStringNotContainsString('secret', $url);
        $second = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('per_page', 1);
        $this->getJson($second->json('prev_page_url'))->assertOk()->assertJsonPath('data.0.id', $owner->id);
    }

    public function test_both_online_close_losers_receive_only_the_committed_summary(): void
    {
        $admin = $this->createAdmin();
        foreach ([true, false] as $manualFirst) {
            $t = Ticket::factory()->create(['status' => 'under_review']);
            $owner = $t->submission->user;
            $manage = "/api/admin/tickets/$t->id";
            $me = "/api/me/tickets/$t->id";
            $this->actingAs($admin)->postJson("$manage/results", ['body' => 'Final'])->assertCreated();
            $manual = fn () => $this->actingAs($admin)->postJson("$manage/close-manually", ['expected_version' => 1, 'reason' => 'Private detail']);
            $confirm = fn () => $this->actingAs($owner)->postJson("$me/confirm-delivery", ['expected_version' => 1]);
            ($manualFirst ? $manual : $confirm)()->assertOk();
            $lost = ($manualFirst ? $confirm : $manual)()->assertConflict()->assertJsonPath('code', 'INVALID_TRANSITION')
                ->assertJsonPath('status', 'closed')->assertJsonPath('closure_kind', $manualFirst ? 'admin_manual' : 'customer_confirmed')->assertJsonPath('current_version',1)->assertDontSee('Private detail');
            $this->assertEqualsCanonicalizing(['code', 'message', 'status', 'closure_kind', 'current_version'],array_keys($lost->json()));
            $this->assertSame(1,$t->events()->where('to_status','closed')->count());
        }
    }
}
