<?php

declare(strict_types=1);

namespace Tests\MariaDb;

use App\Jobs\CleanDeletedAccountFiles;
use App\Jobs\DeletePrivateFiles;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ServiceSubmissionService;
use App\Services\Tickets\DeliveryOptions;
use App\Services\UserAccountDeleter;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksDistinctGrantUse;

class TicketConcurrencyTest extends MariaDbTestCase
{
    private ?User $owner = null;

    protected function setUp(): void
    {
        parent::setUp();
        $target = DB::selectOne('select database() as db, @@datadir as dir, @@bind_address as addr');
        $this->assertSame(getenv('SERVICES_MARIADB_TEST_DATABASE'), $target->db);
        $this->assertSame('127.0.0.1', $target->addr);
        $this->assertNotEmpty(getenv('TICKETS_TEST_DATADIR'));
        $expected = realpath(getenv('TICKETS_TEST_DATADIR'));
        $this->assertNotFalse($expected);
        $this->assertSame($expected, realpath($target->dir));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->owner && User::find($this->owner->id)) {
                Ticket::whereHas('submission', fn ($q) => $q->where('user_id', $this->owner->id))->update(['is_paid' => true]);
                app(UserAccountDeleter::class)->delete($this->owner);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_delivery_method_is_rechecked_after_an_option_editor_commits(): void
    {
        $owner = $this->owner = $this->createTestUser();
        $service = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name')]);
        $version = $service->currentFormVersion;
        $marker = tempnam(sys_get_temp_dir(), 'option-race-');
        $worker = null;
        DB::beginTransaction();
        try {
            app(DeliveryOptions::class)->replace($service, ['in_person']);
            $worker = $this->startWorker(['task' => 'ticket_http', 'actor' => $owner->id, 'method' => 'POST', 'uri' => "/api/services/$service->id/submissions",
                'body' => ['form_version_id' => $version->id, 'delivery_method' => 'online', 'answers' => ['name' => 'User']]], $marker);
            $this->waitForWorkerLockWait($worker, $marker);
            DB::commit();
            $this->assertSame(0, $worker->wait());
            $this->assertSame(422, $this->decodeWorkerOutput($worker)['status']);
            $this->assertSame(0, $owner->serviceSubmissions()->count());
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            $worker?->stop();
            unlink($marker);
        }
    }

    public function test_physical_cleanup_waits_for_the_outer_commit_and_supports_retry(): void
    {
        $owner = $this->owner = $this->createTestUser();
        $admin = $this->createTestUser(['role' => 'admin']);
        $service = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name')]);
        $ticket = app(ServiceSubmissionService::class)->submit($owner, $service, $service->currentFormVersion, ['name' => 'Example'], [], 'online')->ticket;
        $ticket->is_paid = true;
        $ticket->save();
        $this->actingAs($admin)->post('/api/admin/tickets/'.$ticket->id.'/messages', ['images' => [$this->fakePng()]])->assertCreated();
        $path = $ticket->messages()->sole()->files()->sole()->path;
        $disk = Storage::disk('local');
        DB::beginTransaction();
        try {
            app(UserAccountDeleter::class)->delete($owner);
            $disk->assertExists($path);
            $this->assertDatabaseHas('jobs', ['queue' => 'ticket-file-cleanup']);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseMissing('jobs', ['queue' => 'ticket-file-cleanup']);
        $this->assertNotNull(User::find($owner->id));
        $disk->assertExists($path);
        DB::transaction(function () use ($owner, $disk, $path) {
            app(UserAccountDeleter::class)->delete($owner);
            $disk->assertExists($path);
        });
        $disk->assertMissing($path);
        (new DeletePrivateFiles([$path]))->handle();
        $this->assertNull(User::find($owner->id));
    }

    public function test_encrypted_cleanup_survives_a_missed_post_commit_callback(): void
    {
        $owner = $this->owner = $this->createTestUser();
        $admin = $this->createTestUser(['role' => 'admin']);
        $service = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name')]);
        $ticket = app(ServiceSubmissionService::class)->submit($owner, $service, $service->currentFormVersion, ['name' => 'Example'], [], 'online')->ticket;
        $ticket->is_paid = true;
        $ticket->save();
        $this->actingAs($admin)->post("/api/admin/tickets/$ticket->id/messages", ['images' => [$this->fakePng()]])->assertCreated();
        $path = $ticket->messages()->sole()->files()->sole()->path;
        $disk = Storage::disk('local');
        // Insert an interruption ahead of the optional fast cleanup callback
        // in the same transaction record. Laravel has committed before it runs.
        Event::listen(JobQueued::class, function ($event) {
            if ($event->job instanceof CleanDeletedAccountFiles) {
                DB::afterCommit(fn () => throw new \LogicException('interrupted after commit'));
            }
        });
        config(['queue.default' => 'sync', 'queue.connections.database.connection' => 'unused-other-connection']);
        $connection = DB::connection();
        config(['database.connections.cleanup_observer' => $connection->getConfig()]);
        $observer = DB::connection('cleanup_observer');
        $this->assertSame($connection->getDatabaseName(), $observer->selectOne('SELECT DATABASE() db')->db);
        DB::beginTransaction();
        try {
            app(UserAccountDeleter::class)->delete($owner);
            $record = $connection->table('jobs')->where('queue', 'ticket-file-cleanup')->sole();
            $this->assertFalse($observer->table('jobs')->where('id', $record->id)->exists());
            $payload = json_decode($record->payload, true, flags: JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(basename($path), $record->payload);
            $this->assertInstanceOf(CleanDeletedAccountFiles::class, unserialize(decrypt($payload['data']['command'])));
            DB::commit();
            $this->fail('Expected simulated interruption');
        } catch (\LogicException $e) {
            $this->assertSame('interrupted after commit', $e->getMessage());
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertNull(User::find($owner->id));
        $disk->assertExists($path);
        $this->assertTrue($observer->table('jobs')->where('id', $record->id)->exists());
        // Consume just this isolated SQL queue, without starting a worker.
        $queue = new DatabaseQueue($connection, 'jobs', 'ticket-file-cleanup');
        $queue->setContainer(app());
        $queue->setConnectionName('database');
        $job = $queue->pop();
        $this->assertNotNull($job);
        $job->fire();
        $disk->assertMissing($path);
        $this->assertNull($queue->pop());
        unserialize(decrypt($payload['data']['command']))->handle();
        $disk->assertMissing($path);
    }

    public function test_keyed_registration_replays_after_service_archival_on_mariadb(): void
    {
        $owner = $this->owner = $this->createTestUser();
        $service = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name')]);
        $payload = ['form_version_id' => $service->currentFormVersion->id, 'delivery_method' => 'online', 'answers' => ['name' => 'Original']];
        $headers = ['Idempotency-Key' => 'case-request'];
        $url = "/api/services/$service->id/submissions";
        $id = $this->actingAs($owner)->postJson($url, $payload, $headers)->assertCreated()->json('ticket.id');
        $service->delete();
        $this->postJson($url, $payload, $headers)->assertCreated()->assertJsonPath('ticket.id', $id);
        $payload['answers']['name'] = 'Different';
        $this->postJson($url, $payload, $headers)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->postJson($url, $payload, ['Idempotency-Key' => 'unknown'])->assertNotFound();
        $this->assertSame(1, $owner->serviceSubmissions()->count());
        $this->assertSame(1, Ticket::findOrFail($id)->events()->count());
    }

    use ChecksDistinctGrantUse;

    public function test_concurrent_rounds_for_distinct_items_cannot_share_a_grant(): void
    {
        $owner = $this->owner = $this->createTestUser();
        $admin = $this->createTestUser(['role' => 'admin']);
        $service = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name'), $this->fieldDefinition('city')]);
        $this->checkDistinctGrant($owner, $admin, $service, $this->race(...));
    }

    public static function races(): array
    {
        return array_map(fn ($case) => [$case], ['create', 'last_quota', 'reopen', 'start_cancel', 'double_reply', 'grant', 'publish_confirm', 'manual_confirm', 'delete_payment']);
    }

    #[DataProvider('races')]
    public function test_two_commands_have_a_legal_serial_outcome(string $case): void
    {
        $owner = $this->owner = $this->createTestUser();
        $admin = $this->createTestUser(['role' => 'admin']);
        $service = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name')]);
        $version = $service->currentFormVersion;
        $body = ['form_version_id' => $version->id, 'delivery_method' => 'online', 'answers' => ['name' => 'Test']];
        $create = ['actor' => $owner->id, 'method' => 'POST', 'uri' => "/api/services/$service->id/submissions", 'body' => $body];
        if (in_array($case, ['create', 'last_quota'], true)) {
            config(['service_submissions.weekly_limit' => $case === 'last_quota' ? 1 : 30]);
            $second = $create;
            if ($case === 'last_quota') {
                $another = $this->createTestService([$this->createTestCategory()->id], [$this->fieldDefinition('name')]);
                $second['uri'] = "/api/services/$another->id/submissions";
                $second['body']['form_version_id'] = $another->currentFormVersion->id;
            }
            [$one,$two] = $this->race($owner, $create, $second);
            $this->assertSame($case === 'create' ? [201, 409] : [201, 429], $this->statuses($one, $two));
            $this->assertSame(1, $owner->tickets()->count());
            $this->assertSame(1, $owner->serviceSubmissions()->count());

            return;
        }
        $id = $this->actingAs($owner)->postJson($create['uri'], $body)->assertCreated()->json('ticket.id');
        $me = "/api/me/tickets/$id";
        $manage = "/api/admin/tickets/$id";
        $customer = fn ($path, $input = []) => ['actor' => $owner->id, 'method' => 'POST', 'uri' => $me.$path, 'body' => $input];
        $manager = fn ($path, $input = [], $method = 'POST') => ['actor' => $admin->id, 'method' => $method, 'uri' => $manage.$path, 'body' => $input];
        $this->actingAs($admin);
        if ($case === 'start_cancel') {
            [$a,$b] = $this->race($owner, $manager('/transitions', ['action' => 'start_review']), $customer('/cancel'));
            $this->assertSame([200, 409], $this->statuses($a, $b));
            $this->assertSame($a['status'] === 200 ? 'under_review' : 'cancelled', Ticket::findOrFail($id)->status);

            return;
        }
        $this->postJson($manage.'/transitions', ['action' => 'start_review'])->assertOk();
        if ($case === 'reopen') {
            $this->postJson($manage.'/transitions', ['action' => 'reject', 'reason' => 'Incomplete'])->assertOk();
            [$a,$b] = $this->race($owner, $manager('/transitions', ['action' => 'reopen', 'reason' => 'Updated']), $create);
            $this->assertContains([$a['status'], $b['status']], [[200, 409], [409, 201]]);
            $this->assertSame(1, $owner->tickets()->whereIn('status', ['submitted', 'under_review'])->count());
            $this->assertSame($b['status'] === 201 ? 2 : 1, $owner->serviceSubmissions()->count());

            return;
        }
        if ($case === 'double_reply') {
            $message = $this->postJson($manage.'/messages', ['body' => 'Please reply'])->assertCreated()->json('data.id');
            $reply = $customer('/messages', ['reply_to_id' => $message, 'body' => 'Answer']);
            [$a,$b] = $this->race($owner, $reply, $reply);
            $this->assertSame([201, 409], $this->statuses($a, $b));
            $this->assertSame(1, DB::table('ticket_messages')->where('reply_to_id', $message)->count());

            return;
        }
        if ($case === 'grant') {
            config(['service_submissions.weekly_limit' => 1]);
            $request = $this->postJson($manage.'/corrections', ['instructions' => 'Correct', 'items' => [['field_id' => $version->fields->sole()->id, 'reason' => 'Spelling']]])->assertCreated()->json('data.id');
            $grant = $this->postJson($manage."/corrections/$request/grants")->assertCreated()->json('data.id');
            $item = DB::table('ticket_correction_items')->where('request_id', $request)->value('id');
            $round = $customer("/corrections/$request/rounds", ['client_key' => 'a', 'grant_id' => $grant, 'items' => [['item_id' => $item]], 'answers' => ['name' => 'New']]);
            $other = $round;
            $other['body']['client_key'] = 'b';
            [$a,$b] = $this->race($owner, $round, $other);
            $this->assertSame([201, 409], $this->statuses($a, $b));
            $this->assertSame(1, DB::table('ticket_correction_rounds')->where('grant_id', $grant)->count());

            return;
        }
        if ($case === 'delete_payment') {
            $delete = ['actor' => $admin->id, 'uri' => '/api/admin/users/'.$owner->id, 'body' => [], 'method' => 'DELETE'];
            [$a,$b] = $this->race($owner, $delete, $manager('/payment', ['is_paid' => true], 'PATCH'));
            $this->assertSame(200, $b['status']);
            $this->assertContains($a['status'], [200, 409]);
            if ($a['status'] === 409) {
                $this->assertSame('UNPAID_TICKETS_EXIST', $a['code']);
                $this->assertTrue(Ticket::findOrFail($id)->is_paid);
            } else {
                $this->assertNull(User::find($owner->id));
                $this->assertNull(Ticket::find($id));
            }

            return;
        }
        $this->postJson($manage.'/results', ['body' => 'One'])->assertCreated();
        $confirm = $customer('/confirm-delivery', ['expected_version' => 1]);
        if ($case === 'manual_confirm') {
            [$a,$b] = $this->race($owner, $manager('/close-manually', ['reason' => 'Synthetic private handover note', 'expected_version' => 1]), $confirm);
            $this->assertSame([200, 409], $this->statuses($a, $b));
            $ticket = Ticket::findOrFail($id);
            $this->assertSame($a['status'] === 200 ? 'admin_manual' : 'customer_confirmed', $ticket->closure_kind);
            $loser = $a['status'] === 409 ? $a : $b;
            $this->assertSame('INVALID_TRANSITION', $loser['code']);
            $this->assertSame(['status' => $ticket->status, 'closure_kind' => $ticket->closure_kind, 'current_version' => 1], $loser['closure']);
            $this->assertSame(0, $loser['extra_fields']);
            $this->assertFalse($loser['contains_private_reason']);
            $this->assertSame(1, $ticket->events()->where('to_status', 'closed')->count());
        } else {
            [$a,$b] = $this->race($owner, $manager('/results', ['body' => 'Two']), $confirm);
            $this->assertContains([$a['status'], $b['status']], [[201, 409], [409, 200]]);
            $ticket = Ticket::findOrFail($id);
            $this->assertSame($a['status'] === 201 ? 'ready' : 'closed', $ticket->status);
            $this->assertSame($a['status'] === 201 ? 2 : 1, $ticket->results()->count());
        }
    }

    private function statuses(array ...$responses): array
    {
        $codes = array_column($responses, 'status');
        sort($codes);

        return $codes;
    }

    private function race(User $owner, array ...$commands): array
    {
        $workers = [];
        $markers = [];
        DB::beginTransaction();
        try {
            User::lockForUpdate()->findOrFail($owner->id);
            foreach ($commands as $i => $command) {
                $markers[$i] = tempnam(sys_get_temp_dir(), 'ticket-race-');
                $workers[$i] = $this->startWorker(['task' => 'ticket_http'] + $command, $markers[$i]);
            }
            foreach ($workers as $i => $worker) {
                $this->waitForWorkerLockWait($worker, $markers[$i]);
            }
            DB::commit();
            $responses = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $responses[] = $this->decodeWorkerOutput($worker);
            }

            return $responses;
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
            foreach ($markers as $marker) {
                if (is_file($marker)) {
                    unlink($marker);
                }
            }
        }
    }
}
