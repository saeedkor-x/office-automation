<?php

declare(strict_types=1);

namespace Tests\Feature\Tickets;

use App\Models\Ticket;
use App\Models\TicketCorrectionRequest;
use App\Models\TicketCorrectionValue;
use App\Models\TicketEvent;
use App\Models\TicketFile;
use App\Services\Tickets\TrackingCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\ApiTestCase;

class TicketWorkflowTest extends ApiTestCase
{
    public function test_delivery_configuration_atomic_creation_collision_and_replay(): void
    {
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $options = "/api/admin/services/$service->id/delivery-options";
        $url = "/api/services/$service->id/submissions";
        $payload = ['form_version_id' => $service->currentFormVersion->id, 'answers' => ['full_name' => 'Test'], 'delivery_method' => 'online'];
        $this->actingAs($admin)->putJson($options, ['methods' => []])->assertOk();
        $this->actingAs($owner)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('delivery_method');
        $this->putJson($options, ['methods' => ['online']])->assertForbidden();
        $this->actingAs($admin)->putJson($options, ['methods' => ['online']])->assertOk();
        $this->getJson("/api/services/$service->id/form")->assertOk()->assertJsonPath('delivery_methods.0', 'online');
        $this->actingAs($owner)->postJson($url, array_replace($payload, ['delivery_method' => 'in_person']))->assertUnprocessable();
        $header = ['Idempotency-Key' => 'example'];
        $first = $this->postJson($url, $payload, $header)->assertCreated()->json('ticket');
        $this->postJson($url, $payload, $header)->assertCreated()->assertJsonPath('ticket.id', $first['id']);
        $changed = array_replace($payload, ['answers' => ['full_name' => 'Changed']]);
        $this->postJson($url, $changed, $header)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->postJson($url, $payload)->assertConflict()->assertJsonPath('ticket.id', $first['id']);
        $this->assertDatabaseCount('service_submissions', 1);
        $this->assertDatabaseCount('ticket_events', 1);
        $this->postJson('/api/me/tickets/'.$first['id'].'/cancel')->assertOk();
        $codes = $this->mock(TrackingCode::class);
        $codes->shouldReceive('generate')->twice()->andReturn($first['tracking_code'], 'REPLACEMENT');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('ticket.tracking_code', 'REPLACEMENT');
        $this->assertDatabaseCount('tickets', 2);
    }

    public function test_messages_results_old_links_privacy_and_payment_obligations(): void
    {
        Storage::fake('local');
        $owner = $this->createUser(['password' => 'password123']);
        $admin = $this->createAdmin();
        $other = $this->createUser();
        $service = $this->createServiceWithForm();
        $this->actingAs($owner)->postJson("/api/services/$service->id/submissions", ['form_version_id' => $service->currentFormVersion->id, 'answers' => ['full_name' => 'Owner'], 'delivery_method' => 'online'])->assertCreated();
        $ticket = Ticket::sole();
        $me = "/api/me/tickets/$ticket->id";
        $manage = "/api/admin/tickets/$ticket->id";
        $this->actingAs($other)->getJson($me)->assertNotFound();
        $this->actingAs($owner)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertForbidden();
        $this->postJson($me.'/messages', ['body' => 'unprompted'])->assertUnprocessable();
        $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        $this->postJson($manage.'/transitions', ['action' => 'mark_ready'])->assertConflict();
        $this->postJson($manage.'/events', ['kind' => 'note', 'reason' => 'private note'])->assertCreated();
        $parent = $this->postJson($manage.'/messages', ['body' => 'Please reply'])->assertCreated()->json('data.id');
        $this->actingAs($owner)->getJson($me)->assertOk()->assertJsonPath('data.unread_count', 1)->assertDontSee('private note');
        $this->getJson($me.'/history')->assertOk()->assertDontSee('private note');
        $this->patchJson($me.'/messages/read', ['ids' => [$parent]])->assertOk()->assertJsonPath('data.marked_read', 1);
        $this->patchJson($me.'/messages/read', ['ids' => [$parent]])->assertOk()->assertJsonPath('data.marked_read', 0);
        $this->postJson($me.'/messages', ['reply_to_id' => $parent, 'body' => 'Response'])->assertCreated();
        $this->postJson($me.'/messages', ['reply_to_id' => $parent, 'body' => 'Again'])->assertConflict();
        $this->actingAs($admin)->post($manage.'/results', ['images' => [$this->fakePng()]])->assertCreated();
        $file = TicketFile::sole();
        $link = $me.'/files/'.$file->id;
        $this->actingAs($owner)->get($link)->assertOk();
        $this->actingAs($other)->getJson($link)->assertNotFound();
        $this->actingAs($admin)->postJson($manage.'/results', ['body' => 'New result'])->assertCreated();
        $this->actingAs($owner)->getJson($link)->assertNotFound();
        $this->getJson($me.'/results')->assertJsonCount(1, 'data')->assertJsonPath('data.0.version_number', 2)->assertDontSee('path');
        $this->postJson($me.'/confirm-delivery', ['expected_version' => 1])->assertConflict()->assertJsonPath('current_version', 2);
        $this->postJson($me.'/confirm-delivery', ['expected_version' => 2])->assertOk()->assertJsonPath('data.closure_kind', 'customer_confirmed');
        $this->deleteJson('/api/profile', ['current_password' => 'password123'])->assertConflict()->assertJsonPath('code', 'UNPAID_TICKETS_EXIST')->assertJsonPath('count', 1);
        $this->getJson($me)->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/tickets/unpaid-customers')->assertOk()->assertJsonPath('data.0.count', 1);
        $this->deleteJson('/api/admin/users/'.$owner->id)->assertConflict();
        $this->patchJson($manage.'/payment', ['is_paid' => true])->assertOk();
        $this->patchJson($manage.'/payment', ['is_paid' => true])->assertOk();
        $this->assertSame(1, TicketEvent::where('kind', 'payment_updated')->count());
        $this->deleteJson('/api/admin/users/'.$owner->id)->assertOk();
        Storage::disk('local')->assertMissing($file->path);
    }

