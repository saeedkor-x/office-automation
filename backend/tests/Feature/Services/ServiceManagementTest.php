<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServiceSubmission;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\ApiTestCase;

class ServiceManagementTest extends ApiTestCase
{
    public function test_admin_can_create_a_service_with_categories_fields_and_image(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();
        $category = $this->createCategory();

        $this->actingAs($admin);

        $response = $this->post('/api/admin/services', [
            'title' => 'Student card',
            'description' => 'Issue a student card.',
            'category_ids' => [$category->id],
            'is_active' => true,
            'image' => $this->fakePng('service.png'),
            'fields' => [
                $this->fieldDefinition('full_name'),
                $this->fieldDefinition('student_number', [
                    'type' => 'select',
                    'is_required' => false,
                    'options' => [
                        ['value' => 'first', 'label' => 'First year'],
                        ['value' => 'second', 'label' => 'Second year'],
                    ],
                ]),
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('title', 'Student card')
            ->assertJsonPath('categories.0.id', $category->id)
            ->assertJsonPath('current_form.version_number', 1)
            ->assertJsonCount(2, 'current_form.fields')
            ->assertJsonPath('current_form.fields.0.key', 'full_name')
            ->assertJsonPath('current_form.fields.1.key', 'student_number');

        $service = Service::query()->where('title', 'Student card')->firstOrFail();

        $this->assertDatabaseHas('category_service', [
            'category_id' => $category->id,
            'service_id' => $service->id,
        ]);
        $this->assertDatabaseHas('service_form_versions', [
            'service_id' => $service->id,
            'version_number' => 1,
        ]);
        $this->assertNotNull($service->image_path);
        Storage::disk('public')->assertExists($service->image_path);
    }

    public function test_a_service_cannot_be_created_without_at_least_one_valid_field(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $this->actingAs($admin);

        $base = [
            'title' => 'No form',
            'category_ids' => [$category->id],
        ];

        $this->postJson('/api/admin/services', $base)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fields']);

        $this->postJson('/api/admin/services', [...$base, 'fields' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fields']);

        $this->postJson('/api/admin/services', [
            ...$base,
            'fields' => [[
                'key' => 'choice',
                'label' => 'Choice',
                'type' => 'select',
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['fields.0.options']);
    }

    public function test_service_creation_requires_categories(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services', [
            'title' => 'No category',
            'fields' => [$this->fieldDefinition('full_name')],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['category_ids']);
    }

    public function test_admin_can_update_service_information_categories_and_image(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();
        $first = $this->createCategory(['title' => 'First']);
        $second = $this->createCategory(['title' => 'Second']);
        $service = $this->createServiceWithForm(['category_ids' => [$first->id]]);

        $this->actingAs($admin);

        $this->putJson('/api/admin/services/'.$service->id, [
            'title' => 'Updated title',
            'description' => 'Updated description.',
            'category_ids' => [$second->id],
        ])->assertOk()
            ->assertJsonPath('title', 'Updated title')
            ->assertJsonPath('categories.0.id', $second->id);

        $this->assertDatabaseHas('category_service', [
            'category_id' => $second->id,
            'service_id' => $service->id,
        ]);
        $this->assertDatabaseMissing('category_service', [
            'category_id' => $first->id,
            'service_id' => $service->id,
        ]);
    }

    public function test_admin_can_remove_a_service_display_image(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();
        $category = $this->createCategory();

        $this->actingAs($admin);

        $created = $this->post('/api/admin/services', [
            'title' => 'With image',
            'category_ids' => [$category->id],
            'image' => $this->fakePng('service.png'),
            'fields' => [$this->fieldDefinition('full_name')],
        ])->assertCreated();

        $service = Service::query()->findOrFail($created->json('id'));
        $path = $service->image_path;

        Storage::disk('public')->assertExists($path);

        $this->putJson('/api/admin/services/'.$service->id, [
            'remove_image' => true,
        ])->assertOk()
            ->assertJsonPath('image_url', null);

        $this->assertNull($service->fresh()->image_path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_admin_can_activate_and_deactivate_a_service(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->patchJson('/api/admin/services/'.$service->id.'/status', [
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('is_active', false);

        $this->getJson('/api/services/'.$service->id)->assertNotFound();

        $this->getJson('/api/services')
            ->assertOk()
            ->assertJsonCount(0);

        $this->patchJson('/api/admin/services/'.$service->id.'/status', [
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('is_active', true);

        $this->getJson('/api/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('id', $service->id);
    }

    public function test_public_users_only_see_active_non_archived_services(): void
    {
        $active = $this->createServiceWithForm(['title' => 'Active']);
        $inactive = $this->createServiceWithForm(['title' => 'Inactive', 'is_active' => false]);
        $archived = $this->createServiceWithForm(['title' => 'Archived']);
        $archived->delete();

        $this->getJson('/api/services')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $active->id);

        $this->getJson('/api/services/'.$inactive->id)->assertNotFound();
        $this->getJson('/api/services/'.$archived->id)->assertNotFound();
    }

    public function test_admin_index_includes_inactive_and_archived_services(): void
    {
        $admin = $this->createAdmin();
        $this->createServiceWithForm(['title' => 'Active']);
        $this->createServiceWithForm(['title' => 'Inactive', 'is_active' => false]);
        $archived = $this->createServiceWithForm(['title' => 'Archived']);
        $archived->delete();

        $this->actingAs($admin)
            ->getJson('/api/admin/services')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/admin/services/'.$archived->id)
            ->assertOk()
            ->assertJsonPath('is_archived', true);
    }

    public function test_archiving_a_service_preserves_submissions_and_form_versions(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm();

        $version = $service->currentFormVersion()->firstOrFail();
        $submission = ServiceSubmission::create([
            'service_id' => $service->id,
            'user_id' => $user->id,
            'form_version_id' => $version->id,
        ]);

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('message', 'Service archived.');

        $this->assertSoftDeleted('services', ['id' => $service->id]);
        $this->assertDatabaseHas('service_submissions', ['id' => $submission->id]);
        $this->assertDatabaseHas('service_form_versions', ['id' => $version->id]);

        $this->getJson('/api/services/'.$service->id)->assertNotFound();
        $this->getJson('/api/admin/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('is_archived', true);
    }

    public function test_service_can_belong_to_multiple_categories(): void
    {
        $first = $this->createCategory(['title' => 'First']);
        $second = $this->createCategory(['title' => 'Second']);
        $service = $this->createServiceWithForm([
            'category_ids' => [$first->id, $second->id],
        ]);

        $this->assertDatabaseCount('category_service', 2);

        $this->getJson('/api/categories/'.$first->id)
            ->assertOk()
            ->assertJsonPath('services.0.id', $service->id);
    }

    public function test_non_admin_users_cannot_manage_services(): void
    {
        $user = $this->createUser();
        $category = $this->createCategory();

        $this->actingAs($user)
            ->getJson('/api/admin/services')
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson('/api/admin/services', [
                'title' => 'Nope',
                'category_ids' => [$category->id],
                'fields' => [$this->fieldDefinition('full_name')],
            ])->assertForbidden();
    }

    public function test_display_image_is_optional_and_service_information_includes_conditions_and_price(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $this->actingAs($admin);

        $response = $this->postJson('/api/admin/services', [
            'title' => 'Passport renewal',
            'description' => 'Renew an existing passport.',
            'conditions' => 'Bring the original passport and a recent photo.',
            'price' => 250000,
            'category_ids' => [$category->id],
            'fields' => [$this->fieldDefinition('full_name')],
        ]);

        $response->assertCreated()
            ->assertJsonPath('image_url', null)
            ->assertJsonPath('conditions', 'Bring the original passport and a recent photo.')
            ->assertJsonPath('price', 250000);

        $service = Service::query()->where('title', 'Passport renewal')->firstOrFail();

        $this->assertNull($service->image_path);
        $this->assertSame('Bring the original passport and a recent photo.', $service->conditions);
        $this->assertSame(250000, (int) $service->price);

        $this->putJson('/api/admin/services/'.$service->id, [
            'conditions' => 'Updated instructions.',
            'price' => 300000,
        ])->assertOk()
            ->assertJsonPath('conditions', 'Updated instructions.')
            ->assertJsonPath('price', 300000);
    }

    public function test_deactivated_service_rejects_submissions_until_reactivated(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm();
        $version = $service->currentFormVersion()->firstOrFail();

        $this->actingAs($admin)
            ->patchJson('/api/admin/services/'.$service->id.'/status', [
                'is_active' => false,
            ])
            ->assertOk();

        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $version->id,
                'answers' => ['full_name' => 'Jane Doe'],
            ])
            ->assertNotFound();

        $this->actingAs($admin)
            ->patchJson('/api/admin/services/'.$service->id.'/status', [
                'is_active' => true,
            ])
            ->assertOk();

        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $version->id,
                'answers' => ['full_name' => 'Jane Doe'],
            ])
            ->assertCreated();
    }

    public function test_archived_service_cannot_be_reactivated_through_the_normal_activation_endpoint(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id)
            ->assertOk();

        $this->patchJson('/api/admin/services/'.$service->id.'/status', [
            'is_active' => true,
        ])->assertNotFound();

        $this->putJson('/api/admin/services/'.$service->id, [
            'title' => 'Cannot edit archived',
        ])->assertNotFound();

        $this->assertSoftDeleted('services', ['id' => $service->id]);

        $this->getJson('/api/admin/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('is_archived', true);
    }

    public function test_updating_a_service_cannot_remove_all_categories(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->putJson('/api/admin/services/'.$service->id, [
            'category_ids' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['category_ids']);
    }
}
