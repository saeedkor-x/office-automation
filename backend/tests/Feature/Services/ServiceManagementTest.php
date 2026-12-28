<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServiceSubmission;
use App\Services\ServiceCatalogManager;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\Feature\ApiTestCase;
use Throwable;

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
        $service = $this->createServiceWithForm(['title' => 'Protected service']);

        $this->actingAs($user)
            ->getJson('/api/admin/services')
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson('/api/admin/services', [
                'title' => 'Nope',
                'category_ids' => [$category->id],
                'fields' => [$this->fieldDefinition('full_name')],
            ])->assertForbidden();

        $this->actingAs($user)
            ->getJson('/api/admin/services/'.$service->id)
            ->assertForbidden();

        $this->actingAs($user)
            ->putJson('/api/admin/services/'.$service->id, ['title' => 'Changed'])
            ->assertForbidden();

        $this->actingAs($user)
            ->patchJson('/api/admin/services/'.$service->id.'/status', ['is_active' => false])
            ->assertForbidden();

        $this->actingAs($user)
            ->deleteJson('/api/admin/services/'.$service->id)
            ->assertForbidden();

        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'title' => 'Protected service',
            'is_active' => 1,
            'deleted_at' => null,
        ]);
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
                'delivery_method' => 'online',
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
                'delivery_method' => 'online',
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

    public function test_storage_failure_while_creating_a_service_does_not_persist_database_changes(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();

        $failingDisk = Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set('public', $failingDisk);

        $this->actingAs($admin);
        $this->withoutExceptionHandling();

        try {
            $this->post('/api/admin/services', [
                'title' => 'Storage failure',
                'category_ids' => [$category->id],
                'image' => $this->fakePng('service.png'),
                'fields' => [$this->fieldDefinition('full_name')],
            ]);

            $this->fail('Expected the storage failure to abort service creation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to store the service image.', $exception->getMessage());
        }

        $this->assertDatabaseCount('services', 0);
        $this->assertDatabaseCount('category_service', 0);
        $this->assertDatabaseCount('service_form_versions', 0);
        $this->assertDatabaseCount('service_form_fields', 0);
    }

    public function test_storage_failure_while_replacing_a_service_image_preserves_existing_data(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $fakeDisk = Storage::fake('public');
        $this->actingAs($admin);

        $created = $this->post('/api/admin/services', [
            'title' => 'Original title',
            'category_ids' => [$category->id],
            'image' => $this->fakePng('original.png'),
            'fields' => [$this->fieldDefinition('full_name')],
        ])->assertCreated();

        $service = Service::query()->findOrFail($created->json('id'));
        $originalPath = $service->image_path;

        $failingDisk = Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set('public', $failingDisk);

        $this->withoutExceptionHandling();

        try {
            $this->put('/api/admin/services/'.$service->id, [
                'title' => 'Changed title',
                'image' => $this->fakePng('replacement.png'),
            ]);

            $this->fail('Expected the storage failure to abort the service update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to store the service image.', $exception->getMessage());
        }

        $fresh = $service->fresh();
        $this->assertSame('Original title', $fresh->title);
        $this->assertSame($originalPath, $fresh->image_path);

        Storage::set('public', $fakeDisk);
        $fakeDisk->assertExists($originalPath);
        $this->assertSame([$originalPath], $fakeDisk->allFiles());
    }

    public function test_failed_database_transaction_removes_newly_stored_service_image(): void
    {
        $fakeDisk = Storage::fake('public');
        $category = $this->createCategory();

        try {
            app(ServiceCatalogManager::class)->create([
                'title' => 'Duplicate field keys',
                'category_ids' => [$category->id],
                'is_active' => true,
            ], [
                $this->fieldDefinition('full_name'),
                $this->fieldDefinition('full_name'),
            ], $this->fakePng('service.png'));

            $this->fail('Expected duplicate field keys to fail the transaction.');
        } catch (Throwable) {
            // The unique field key constraint aborts the transaction after the
            // image was stored, exercising the cleanup path.
        }

        $this->assertDatabaseCount('services', 0);
        $this->assertDatabaseCount('category_service', 0);
        $this->assertDatabaseCount('service_form_versions', 0);
        $this->assertDatabaseCount('service_form_fields', 0);
        $this->assertSame([], $fakeDisk->allFiles());
    }

    public function test_admin_can_replace_a_service_image_and_previous_file_is_removed(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $fakeDisk = Storage::fake('public');
        $this->actingAs($admin);

        $created = $this->post('/api/admin/services', [
            'title' => 'Replace image',
            'category_ids' => [$category->id],
            'image' => $this->fakePng('original.png'),
            'fields' => [$this->fieldDefinition('full_name')],
        ])->assertCreated();

        $service = Service::query()->findOrFail($created->json('id'));
        $oldPath = $service->image_path;

        $this->put('/api/admin/services/'.$service->id, [
            'image' => $this->fakePng('replacement.png'),
        ])->assertOk();

        $newPath = $service->fresh()->image_path;

        $this->assertNotNull($newPath);
        $this->assertNotSame($oldPath, $newPath);
        $fakeDisk->assertMissing($oldPath);
        $fakeDisk->assertExists($newPath);
    }

    public function test_service_activation_state_can_be_changed_through_update_requests(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->patchJson('/api/admin/services/'.$service->id, [
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('is_active', false);

        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'is_active' => 0,
        ]);
        $this->getJson('/api/services/'.$service->id)->assertNotFound();

        $this->putJson('/api/admin/services/'.$service->id, [
            'title' => 'Reactivated service',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('title', 'Reactivated service')
            ->assertJsonPath('is_active', true);

        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'title' => 'Reactivated service',
            'is_active' => 1,
        ]);
        $this->getJson('/api/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('id', $service->id);

        $this->patchJson('/api/admin/services/'.$service->id, [
            'is_active' => 'not-a-boolean',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_guests_cannot_manage_services(): void
    {
        $service = $this->createServiceWithForm(['title' => 'Guest protected']);

        $this->getJson('/api/admin/services')->assertUnauthorized();
        $this->postJson('/api/admin/services', ['title' => 'Nope'])->assertUnauthorized();
        $this->getJson('/api/admin/services/'.$service->id)->assertUnauthorized();
        $this->putJson('/api/admin/services/'.$service->id, ['title' => 'Changed'])->assertUnauthorized();
        $this->patchJson('/api/admin/services/'.$service->id.'/status', ['is_active' => false])->assertUnauthorized();
        $this->deleteJson('/api/admin/services/'.$service->id)->assertUnauthorized();

        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'title' => 'Guest protected',
            'is_active' => 1,
            'deleted_at' => null,
        ]);
    }
}