    public function test_corrections_use_the_original_form_and_validate_the_entire_parent_chain(): void
    {
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('name'), $this->fieldDefinition('city')]);
        $version = $service->currentFormVersion;
        $id = $this->actingAs($owner)->postJson("/api/services/$service->id/submissions", ['form_version_id' => $version->id, 'delivery_method' => 'online', 'answers' => ['name' => 'Original', 'city' => 'First']])->assertCreated()->json('ticket.id');
        $manage = "/api/admin/tickets/$id";
        $me = "/api/me/tickets/$id";
        $second = $service->formVersions()->create(['version_number' => 2]);
        $newField = $second->fields()->create($this->fieldDefinition('later') + ['sort_order' => 0]);
        $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        $open = fn ($field) => ['instructions' => 'Please correct', 'items' => [['field_id' => $field, 'reason' => 'Incomplete']]];
        $this->postJson($manage.'/corrections', $open($newField->id))->assertUnprocessable();
        $original = $version->fields->keyBy('key');
        $a = $this->postJson($manage.'/corrections', $open($original['name']->id))->assertCreated()->json('data.id');
        $b = $this->postJson($manage.'/corrections', $open($original['city']->id))->assertCreated()->json('data.id');
        $itemA = TicketCorrectionRequest::findOrFail($a)->items()->sole();
        $itemB = TicketCorrectionRequest::findOrFail($b)->items()->sole();
        $input = ['client_key' => 'a', 'items' => [['item_id' => $itemB->id]], 'answers' => ['name' => 'New']];
        $this->actingAs($owner)->postJson($me."/corrections/$a/rounds", $input)->assertNotFound();
        $input['items'] = [['item_id' => $itemA->id]];
        $round = $this->postJson($me."/corrections/$a/rounds", $input)->assertCreated()->json('data.id');
        $value = TicketCorrectionValue::where('round_id', $round)->sole();
        $this->actingAs($admin)->patchJson($manage."/corrections/$b/rounds/$round/values/$value->id", ['decision' => 'accepted'])->assertNotFound();
        $this->postJson($manage.'/messages', ['body' => 'More information'])->assertCreated();
        $this->assertSame('admin', Ticket::findOrFail($id)->waiting_for);
        $this->patchJson($manage."/corrections/$a/rounds/$round/values/$value->id", ['decision' => 'accepted'])->assertOk();
        $this->assertSame('customer', Ticket::findOrFail($id)->waiting_for);
        $this->travel(25)->hours();
        $this->getJson('/api/admin/tickets?overdue=1')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($owner)->getJson($me.'/corrections')->assertOk()->assertJsonPath('data.0.overdue', true);
        $this->getJson($me)->assertOk()->assertJsonPath('data.original.form_version.id', $version->id)->assertJsonPath('data.approved_corrections.0.value', 'New');
    }

    public function test_monday_quota_reset_uses_ordinary_capacity_before_an_existing_grant(): void
    {
        $previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Tehran', 'service_submissions.weekly_limit' => 1]);
        date_default_timezone_set('Asia/Tehran');
        try {
            $this->travelTo(CarbonImmutable::parse('2027-01-03 23:59:59', 'Asia/Tehran'));
            $owner = $this->createUser();
            $admin = $this->createAdmin();
            $service = $this->createServiceWithForm();
            $nextService = $this->createServiceWithForm();
            $id = $this->actingAs($owner)->postJson("/api/services/$service->id/submissions", ['form_version_id' => $service->currentFormVersion->id, 'delivery_method' => 'online', 'answers' => ['full_name' => 'Original']])->assertCreated()->json('ticket.id');
            $manage = "/api/admin/tickets/$id";
            $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
            $cr = $this->postJson($manage.'/corrections', ['instructions' => 'Correct', 'items' => [['field_id' => $service->currentFormVersion->fields->sole()->id, 'reason' => 'Change']]])->assertCreated()->json('data.id');
            $grant = $this->postJson($manage."/corrections/$cr/grants")->assertCreated()->json('data.id');
            $item = TicketCorrectionRequest::findOrFail($cr)->items()->sole();
            $this->travel(1)->seconds();
            $round = $this->actingAs($owner)->postJson("/api/me/tickets/$id/corrections/$cr/rounds", ['client_key' => 'monday', 'items' => [['item_id' => $item->id]], 'answers' => ['full_name' => 'Corrected'], 'grant_id' => $grant])->assertCreated()->json('data.id');
            $this->assertDatabaseHas('ticket_correction_rounds', ['id' => $round, 'grant_id' => null, 'created_at' => '2027-01-03 20:30:00']);
            $this->postJson("/api/services/$nextService->id/submissions", ['form_version_id' => $nextService->currentFormVersion->id, 'delivery_method' => 'online', 'answers' => ['full_name' => 'Another']])->assertStatus(429);
        } finally {
            $this->travelBack();
            date_default_timezone_set($previousTimezone);
        }
    }

    public function test_correction_round_replay_deadline_grant_and_revision_specific_review(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', config('app.timezone')));
        try {
            config(['service_submissions.weekly_limit' => 2]);
            $owner = $this->createUser();
            $admin = $this->createAdmin();
            $service = $this->createServiceWithForm([], [$this->fieldDefinition('name'), $this->fieldDefinition('city')]);
            $version = $service->currentFormVersion;
            $fields = $version->fields->keyBy('key');
            $id = $this->actingAs($owner)->postJson("/api/services/$service->id/submissions", ['form_version_id' => $version->id, 'delivery_method' => 'online', 'answers' => ['name' => 'First', 'city' => 'City']])->assertCreated()->json('ticket.id');
            $manage = "/api/admin/tickets/$id";
            $me = "/api/me/tickets/$id";
            $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
            $request = $this->postJson($manage.'/corrections', ['instructions' => 'Update fields', 'items' => [['field_id' => $fields['name']->id, 'reason' => 'Spelling'], ['field_id' => $fields['city']->id, 'reason' => 'Address']]])->assertCreated()->json('data.id');
            $this->postJson($manage.'/results', ['body' => 'Early'])->assertConflict();
            $items = TicketCorrectionRequest::findOrFail($request)->items->keyBy('field_id');
            $name = $items[$fields['name']->id]->id;
            $city = $items[$fields['city']->id]->id;
            $roundUrl = $me."/corrections/$request/rounds";
            $adminUrl = $manage."/corrections/$request";
            $data = ['client_key' => 'r1', 'items' => [['item_id' => $name], ['item_id' => $city]], 'answers' => ['name' => 'Correct', 'city' => 'Different']];
            $round = $this->actingAs($owner)->postJson($roundUrl, $data)->assertCreated()->json('data.id');
            $this->postJson($roundUrl, $data)->assertCreated()->assertJsonPath('data.id', $round);
            $changed = $data;
            $changed['answers']['name'] = 'Other';
            $this->postJson($roundUrl, $changed)->assertConflict();
            $values = TicketCorrectionValue::where('round_id', $round)->get()->keyBy('item_id');
            $review = $adminUrl."/rounds/$round/values/";
            $this->actingAs($admin)->patchJson($review.$values[$name]->id, ['decision' => 'accepted'])->assertOk();
            $this->patchJson($review.$values[$name]->id, ['decision' => 'accepted'])->assertConflict();
            $this->patchJson($review.$values[$city]->id, ['decision' => 'rejected', 'feedback' => 'Please retry'])->assertOk();
            $grant = $this->postJson($adminUrl.'/grants')->assertCreated()->json('data.id');
            $this->travel(25)->hours();
            $next = ['client_key' => 'r2', 'items' => [['item_id' => $city, 'expected_value_id' => $values[$city]->id]], 'answers' => ['city' => 'Final']];
            $this->actingAs($owner)->postJson($roundUrl, $next + ['grant_id' => $grant])->assertConflict()->assertJsonPath('code', 'CORRECTION_ENDED_OR_OVERDUE');
            $this->postJson($roundUrl, $data)->assertCreated();
            $this->actingAs($admin)->patchJson($adminUrl.'/deadline', ['due_at' => now()->addDay()->toIso8601String()])->assertOk();
            $this->actingAs($owner)->postJson($roundUrl, $next)->assertStatus(429);
            $r2 = $this->postJson($roundUrl, $next + ['grant_id' => $grant])->assertCreated()->json('data.id');
            $value = TicketCorrectionValue::where('round_id', $r2)->sole();
            $this->actingAs($admin)->patchJson($adminUrl."/rounds/$r2/values/$value->id", ['decision' => 'accepted'])->assertOk();
            $this->assertNotNull(TicketCorrectionRequest::find($request)->ended_at);
            $this->getJson($manage)->assertOk()->assertJsonCount(2, 'data.approved_corrections')->assertJsonPath('data.original.fields.0.value', 'First');
            $this->postJson($manage.'/results', ['body' => 'Final result'])->assertCreated();
            $this->assertDatabaseHas('ticket_correction_rounds', ['id' => $r2, 'grant_id' => $grant]);
        } finally {
            $this->travelBack();
        }
    }
}
