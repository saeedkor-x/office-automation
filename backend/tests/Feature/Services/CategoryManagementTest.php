<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Category;
use Tests\Feature\ApiTestCase;

class CategoryManagementTest extends ApiTestCase
{
    public function test_admin_can_create_view_update_and_change_category_status(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin);

        $create = $this->postJson('/api/admin/categories', [
            'title' => 'Identity services',
            'description' => 'Services related to identity documents.',
            'is_active' => true,
        ]);

        $create->assertCreated()
            ->assertJsonPath('title', 'Identity services')
            ->assertJsonPath('is_active', true);

        $id = $create->json('id');

        $this->getJson('/api/admin/categories')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/admin/categories/'.$id)
            ->assertOk()
            ->assertJsonPath('services_count', 0);

        $this->putJson('/api/admin/categories/'.$id, [
            'title' => 'Identity and documents',
        ])->assertOk()
            ->assertJsonPath('title', 'Identity and documents');

        $this->patchJson('/api/admin/categories/'.$id.'/status', [
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('is_active', false);
    }

    public function test_public_users_only_see_active_categories(): void
    {
        $active = $this->createCategory(['title' => 'Active']);
        $this->createCategory(['title' => 'Inactive', 'is_active' => false]);

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.title', 'Active');

        $this->getJson('/api/categories/'.$active->id)
            ->assertOk()
            ->assertJsonPath('id', $active->id);

        $inactive = Category::query()->where('is_active', false)->firstOrFail();

        $this->getJson('/api/categories/'.$inactive->id)->assertNotFound();
    }

    public function test_admin_index_includes_inactive_categories(): void
    {
        $admin = $this->createAdmin();
        $this->createCategory(['title' => 'Active']);
        $this->createCategory(['title' => 'Inactive', 'is_active' => false]);

        $this->actingAs($admin)
            ->getJson('/api/admin/categories')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_category_deletion_is_rejected_while_any_service_uses_it(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $service = $this->createServiceWithForm(['category_ids' => [$category->id]]);

        $this->actingAs($admin);

        $this->deleteJson('/api/admin/categories/'.$category->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('category_service', [
            'category_id' => $category->id,
            'service_id' => $service->id,
        ]);

        // Archived services still carry historical classification.
        $service->delete();

        $this->deleteJson('/api/admin/categories/'.$category->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('category_service', [
            'category_id' => $category->id,
            'service_id' => $service->id,
        ]);
    }

    public function test_admin_can_delete_an_unused_category(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/categories/'.$category->id)
            ->assertOk()
            ->assertJsonPath('message', 'Category deleted.');

        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    }

    public function test_non_admin_users_cannot_manage_categories(): void
    {
        $user = $this->createUser();
        $category = $this->createCategory(['title' => 'Protected category']);

        $this->actingAs($user)
            ->getJson('/api/admin/categories')
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson('/api/admin/categories', ['title' => 'Nope'])
            ->assertForbidden();

        $this->actingAs($user)
            ->getJson('/api/admin/categories/'.$category->id)
            ->assertForbidden();

        $this->actingAs($user)
            ->putJson('/api/admin/categories/'.$category->id, [
                'title' => 'Changed',
                'is_active' => false,
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->patchJson('/api/admin/categories/'.$category->id.'/status', [
                'is_active' => false,
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->deleteJson('/api/admin/categories/'.$category->id)
            ->assertForbidden();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'title' => 'Protected category',
            'is_active' => 1,
        ]);
    }

    public function test_guests_cannot_manage_categories(): void
    {
        $category = $this->createCategory(['title' => 'Guest protected']);

        $this->getJson('/api/admin/categories')->assertUnauthorized();
        $this->postJson('/api/admin/categories', ['title' => 'Nope'])->assertUnauthorized();
        $this->getJson('/api/admin/categories/'.$category->id)->assertUnauthorized();
        $this->putJson('/api/admin/categories/'.$category->id, ['title' => 'Changed'])->assertUnauthorized();
        $this->patchJson('/api/admin/categories/'.$category->id.'/status', ['is_active' => false])->assertUnauthorized();
        $this->deleteJson('/api/admin/categories/'.$category->id)->assertUnauthorized();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'title' => 'Guest protected',
            'is_active' => 1,
        ]);
    }

    public function test_category_activation_state_can_be_changed_through_update_requests(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $this->actingAs($admin);

        $this->patchJson('/api/admin/categories/'.$category->id, [
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('is_active', false);

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'is_active' => 0,
        ]);
        $this->getJson('/api/categories/'.$category->id)->assertNotFound();

        $this->putJson('/api/admin/categories/'.$category->id, [
            'title' => 'Reactivated category',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('title', 'Reactivated category')
            ->assertJsonPath('is_active', true);

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'title' => 'Reactivated category',
            'is_active' => 1,
        ]);
        $this->getJson('/api/categories/'.$category->id)->assertOk();

        $this->patchJson('/api/admin/categories/'.$category->id, [
            'is_active' => 'not-a-boolean',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_deactivating_a_category_does_not_deactivate_or_archive_its_services(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $service = $this->createServiceWithForm(['category_ids' => [$category->id]]);

        $this->actingAs($admin)
            ->patchJson('/api/admin/categories/'.$category->id.'/status', [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('is_active', false);

        $service->refresh();

        $this->assertTrue($service->is_active);
        $this->assertFalse($service->trashed());
        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'is_active' => 1,
            'deleted_at' => null,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('is_archived', false);

        $this->getJson('/api/services')->assertOk()->assertJsonCount(0);
        $this->getJson('/api/services/'.$service->id)->assertNotFound();
        $this->getJson('/api/services/'.$service->id.'/form')->assertNotFound();
    }

    public function test_service_remains_public_through_another_active_category(): void
    {
        $admin = $this->createAdmin();
        $first = $this->createCategory(['title' => 'First']);
        $second = $this->createCategory(['title' => 'Second']);
        $service = $this->createServiceWithForm([
            'category_ids' => [$first->id, $second->id],
        ]);

        $this->actingAs($admin)
            ->patchJson('/api/admin/categories/'.$first->id.'/status', [
                'is_active' => false,
            ])
            ->assertOk();

        $this->getJson('/api/services')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $service->id);

        $this->getJson('/api/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('categories.0.id', $second->id)
            ->assertJsonCount(1, 'categories');

        $this->getJson('/api/categories/'.$second->id)
            ->assertOk()
            ->assertJsonPath('services.0.id', $service->id);

        // The inactive category itself is hidden from the public API.
        $this->getJson('/api/categories/'.$first->id)->assertNotFound();
    }

    public function test_category_create_response_matches_the_persisted_is_active_default(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin);

        $created = $this->postJson('/api/admin/categories', [
            'title' => 'Default active category',
            'description' => 'Created without an explicit activation flag.',
        ]);

        $created->assertCreated()
            ->assertJsonPath('title', 'Default active category')
            ->assertJsonPath('is_active', true);

        $id = $created->json('id');

        $this->assertDatabaseHas('categories', [
            'id' => $id,
            'title' => 'Default active category',
            'is_active' => 1,
        ]);

        $this->getJson('/api/admin/categories/'.$id)
            ->assertOk()
            ->assertJsonPath('is_active', true);

        $this->getJson('/api/categories/'.$id)
            ->assertOk()
            ->assertJsonPath('is_active', true);

        $inactive = $this->postJson('/api/admin/categories', [
            'title' => 'Explicit inactive category',
            'is_active' => false,
        ]);

        $inactive->assertCreated()
            ->assertJsonPath('is_active', false);

        $this->assertDatabaseHas('categories', [
            'id' => $inactive->json('id'),
            'is_active' => 0,
        ]);

        $explicitActive = $this->postJson('/api/admin/categories', [
            'title' => 'Explicit active category',
            'is_active' => true,
        ]);

        $explicitActive->assertCreated()
            ->assertJsonPath('is_active', true);

        $this->assertDatabaseHas('categories', [
            'id' => $explicitActive->json('id'),
            'is_active' => 1,
        ]);
    }

    public function test_service_with_all_categories_inactive_is_hidden_from_the_public_catalog(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $service = $this->createServiceWithForm(['category_ids' => [$category->id]]);

        $this->actingAs($admin)
            ->patchJson('/api/admin/categories/'.$category->id.'/status', [
                'is_active' => false,
            ])
            ->assertOk();

        $this->getJson('/api/services')->assertOk()->assertJsonCount(0);
        $this->getJson('/api/services/'.$service->id)->assertNotFound();
        $this->getJson('/api/services/'.$service->id.'/form')->assertNotFound();

        // The service data itself is still intact for the admin.
        $this->actingAs($admin)
            ->getJson('/api/admin/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('is_archived', false);
    }
}
