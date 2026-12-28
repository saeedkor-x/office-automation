<?php

namespace Tests\Feature\Tickets;

use App\Jobs\DeletePrivateFiles;
use App\Models\Ticket;
use App\Models\TicketCorrectionRound;
use App\Models\TicketEvent;
use App\Models\TicketFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\ApiTestCase;

class TicketBoundariesTest extends ApiTestCase
{
    public function test_private_upload_retries_and_failed_creation_leave_only_committed_files(): void
    {
        Storage::fake('local');
        Queue::fake();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('document', ['type' => 'file', 'validation' => ['allowed_mimes' => ['png'], 'max_size_mb' => 1, 'min_files' => 1, 'max_files' => 1]])]);
        $this->actingAs($user);
        $url = "/api/services/$service->id/submissions";
        $key = ['Idempotency-Key' => 'document-1'];
        $payload = fn ($file) => ['delivery_method' => 'online', 'form_version_id' => $service->currentFormVersion->id, 'files' => ['document' => $file]];
        $fail = true;
        TicketEvent::creating(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new \RuntimeException('Synthetic event write failure');
            }
        });
        $this->post($url, $payload($this->fakePng()), $key)->assertStatus(500);
        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $created = $this->post($url, $payload($this->fakePng()), $key)->assertCreated()->json('ticket.id');
        $this->post($url, $payload($this->fakePng()), $key)->assertCreated()->assertJsonPath('ticket.id', $created);
        $this->post($url, $payload($this->fakePng('renamed.png')), $key)->assertConflict();
        $original = $this->fakePng();
        $changed = UploadedFile::fake()->createWithContent('image.png', file_get_contents($original->getPathname()).'changed');
        $this->post($url, $payload($changed), $key)->assertConflict();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('ticket_events', 1);
        Queue::assertNothingPushed();
    }

    public function test_public_message_input_nested_ids_and_inactive_accounts_are_guarded(): void
    {
        Storage::fake('local');
        $ticket = Ticket::factory()->create();
        $owner = $ticket->submission->user;
        $other = Ticket::factory()->create();
        $admin = $this->createAdmin();
        $path = '/api/admin/tickets/'.$ticket->id;
        $me = '/api/me/tickets/'.$ticket->id;
        $this->getJson($me)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->actingAs($owner)->getJson('/api/admin/tickets/99999999')->assertForbidden();
        $this->actingAs($admin)->postJson($path.'/messages', ['body' => '  '])->assertUnprocessable();
        $this->post($path.'/messages', ['images' => [UploadedFile::fake()->createWithContent('fake.png', 'not an image')]], ['Accept' => 'application/json'])->assertUnprocessable();
        $message = $this->postJson($path.'/messages', ['body' => 'Question'])->assertCreated()->json('data.id');
        $foreign = $this->postJson('/api/admin/tickets/'.$other->id.'/messages', ['body' => 'Other'])->assertCreated()->json('data.id');
        $this->actingAs($owner)->postJson($me.'/messages', ['body' => 'Reply', 'reply_to_id' => $foreign])->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->patchJson($me.'/messages/read', ['ids' => [$foreign, $message]])->assertNotFound();
        $this->assertDatabaseHas('ticket_messages', ['id' => $message, 'read_at' => null]);
        $reply = $this->postJson($me.'/messages', ['body' => 'Reply', 'reply_to_id' => $message])->assertCreated()->json('data.id');
        $this->postJson($me.'/messages', ['body' => 'Again', 'reply_to_id' => $reply])->assertNotFound();
        $this->patchJson($me.'/messages/read', ['ids' => [$reply]])->assertOk()->assertJsonPath('data.marked_read', 0);
        $this->postJson('/api/tickets')->assertNotFound();
        $this->postJson('/api/tickets/'.$ticket->id.'/manage')->assertNotFound();
        $owner->is_active = false;
        $owner->save();
        $this->actingAs($owner)->getJson($me)->assertForbidden();
    }

    public function test_queue_visibility_wait_clock_historical_service_and_in_person_handover(): void
    {
        $this->travelTo(now()->startOfDay());
        $owner = $this->createUser(['name' => 'Queue Customer', 'phone' => '09123456789']);
        $admin = $this->createAdmin();
        $other = $this->createUser();
        $this->getJson('/api/me/tickets')->assertUnauthorized();
        $service = $this->createServiceWithForm();
        $options = "/api/admin/services/$service->id/delivery-options";
        $this->actingAs($admin)->putJson($options, ['methods' => ['in_person', 'online']])->assertOk();
        $body = ['form_version_id' => $service->currentFormVersion->id, 'answers' => ['full_name' => 'Owner'], 'delivery_method' => 'in_person'];
        $url = "/api/services/$service->id/submissions";
        $id = $this->actingAs($owner)->postJson($url, $body)->assertCreated()->json('ticket.id');
        $me = "/api/me/tickets/$id";
        $manage = "/api/admin/tickets/$id";
        $this->actingAs($other)->postJson($url, $body)->assertCreated();
        $this->getJson('/api/me/tickets')->assertJsonCount(1, 'data')->assertJsonPath('status_counts.submitted', 1);
        $service->delete();
        $this->actingAs($owner)->getJson($me)->assertOk()->assertJsonPath('data.service_title', $service->title);
        $this->postJson($url, $body)->assertNotFound();
        $initial = Ticket::find($id)->waiting_since;
        $this->travel(2)->hours();
        $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        $ticket = Ticket::findOrFail($id);
        $this->assertEquals($initial, $ticket->waiting_since);
        $started = $ticket->started_at;
        $this->postJson($manage.'/transitions', ['action' => 'await_contact'])->assertOk();
        $waiting = $ticket->fresh()->waiting_since;
        $this->travel(1)->hours();
        $this->postJson($manage.'/events', ['kind' => 'call', 'reason' => 'Contact attempted'])->assertCreated();
        $this->patchJson($manage.'/payment', ['is_paid' => false])->assertOk();
        $this->assertEquals($waiting, $ticket->fresh()->waiting_since);
        $this->getJson('/api/admin/tickets?search='.urlencode('۰۹۱۲۳۴۵۶۷۸۹').'&status=awaiting_contact&sort=oldest_waiting')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)->assertJsonPath('status_counts.awaiting_contact', 1);
        $this->postJson($manage.'/transitions', ['action' => 'resume'])->assertOk();
        $this->postJson($manage.'/transitions', ['action' => 'mark_ready'])->assertOk();
        $this->actingAs($owner)->postJson($me.'/confirm-delivery', ['expected_version' => 1])->assertConflict();
        $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'confirm_in_person'])->assertOk()->assertJsonPath('data.closure_kind', 'in_person');
        $this->postJson($manage.'/transitions', ['action' => 'reopen', 'reason' => 'Inspect'])->assertOk();
        $this->assertEquals($started, $ticket->fresh()->started_at);
        $this->assertNull($ticket->fresh()->closure_kind);
        $this->assertNull($ticket->fresh()->closed_at);
        $this->postJson($manage.'/transitions', ['action' => 'reject', 'reason' => 'Missing information'])->assertOk();
        $this->actingAs($owner)->getJson($me)->assertOk()->assertJsonPath('data.rejection_reason', 'Missing information');
    }

    public function test_failed_storage_write_rolls_back_and_failed_cleanup_can_be_retried(): void
    {
        $real = Storage::fake('local');
        $owner = $this->createUser();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('document', ['type' => 'file', 'validation' => ['allowed_mimes' => ['png'], 'min_files' => 1, 'max_files' => 1, 'max_size_mb' => 1]])]);
        $failed = \Mockery::mock(Filesystem::class);
        $failed->shouldReceive('putFileAs')->once()->andReturn(false);
        $failed->shouldReceive('delete')->twice()->andReturn(true, false);
        Storage::set('local', $failed);
        $this->actingAs($owner)->post("/api/services/$service->id/submissions", ['form_version_id' => $service->currentFormVersion->id, 'delivery_method' => 'online', 'files' => ['document' => $this->fakePng()]], ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('ticket_events', 0);
        $path = 'ticket-files/retry-synthetic';
        $real->put($path, 'test');
        config(['queue.default' => 'database']);
        Queue::fake();
        DeletePrivateFiles::attempt([$path], $owner->id);
        Storage::set('local', $real);
        Queue::assertPushed(DeletePrivateFiles::class, function ($job) use ($path, $real) {
            $job->handle();
            $job->handle();
            $real->assertMissing($path);

            return true;
        });
    }

    public function test_manual_closure_stays_private_and_reopen_checks_the_current_open_case(): void
    {
        $ticket = Ticket::factory()->create();
        $owner = $ticket->submission->user;
        $admin = $this->createAdmin();
        $manage = '/api/admin/tickets/'.$ticket->id;
        $me = '/api/me/tickets/'.$ticket->id;
        $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        $this->postJson($manage.'/results', ['body' => 'Delivered'])->assertCreated();
        $this->postJson($manage.'/close-manually', ['expected_version' => 1])->assertUnprocessable();
        $this->postJson($manage.'/close-manually', ['expected_version' => 1, 'reason' => 'Private verification'])->assertOk()->assertJsonPath('data.closure_kind', 'admin_manual');
        $this->actingAs($owner)->getJson($me)->assertOk()->assertDontSee('Private verification');
        $this->getJson($me.'/history')->assertOk()->assertDontSee('Private verification');
        $this->actingAs($admin)->getJson($manage.'/history')->assertOk()->assertSee('Private verification');
        $submission = $owner->serviceSubmissions()->create(['service_id' => $ticket->submission->service_id, 'form_version_id' => $ticket->submission->form_version_id]);
        $second = Ticket::factory()->create(['submission_id' => $submission->id]);
        $this->postJson($manage.'/transitions', ['action' => 'reopen', 'reason' => 'Inspect'])->assertConflict()->assertJsonPath('ticket.id', $second->id);
        $this->postJson("/api/admin/tickets/$second->id/transitions", ['action' => 'cancel', 'reason' => 'Withdrawn'])->assertOk();
        $this->postJson($manage.'/transitions', ['action' => 'reopen', 'reason' => 'Inspect'])->assertOk();
        $this->assertSame('under_review', $ticket->fresh()->status);
        $this->assertFalse($ticket->fresh()->is_paid);
        $this->assertNull($ticket->fresh()->closure_kind);
    }

    public function test_unpaid_grouping_and_external_reference_conflict_preserve_other_accounts(): void
    {
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $one = $this->createTicketWithAttachment($owner, 'ticket-files/a', 'ticket-files/b');
        $two = $this->createTicketWithAttachment($owner, 'ticket-files/c', 'ticket-files/d');
        $other = $this->createUser();
        $foreign = $this->createTicketWithAttachment($other, 'ticket-files/e', 'ticket-files/f');
        $owner->tickets()->update(['is_paid' => false]);
        $this->actingAs($admin)->getJson('/api/admin/tickets/unpaid-customers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.count', 2)->assertJsonCount(2, 'data.0.tickets');
        $this->postJson("/api/admin/tickets/$one->id/transitions", ['action' => 'cancel', 'reason' => 'Withdrawn'])->assertOk();
        $this->deleteJson('/api/admin/users/'.$owner->id)->assertConflict()->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.id', $two->id);
        $this->patchJson("/api/admin/tickets/$two->id/payment", ['is_paid' => true])->assertOk();
        // Historical sender reference from a different case prevents a hard delete.
        DB::table('ticket_messages')->insert(['ticket_id' => $foreign->id, 'sender_id' => $owner->id, 'body' => 'Historical', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson('/api/admin/users/'.$owner->id)->assertConflict()->assertJsonPath('code', 'ACCOUNT_REFERENCE_EXISTS')->assertJsonMissingPath('tickets');
        $this->assertDatabaseCount('tickets', 3);
        $this->assertDatabaseCount('ticket_files', 6);
    }

    public function test_failed_upload_preserves_grant_and_nested_files_are_scoped(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 1]);
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('document', ['type' => 'file', 'validation' => ['allowed_mimes' => ['png'], 'max_size_mb' => 1, 'min_files' => 1, 'max_files' => 1]])]);
        $version = $service->currentFormVersion;
        $id = $this->actingAs($owner)->post("/api/services/$service->id/submissions", ['form_version_id' => $version->id, 'delivery_method' => 'online', 'files' => ['document' => $this->fakePng()]])->assertCreated()->json('ticket.id');
        $me = "/api/me/tickets/$id";
        $manage = "/api/admin/tickets/$id";
        $this->actingAs($admin)->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        $cr = $this->postJson($manage.'/corrections', ['instructions' => 'Replace file', 'items' => [['field_id' => $version->fields->sole()->id, 'reason' => 'Quality']]])->assertCreated()->json('data.id');
        $grantPath = $manage."/corrections/$cr/grants";
        $revoked = $this->postJson($grantPath)->assertCreated()->json('data.id');
        $this->deleteJson($grantPath.'/'.$revoked)->assertOk();
        $grant = $this->postJson($grantPath)->assertCreated()->json('data.id');
        $item = DB::table('ticket_correction_items')->where('request_id', $cr)->sole();
        $body = ['items' => [['item_id' => $item->id]], 'files' => ['document' => $this->fakePng()], 'client_key' => 'retry'];
        $roundPath = $me."/corrections/$cr/rounds";
        $this->actingAs($owner)->post($roundPath, $body + ['grant_id' => $revoked])->assertConflict();
        $fail = true;
        TicketFile::creating(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new \RuntimeException('Synthetic metadata failure');
            }
        });
        $this->post($roundPath, $body + ['grant_id' => $grant])->assertStatus(500);
        $this->assertSame(0, TicketCorrectionRound::count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->post($roundPath, $body + ['grant_id' => $grant])->assertCreated();
        $file = TicketFile::sole();
        $this->get($me.'/files/'.$file->id)->assertOk();
        $another = Ticket::factory()->create();
        $this->actingAs($another->submission->user)->getJson("/api/me/tickets/$another->id/files/$file->id")->assertNotFound();
        $this->actingAs($admin)->getJson("/api/admin/tickets/$another->id/files/$file->id")->assertNotFound();
        $this->deleteJson($grantPath.'/'.$grant)->assertConflict();
    }
}
