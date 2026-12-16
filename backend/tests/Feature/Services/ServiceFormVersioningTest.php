<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ApiTestCase;

class ServiceFormVersioningTest extends ApiTestCase
{
    public function test_editing_a_field_after_a_submission_preserves_the_original_definition(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('student_number', ['label' => 'Student Number']),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $oldField = $versionOne->fields->firstOrFail();

        $this->submitAnswers($service, $user, ['student_number' => '12345'])
            ->assertCreated();

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/'.$oldField->id, [
                'label' => 'Student ID',
                'type' => 'text',
            ])
            ->assertOk()
            ->assertJsonPath('label', 'Student ID')
            ->assertJsonPath('version_number', 2);

        $this->assertDatabaseCount('service_form_versions', 2);
        $this->assertDatabaseHas('service_form_fields', [
            'id' => $oldField->id,
            'label' => 'Student Number',
        ]);

        $newerField = $service->fresh()->currentFormVersion->fields->firstOrFail();
        $this->assertSame('Student ID', $newerField->label);
        $this->assertNotSame($oldField->id, $newerField->id);

        // The old submission still displays the label that existed when it was
        // submitted, even though the current form uses a new label.
        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/1')
            ->assertOk()
            ->assertJsonPath('form_version.version_number', 1)
            ->assertJsonPath('fields.0.label', 'Student Number')
            ->assertJsonPath('fields.0.value', '12345');
    }

    public function test_reordering_after_a_submission_does_not_change_the_old_submission_order(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('student_number'),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $first = $versionOne->fields->firstWhere('key', 'full_name');
        $second = $versionOne->fields->firstWhere('key', 'student_number');

        $this->submitAnswers($service, $user, [
            'full_name' => 'Jane Doe',
            'student_number' => '12345',
        ])->assertCreated();

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/reorder', [
                'field_ids' => [$second->id, $first->id],
            ])
            ->assertOk()
            ->assertJsonPath('version_number', 2)
            ->assertJsonPath('fields.0.key', 'student_number')
            ->assertJsonPath('fields.1.key', 'full_name');

        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/1')
            ->assertOk()
            ->assertJsonPath('form_version.version_number', 1)
            ->assertJsonPath('fields.0.key', 'full_name')
            ->assertJsonPath('fields.1.key', 'student_number');
    }

    public function test_deleting_a_field_after_a_submission_preserves_the_old_answer(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('student_number'),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $deletedField = $versionOne->fields->firstWhere('key', 'student_number');

        $this->submitAnswers($service, $user, [
            'full_name' => 'Jane Doe',
            'student_number' => '12345',
        ])->assertCreated();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$deletedField->id)
            ->assertOk();

        $this->assertDatabaseHas('service_form_fields', ['id' => $deletedField->id]);
        $this->assertDatabaseCount('service_form_versions', 2);

        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/1')
            ->assertOk()
            ->assertJsonCount(2, 'fields')
            ->assertJsonPath('fields.1.key', 'student_number')
            ->assertJsonPath('fields.1.value', '12345');
    }

    public function test_editing_before_any_submission_updates_the_current_version_in_place(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name', ['label' => 'Name']),
        ]);

        $version = $service->currentFormVersion()->firstOrFail();
        $field = $version->fields->firstOrFail();

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/'.$field->id, [
                'label' => 'Full name',
                'type' => 'text',
            ])
            ->assertOk()
            ->assertJsonPath('id', $field->id)
            ->assertJsonPath('version_number', 1);

        $this->assertDatabaseCount('service_form_versions', 1);
    }

    public function test_archiving_a_service_does_not_hide_its_submission_history(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm();

        $this->submitAnswers($service, $user, ['full_name' => 'Jane Doe'])
            ->assertCreated();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id)
            ->assertOk();

        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/1')
            ->assertOk()
            ->assertJsonPath('service.title', 'Test Service')
            ->assertJsonPath('fields.0.value', 'Jane Doe');

        $this->actingAs($admin)
            ->getJson('/api/admin/service-submissions/1')
            ->assertOk()
            ->assertJsonPath('service.title', 'Test Service');
    }

    private function submitAnswers(Service $service, User $user, array $answers): TestResponse
    {
        $version = $service->currentFormVersion()->firstOrFail();

        return $this->actingAs($user)->postJson('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
            'answers' => $answers,
        ]);
    }
}
