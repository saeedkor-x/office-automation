<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use Tests\Feature\ApiTestCase;

class ServiceFormBuilderTest extends ApiTestCase
{
    public function test_admin_can_list_add_update_and_delete_fields(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('full_name')]);
        $this->actingAs($admin);

        $this->getJson('/api/admin/services/'.$service->id.'/fields')
            ->assertOk()
            ->assertJsonPath('version_number', 1)
            ->assertJsonCount(1, 'fields')
            ->assertJsonPath('fields.0.key', 'full_name');

        $created = $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'student_number',
            'label' => 'Student Number',
            'type' => 'text',
            'is_required' => true,
            'placeholder' => 'Enter your student number',
            'help_text' => 'As printed on your student card.',
        ])->assertCreated()
            ->assertJsonPath('key', 'student_number')
            ->assertJsonPath('sort_order', 2);

        $fieldId = $created->json('id');

        $this->getJson('/api/admin/services/'.$service->id.'/fields/'.$fieldId)
            ->assertOk()
            ->assertJsonPath('label', 'Student Number');

        $this->putJson('/api/admin/services/'.$service->id.'/fields/'.$fieldId, [
            'label' => 'Student ID',
            'type' => 'text',
        ])->assertOk()
            ->assertJsonPath('label', 'Student ID');

        $this->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$fieldId)
            ->assertOk()
            ->assertJsonPath('message', 'Field deleted.');

        $this->assertDatabaseMissing('service_form_fields', ['id' => $fieldId]);
    }

    public function test_selectable_fields_require_valid_options(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'gender',
            'label' => 'Gender',
            'type' => 'select',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'gender',
            'label' => 'Gender',
            'type' => 'select',
            'options' => [
                ['value' => 'male', 'label' => 'Male'],
                ['value' => 'male', 'label' => 'Male again'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options.1.value']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'gender',
            'label' => 'Gender',
            'type' => 'select',
            'options' => [
                ['value' => 'male', 'label' => 'Male'],
                ['value' => 'female', 'label' => 'Female'],
            ],
        ])->assertCreated()
            ->assertJsonPath('options.1.value', 'female');
    }

    public function test_file_fields_require_safe_storage_configuration(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'national_id_image',
            'label' => 'National ID image',
            'type' => 'file',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'national_id_image',
            'label' => 'National ID image',
            'type' => 'file',
            'validation' => [
                'max_size_mb' => 1,
                'min_files' => 1,
                'max_files' => 2,
                'allowed_mimes' => ['exe'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.allowed_mimes.0']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'national_id_image',
            'label' => 'National ID image',
            'type' => 'file',
            'validation' => [
                'max_size_mb' => 1,
                'min_files' => 1,
                'max_files' => 2,
                'allowed_mimes' => ['jpg', 'png', 'pdf'],
            ],
        ])->assertCreated()
            ->assertJsonPath('type', 'file')
            ->assertJsonPath('validation.max_size_mb', 1)
            ->assertJsonPath('validation.min_files', 1)
            ->assertJsonPath('validation.max_files', 2);
    }

    public function test_non_selectable_fields_cannot_define_options(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'full_name',
            'label' => 'Full name',
            'type' => 'text',
            'options' => [
                ['value' => 'a', 'label' => 'A'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['options']);
    }

    public function test_number_validation_bounds_are_checked(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'age',
            'label' => 'Age',
            'type' => 'number',
            'validation' => [
                'min' => 10,
                'max' => 5,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min']);
    }

    public function test_the_last_field_of_a_service_cannot_be_deleted(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('full_name')]);
        $field = $service->currentFormVersion->fields->firstOrFail();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$field->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('service_form_fields', ['id' => $field->id]);
    }

    public function test_fields_can_be_reordered_deterministically(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('student_number'),
        ]);

        $fields = $service->currentFormVersion->fields;
        $first = $fields->firstWhere('key', 'full_name');
        $second = $fields->firstWhere('key', 'student_number');

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/reorder', [
                'field_ids' => [$second->id, $first->id],
            ])
            ->assertOk()
            ->assertJsonPath('version_number', 1)
            ->assertJsonPath('fields.0.key', 'student_number')
            ->assertJsonPath('fields.1.key', 'full_name');
    }

    public function test_reorder_requires_every_current_field_exactly_once(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('student_number'),
        ]);

        $first = $service->currentFormVersion->fields->firstOrFail();

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/reorder', [
                'field_ids' => [$first->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['field_ids']);
    }

    public function test_field_keys_are_unique_within_the_current_form(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [$this->fieldDefinition('full_name')]);
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'full_name',
            'label' => 'Another name',
            'type' => 'text',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['key']);
    }

    public function test_a_field_from_another_service_is_not_editable(): void
    {
        $admin = $this->createAdmin();
        $first = $this->createServiceWithForm([], [$this->fieldDefinition('full_name')]);
        $second = $this->createServiceWithForm([], [$this->fieldDefinition('student_number')]);
        $foreignField = $first->currentFormVersion->fields->firstOrFail();

        $this->actingAs($admin)
            ->getJson('/api/admin/services/'.$second->id.'/fields/'.$foreignField->id)
            ->assertNotFound();
    }

    public function test_public_form_returns_ordered_fields_for_active_services_only(): void
    {
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('student_number'),
        ]);

        $this->getJson('/api/services/'.$service->id.'/form')
            ->assertOk()
            ->assertJsonPath('service.id', $service->id)
            ->assertJsonPath('version_number', 1)
            ->assertJsonPath('fields.0.key', 'full_name')
            ->assertJsonPath('fields.1.key', 'student_number');

        $inactive = $this->createServiceWithForm(['is_active' => false]);
        $this->getJson('/api/services/'.$inactive->id.'/form')->assertNotFound();

        // A legacy active service that was created before the form builder
        // existed has no form to submit.
        $legacy = $this->createService();
        $this->getJson('/api/services/'.$legacy->id.'/form')->assertNotFound();
    }

    public function test_all_seven_supported_field_types_can_be_created(): void
    {
        $admin = $this->createAdmin();
        $category = $this->createCategory();
        $this->actingAs($admin);

        $response = $this->postJson('/api/admin/services', [
            'title' => 'All field types',
            'category_ids' => [$category->id],
            'fields' => [
                $this->fieldDefinition('full_name', [
                    'validation' => ['min_length' => 2, 'max_length' => 100],
                ]),
                $this->fieldDefinition('notes', [
                    'type' => 'textarea',
                    'validation' => ['max_length' => 1000],
                ]),
                $this->fieldDefinition('age', [
                    'type' => 'number',
                    'validation' => ['min' => 1, 'max' => 120],
                ]),
                $this->fieldDefinition('gender', [
                    'type' => 'select',
                    'options' => [
                        ['value' => 'male', 'label' => 'Male'],
                        ['value' => 'female', 'label' => 'Female'],
                    ],
                ]),
                $this->fieldDefinition('interests', [
                    'type' => 'checkbox',
                    'options' => [
                        ['value' => 'books', 'label' => 'Books'],
                        ['value' => 'music', 'label' => 'Music'],
                    ],
                    'validation' => ['min_selections' => 1, 'max_selections' => 2],
                ]),
                $this->fieldDefinition('contact_method', [
                    'type' => 'radio',
                    'options' => [
                        ['value' => 'phone', 'label' => 'Phone'],
                        ['value' => 'sms', 'label' => 'SMS'],
                    ],
                ]),
                $this->fieldDefinition('documents', [
                    'type' => 'file',
                    'validation' => [
                        'allowed_mimes' => ['jpg', 'png', 'pdf'],
                        'min_files' => 1,
                        'max_files' => 3,
                        'max_size_mb' => 2,
                    ],
                ]),
            ],
        ]);

        $response->assertCreated()
            ->assertJsonCount(7, 'current_form.fields')
            ->assertJsonPath('current_form.fields.0.type', 'text')
            ->assertJsonPath('current_form.fields.1.type', 'textarea')
            ->assertJsonPath('current_form.fields.2.type', 'number')
            ->assertJsonPath('current_form.fields.3.type', 'select')
            ->assertJsonPath('current_form.fields.4.type', 'checkbox')
            ->assertJsonPath('current_form.fields.5.type', 'radio')
            ->assertJsonPath('current_form.fields.6.type', 'file')
            ->assertJsonPath('current_form.fields.6.validation.max_size_mb', 2)
            ->assertJsonPath('current_form.fields.6.validation.min_files', 1)
            ->assertJsonPath('current_form.fields.6.validation.max_files', 3);
    }

    public function test_checkbox_requires_consistent_min_and_max_selection_configuration(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $base = [
            'key' => 'interests',
            'label' => 'Interests',
            'type' => 'checkbox',
            'options' => [
                ['value' => 'books', 'label' => 'Books'],
                ['value' => 'music', 'label' => 'Music'],
            ],
        ];

        $this->postJson('/api/admin/services/'.$service->id.'/fields', $base)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['validation']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => ['min_selections' => 2, 'max_selections' => 1],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min_selections']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => ['min_selections' => 1, 'max_selections' => 3],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.max_selections']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => ['min_selections' => 1, 'max_selections' => 2],
        ])->assertCreated()
            ->assertJsonPath('validation.min_selections', 1)
            ->assertJsonPath('validation.max_selections', 2);
    }

    public function test_text_length_configuration_is_validated_and_normalized(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'code',
            'label' => 'Code',
            'type' => 'text',
            'validation' => ['min_length' => 10, 'max_length' => 5],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min_length']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'code',
            'label' => 'Code',
            'type' => 'text',
            'validation' => ['min_length' => '2', 'max_length' => '10'],
        ])->assertCreated()
            ->assertJsonPath('validation.min_length', 2)
            ->assertJsonPath('validation.max_length', 10);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'bio',
            'label' => 'Bio',
            'type' => 'textarea',
            'validation' => ['max_length' => 20001],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.max_length']);
    }

    public function test_text_length_boundaries_cover_min_max_and_the_default_submission_cap(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'too_long_min',
            'label' => 'Too long minimum',
            'type' => 'text',
            'validation' => ['min_length' => 20001],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min_length']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'textarea_too_long_min',
            'label' => 'Textarea too long minimum',
            'type' => 'textarea',
            'validation' => ['min_length' => 20001],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min_length']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'min_at_cap',
            'label' => 'Minimum at cap',
            'type' => 'text',
            'validation' => ['min_length' => 20000],
        ])->assertCreated()
            ->assertJsonPath('validation.min_length', 20000)
            ->assertJsonMissingPath('validation.max_length');

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'max_at_cap',
            'label' => 'Maximum at cap',
            'type' => 'textarea',
            'validation' => ['max_length' => 20000],
        ])->assertCreated()
            ->assertJsonPath('validation.max_length', 20000);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'max_over_cap',
            'label' => 'Maximum over cap',
            'type' => 'textarea',
            'validation' => ['max_length' => 20001],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.max_length']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'equal_bounds_at_cap',
            'label' => 'Equal bounds at cap',
            'type' => 'text',
            'validation' => ['min_length' => 20000, 'max_length' => 20000],
        ])->assertCreated()
            ->assertJsonPath('validation.min_length', 20000)
            ->assertJsonPath('validation.max_length', 20000);
    }

    public function test_unreasonable_file_counts_are_rejected_and_the_limit_is_configurable(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $base = [
            'label' => 'Documents',
            'type' => 'file',
            'validation' => [
                'allowed_mimes' => ['png'],
                'min_files' => 1,
                'max_files' => 21,
                'max_size_mb' => 1,
            ],
        ];

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'key' => 'documents_default_over_limit',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.max_files']);

        config(['service_submissions.limits.max_files_per_field' => 2]);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'key' => 'documents_config_over_limit',
            'validation' => [
                ...$base['validation'],
                'max_files' => 3,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.max_files']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'key' => 'documents_at_limit',
            'validation' => [
                ...$base['validation'],
                'max_files' => 2,
            ],
        ])->assertCreated()
            ->assertJsonPath('validation.max_files', 2);
    }

    public function test_file_configuration_requires_consistent_min_max_and_megabyte_size(): void
    {
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm();
        $this->actingAs($admin);

        $base = [
            'key' => 'documents',
            'label' => 'Documents',
            'type' => 'file',
            'is_required' => true,
        ];

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => [
                'allowed_mimes' => ['jpg', 'png'],
                'min_files' => 2,
                'max_files' => 1,
                'max_size_mb' => 1,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min_files']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => [
                'allowed_mimes' => ['jpg', 'png'],
                'min_files' => 0,
                'max_files' => 1,
                'max_size_mb' => 1,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.min_files']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => [
                'allowed_mimes' => ['jpg', 'png'],
                'min_files' => 1,
                'max_files' => 2,
                'max_size_mb' => 0,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['validation.max_size_mb']);

        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            ...$base,
            'validation' => [
                'allowed_mimes' => ['jpg', 'png'],
                'min_files' => 1,
                'max_files' => 2,
                'max_size_mb' => 2,
            ],
        ])->assertCreated()
            ->assertJsonPath('validation.max_size_mb', 2);
    }

    public function test_guests_and_non_admin_users_cannot_manage_form_fields(): void
    {
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
        ]);
        $field = $service->currentFormVersion->fields->firstOrFail();

        $this->getJson('/api/admin/services/'.$service->id.'/fields')->assertUnauthorized();
        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'student_number',
            'label' => 'Student number',
            'type' => 'text',
        ])->assertUnauthorized();
        $this->putJson('/api/admin/services/'.$service->id.'/fields/'.$field->id, [
            'label' => 'Tampered',
        ])->assertUnauthorized();
        $this->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$field->id)->assertUnauthorized();
        $this->putJson('/api/admin/services/'.$service->id.'/fields/reorder', [
            'field_ids' => [$field->id],
        ])->assertUnauthorized();

        $this->actingAs($user);
        $this->getJson('/api/admin/services/'.$service->id.'/fields')->assertForbidden();
        $this->postJson('/api/admin/services/'.$service->id.'/fields', [
            'key' => 'student_number',
            'label' => 'Student number',
            'type' => 'text',
        ])->assertForbidden();
        $this->putJson('/api/admin/services/'.$service->id.'/fields/'.$field->id, [
            'label' => 'Tampered',
        ])->assertForbidden();
        $this->patchJson('/api/admin/services/'.$service->id.'/fields/'.$field->id, [
            'label' => 'Tampered',
        ])->assertForbidden();
        $this->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$field->id)->assertForbidden();
        $this->putJson('/api/admin/services/'.$service->id.'/fields/reorder', [
            'field_ids' => [$field->id],
        ])->assertForbidden();

        $this->assertDatabaseHas('service_form_fields', [
            'id' => $field->id,
            'label' => 'Full name',
        ]);
        $this->assertDatabaseCount('service_form_fields', 1);
        $this->assertDatabaseHas('service_form_versions', [
            'id' => $field->form_version_id,
            'version_number' => 1,
        ]);
    }
}
