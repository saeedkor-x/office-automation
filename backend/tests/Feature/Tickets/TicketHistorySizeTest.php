<?php

namespace Tests\Feature\Tickets;

use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ApiTestCase;

class TicketHistorySizeTest extends ApiTestCase
{
    private function addHistory(Ticket $ticket, int $admin, int $field): int
    {
        $times = ['created_at' => now(), 'updated_at' => now()];
        $request = DB::table('ticket_correction_requests')->insertGetId($times + ['ticket_id' => $ticket->id, 'requested_by' => $admin, 'instructions' => 'Verify', 'due_at' => now()->addDay()]);
        $item = DB::table('ticket_correction_items')->insertGetId($times + ['request_id' => $request, 'field_id' => $field, 'state' => 'pending_review', 'reason' => 'Replace']);
        $grant = DB::table('ticket_correction_grants')->insertGetId($times + ['request_id' => $request, 'granted_by' => $admin]);
        foreach (range(1, 3) as $i) {
            $round = DB::table('ticket_correction_rounds')->insertGetId(['request_id' => $request, 'grant_id' => $i === 1 ? $grant : null, 'client_key' => "batch-$i", 'created_at' => now()]);
            $value = DB::table('ticket_correction_values')->insertGetId($times + ['round_id' => $round, 'item_id' => $item, 'value' => json_encode('Answer')]);
            foreach (range(1, 2) as $k) {
                DB::table('ticket_files')->insert(['correction_value_id' => $value, 'disk' => 'local', 'path' => "fixtures/$value/$k", 'original_name' => 'example.png', 'mime_type' => 'image/png', 'size_bytes' => 512, 'created_at' => now()]);
            }
        }

        return $request;
    }

    private function measure(string $label, string $url): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->getJson($url)->assertOk();
            $count = count(DB::getQueryLog());
            $bytes = strlen($response->getContent());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        if (getenv('TICKET_HISTORY_METRICS') === '1') {
            fwrite(STDOUT, "$label $count queries $bytes bytes\n");
        }

        return [$count, $bytes, $response];
    }

    public function test_history_query_growth_and_response_size(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 5)->startOfDay());
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $id = $this->actingAs($owner)->postJson("/api/services/$service->id/submissions", ['form_version_id' => $service->currentFormVersion->id, 'delivery_method' => 'online', 'answers' => ['full_name' => 'Owner']])->assertCreated()->json('ticket.id');
        $t = Ticket::findOrFail($id);
        $field = $service->currentFormVersion->fields->sole()->id;
        $url = "/api/admin/tickets/$id";
        $this->actingAs($admin);
        $req = $this->addHistory($t, $admin->id, $field);
        [$one] = $this->measure('corrections-1', "$url/corrections");
        for ($i = 1; $i < 20; $i++) {
            $this->addHistory($t, $admin->id, $field);
        }
        [$many,$full] = $this->measure('corrections-20', "$url/corrections");
        $this->assertLessThanOrEqual($one + 1, $many);
        foreach (range(1, 30) as $version) {
            DB::table('ticket_results')->insert(['ticket_id' => $id, 'published_by' => $admin->id, 'version_number' => $version, 'body' => str_repeat('result ', 40), 'created_at' => now()]);
        }
        [$queries,$allBytes] = $this->measure('results-30', "$url/results");
        [$summaryQueries,$summaryBytes,$summary] = $this->measure('summary-20', "$url/corrections?history=summary");
        $summary->assertJsonPath('data.0.rounds_count', 3)->assertJsonMissingPath('data.0.rounds')->assertJsonPath('data.0.grants.0.used', true);
        $this->assertLessThan($many, $summaryQueries);
        $this->assertLessThan($full, $summaryBytes);
        [,,$page] = $this->measure('rounds-page', "$url/corrections/$req/rounds?per_page=1");
        $page->assertJsonCount(1, 'data')->assertJsonCount(2, 'data.0.values.0.files');
        $older = $this->getJson($page->json('next_page_url'))->assertOk()->assertJsonCount(1, 'data');
        $this->assertLessThan($page->json('data.0.id'), $older->json('data.0.id'));
        [,$bytes,$results] = $this->measure('results-page', "$url/results?per_page=5");
        $this->assertLessThan($allBytes, $bytes);
        $results->assertJsonCount(5, 'data');
        $this->getJson($results->json('next_page_url'))->assertOk()->assertJsonPath('data.0.version_number', 25);
        $this->actingAs($owner)->getJson("/api/me/tickets/$id/results?per_page=5&page=2")->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.version_number',30);
    }
}
