<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use LogicException;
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

    public function test_changing_a_field_type_after_submissions_clears_incompatible_configuration_and_preserves_history(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('choice', [
                'type' => 'select',
                'options' => [
                    ['value' => 'a', 'label' => 'A'],
                    ['value' => 'b', 'label' => 'B'],
                ],
            ]),
            $this->fieldDefinition('note', [
                'type' => 'text',
                'is_required' => false,
                'validation' => ['min_length' => 3, 'max_length' => 10],
            ]),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $choiceField = $versionOne->fields->firstWhere('key', 'choice');
        $noteField = $versionOne->fields->firstWhere('key', 'note');

        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $versionOne->id,
                'answers' => [
                    'choice' => 'a',
                    'note' => 'hello',
                ],
            ])
            ->assertCreated();

        $this->actingAs($admin)
            ->patchJson('/api/admin/services/'.$service->id.'/fields/'.$choiceField->id, [
                'type' => 'text',
            ])
            ->assertOk()
            ->assertJsonPath('type', 'text')
            ->assertJsonPath('options', [])
            ->assertJsonPath('version_number', 2);

        $versionTwo = $service->currentFormVersion()->firstOrFail();
        $newNoteField = $versionTwo->fields->firstWhere('key', 'note');
        $this->assertNotSame($noteField->id, $newNoteField->id);

        // Version 2 has no submissions yet, so this edit applies in place.
        $this->actingAs($admin)
            ->patchJson('/api/admin/services/'.$service->id.'/fields/'.$newNoteField->id, [
                'type' => 'number',
            ])
            ->assertOk()
            ->assertJsonPath('type', 'number')
            ->assertJsonPath('validation', [])
            ->assertJsonPath('version_number', 2);

        $this->assertDatabaseCount('service_form_versions', 2);

        $oldChoice = ServiceFormField::query()->findOrFail($choiceField->id);
        $oldNote = ServiceFormField::query()->findOrFail($noteField->id);
        $this->assertSame('select', $oldChoice->type->value);
        $this->assertSame([
            ['value' => 'a', 'label' => 'A'],
            ['value' => 'b', 'label' => 'B'],
        ], $oldChoice->options);
        $this->assertSame('text', $oldNote->type->value);
        $this->assertSame(['min_length' => 3, 'max_length' => 10], $oldNote->validation);

        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/1')
            ->assertOk()
            ->assertJsonPath('form_version.version_number', 1)
            ->assertJsonPath('fields.0.type', 'select')
            ->assertJsonPath('fields.0.options.0.value', 'a')
            ->assertJsonPath('fields.0.value', 'a')
            ->assertJsonPath('fields.1.type', 'text')
            ->assertJsonPath('fields.1.value', 'hello');

        $this->actingAs($user)->postJson('/api/me/tickets/'.$user->tickets()->firstOrFail()->id.'/cancel')->assertOk();
        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $versionTwo->id,
                'answers' => [
                    'choice' => 'custom text',
                    'note' => 42,
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('form_version.version_number', 2)
            ->assertJsonPath('fields.0.type', 'text')
            ->assertJsonPath('fields.0.value', 'custom text')
            ->assertJsonPath('fields.1.type', 'number')
            ->assertJsonPath('fields.1.value', 42);
    }

    public function test_historical_form_versions_and_fields_cannot_be_modified_directly(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $fieldOne = $versionOne->fields->firstOrFail();

        $this->submitAnswers($service, $user, ['full_name' => 'Jane Doe'])
            ->assertCreated();

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/'.$fieldOne->id, [
                'label' => 'Full legal name',
                'type' => 'text',
            ])
            ->assertOk();

        $oldVersion = ServiceFormVersion::query()->findOrFail($versionOne->id);
        $oldField = ServiceFormField::query()->findOrFail($fieldOne->id);

        $this->assertFalse($oldVersion->isMutable());

        try {
            $oldField->update(['label' => 'Tampered']);
            $this->fail('Historical field updates should be rejected.');
        } catch (LogicException) {
            // Expected model guard.
        }
        $this->assertDatabaseHas('service_form_fields', [
            'id' => $oldField->id,
            'label' => 'Full name',
        ]);

        try {
            $oldField->delete();
            $this->fail('Historical field deletes should be rejected.');
        } catch (LogicException) {
            // Expected model guard.
        }
        $this->assertDatabaseHas('service_form_fields', ['id' => $oldField->id]);

        try {
            $oldVersion->update(['version_number' => 99]);
            $this->fail('Historical version updates should be rejected.');
        } catch (LogicException) {
            // Expected model guard.
        }
        $this->assertDatabaseHas('service_form_versions', [
            'id' => $oldVersion->id,
            'version_number' => 1,
        ]);

        try {
            $oldVersion->delete();
            $this->fail('Historical version deletes should be rejected.');
        } catch (LogicException) {
            // Expected model guard.
        }
        $this->assertDatabaseHas('service_form_versions', ['id' => $oldVersion->id]);
    }

    public function test_supported_application_paths_cannot_add_or_edit_fields_in_a_historical_version(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $fieldOne = $versionOne->fields->firstOrFail();

        $this->submitAnswers($service, $user, ['full_name' => 'Jane Doe'])
            ->assertCreated();

        $newField = $this->actingAs($admin)
            ->postJson('/api/admin/services/'.$service->id.'/fields', [
                'key' => 'student_number',
                'label' => 'Student number',
                'type' => 'text',
            ])
            ->assertCreated()
            ->assertJsonPath('version_number', 2);

        $this->assertDatabaseCount('service_form_versions', 2);
        $this->assertNotSame($versionOne->id, $newField->json('form_version_id'));

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/'.$fieldOne->id, [
                'label' => 'Tampered',
                'type' => 'text',
            ])
            ->assertNotFound();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$fieldOne->id)
            ->assertNotFound();

        $historicalVersion = ServiceFormVersion::query()->findOrFail($versionOne->id);

        try {
            $historicalVersion->fields()->create([
                'key' => 'tampered',
                'label' => 'Tampered',
                'type' => 'text',
                'is_required' => false,
                'sort_order' => 2,
            ]);

            $this->fail('Adding fields to a historical version should be rejected.');
        } catch (LogicException) {
            // Expected model guard.
        }

        $this->assertDatabaseHas('service_form_versions', [
            'id' => $versionOne->id,
            'version_number' => 1,
        ]);
        $this->assertDatabaseHas('service_form_fields', [
            'id' => $fieldOne->id,
            'form_version_id' => $versionOne->id,
            'label' => 'Full name',
        ]);
        $this->assertDatabaseMissing('service_form_fields', ['key' => 'tampered']);
        $this->assertSame(1, $historicalVersion->fields()->count());

        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/1')
            ->assertOk()
            ->assertJsonPath('form_version.version_number', 1)
            ->assertJsonCount(1, 'fields')
            ->assertJsonPath('fields.0.label', 'Full name')
            ->assertJsonPath('fields.0.value', 'Jane Doe');
    }

    private function submitAnswers(Service $service, User $user, array $answers): TestResponse
    {
        $version = $service->currentFormVersion()->firstOrFail();

        return $this->actingAs($user)->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'answers' => $answers,
        ]);
    }
}
