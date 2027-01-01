<?php

namespace Tests\MariaDb;

use App\Enums\UserRole;
use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

final class AnnouncementConcurrencyTest extends MariaDbTestCase
{
    private const URL = '/api/admin/announcements';

    private string $prefix;

    private int $actor;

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
        $this->assertDatabaseCount('announcements', 0);
        $this->prefix = 'board-'.bin2hex(random_bytes(5)).'-';
        $user = $this->createTestUser();
        $user->forceFill(['role' => UserRole::Admin])->save();
        $this->actor = $user->id;
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->prefix)) {
                Announcement::where('title', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function scenarios(): array
    {
        return [['ceiling'], ['floor'], ['empty'], ['membership']];
    }

    #[DataProvider('scenarios')]
    public function test_two_overlapping_writes_have_a_serial_outcome(string $case): void
    {
        $ids = [];
        if ($case !== 'empty') {
            for ($n = 1; $n <= 4; $n++) {
                $ids[] = Announcement::factory()->create(['sort_order' => $n, 'title' => $this->prefix.$n])->id;
            }
        }
        $post = fn ($name) => ['method' => 'POST', 'uri' => self::URL, 'body' => ['title' => $this->prefix.$name, 'content' => 'متن کامل اطلاعیهٔ آزمایشی']];
        $commands = match ($case) {
            'floor' => [
                ['method' => 'DELETE', 'uri' => self::URL.'/'.$ids[0], 'body' => []],
                ['method' => 'DELETE', 'uri' => self::URL.'/'.$ids[1], 'body' => []],
            ],
            'membership' => [$post('new'), ['method' => 'PUT', 'uri' => self::URL.'/reorder', 'body' => ['announcement_ids' => array_reverse($ids)]]],
            default => [$post('a'), $post('b')],
        };
        $results = $this->race($commands);
        $rows = Announcement::orderBy('sort_order')->get();
        $final = $rows->modelKeys();
        $statuses = array_column($results, 'status');
        $this->assertSame(range(1, count($final)), $rows->pluck('sort_order')->all());
        $this->assertSame(array_values(array_unique($final)), $final);
        if ($case === 'membership') {
            $this->assertSame(201, $statuses[0]);
            $this->assertContains($statuses[1], [200, 409]);
            if ($statuses[1] === 409) {
                $this->assertSame('ANNOUNCEMENT_ORDER_CONFLICT', $results[1]['code']);
            }
            $this->assertSame([$results[0]['id'], ...($statuses[1] === 200 ? array_reverse($ids) : $ids)], $final);
        } elseif ($case === 'empty') {
            $this->assertSame([201, 201], $statuses);
            $this->assertCount(2, $final);
            $this->assertEqualsCanonicalizing(array_column($results, 'id'), $final);
        } else {
            $winner = array_search($case === 'floor' ? 204 : 201, $statuses, true);
            $this->assertNotFalse($winner);
            $this->assertSame(409, $statuses[1 - $winner]);
            $this->assertSame($case === 'floor' ? 'ANNOUNCEMENT_MIN_REQUIRED' : 'ANNOUNCEMENT_LIMIT_REACHED', $results[1 - $winner]['code']);
            $this->assertSame($case === 'floor' ? array_values(array_diff($ids, [$ids[$winner]])) : [$results[$winner]['id'], ...$ids], $final);
        }
        $this->putJson(self::URL.'/reorder', ['announcement_ids' => $final])->assertOk();
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_lock_timeout_leaves_empty_board_usable(): void
    {
        $body = ['title' => $this->prefix.'timeout', 'content' => 'متن کامل اطلاعیهٔ آزمایشی'];
        $responses = $this->race([['method' => 'POST', 'uri' => self::URL, 'body' => $body]], waitForTimeout: true);
        $this->assertSame(409, $responses[0]['status']);
        $this->assertSame('ANNOUNCEMENT_BUSY', $responses[0]['code']);
        $this->assertDatabaseCount('announcements', 0);
        $this->postJson(self::URL, $body)->assertCreated();
    }

    private function race(array $commands, bool $waitForTimeout = false): array
    {
        $workers = [];
        $markers = [];
        DB::beginTransaction();
        try {
            $guard = DB::table(config('database.migrations.table'))->where('migration', AnnouncementService::MIGRATION)->sole();
            DB::table(config('database.migrations.table'))->where('id', $guard->id)->lockForUpdate()->firstOrFail();
            foreach ($commands as $i => $command) {
                $markers[$i] = tempnam(sys_get_temp_dir(), 'board-race-');
                $workers[$i] = $this->startWorker(['task' => 'announcement_http', 'actor' => $this->actor] + $command, $markers[$i]);
            }
            foreach ($workers as $i => $worker) {
                $this->waitForWorkerLockWait($worker, $markers[$i]);
            }
            if (! $waitForTimeout) {
                DB::commit();
            }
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
