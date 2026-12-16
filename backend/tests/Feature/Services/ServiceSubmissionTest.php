<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServiceSubmission;
use App\Models\ServiceSubmissionFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\ApiTestCase;

class ServiceSubmissionTest extends ApiTestCase
{
    public function test_authenticated_user_can_submit_a_valid_form_with_a_private_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $user = $this->createUser();
        $service = $this->submissionService();

        $response = $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service));

        $response->assertCreated()
            ->assertJsonPath('service.id', $service->id)
            ->assertJsonPath('form_version.version_number', 1)
            ->assertJsonPath('fields.0.key', 'full_name')
            ->assertJsonPath('fields.0.value', 'Jane Doe')
            ->assertJsonPath('fields.1.key', 'age')
            ->assertJsonPath('fields.1.value', 21)
            ->assertJsonPath('fields.2.value', 'female')
            ->assertJsonPath('fields.3.value', ['books'])
            ->assertJsonPath('fields.4.key', 'national_id_image')
            ->assertJsonPath('fields.4.value', null)
            ->assertJsonPath('fields.4.files.0.original_name', 'id.png');

        $this->assertDatabaseCount('service_submissions', 1);
        $this->assertDatabaseCount('service_submission_files', 1);

        $storedFile = ServiceSubmissionFile::query()->firstOrFail();
        Storage::disk('local')->assertExists($storedFile->path);
        Storage::disk('public')->assertMissing($storedFile->path);

        $fileJson = $response->json('fields.4.files.0');
        $this->assertArrayNotHasKey('path', $fileJson);
        $this->assertArrayNotHasKey('disk', $fileJson);
    }

    public function test_guests_cannot_submit_a_form(): void
    {
        $service = $this->submissionService();

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $service->currentFormVersion->id,
            'answers' => ['full_name' => 'Jane Doe'],
        ])->assertUnauthorized();
    }

    public function test_inactive_and_archived_services_reject_new_submissions(): void
    {
        $user = $this->createUser();
        $inactive = $this->submissionService(['is_active' => false]);
        $archived = $this->submissionService();
        $archived->delete();

        $this->actingAs($user);

        $this->postJson('/api/services/'.$inactive->id.'/submissions', [
            'form_version_id' => $inactive->currentFormVersion->id,
            'answers' => ['full_name' => 'Jane'],
        ])->assertNotFound();

        $this->postJson('/api/services/'.$archived->id.'/submissions', [
            'form_version_id' => $archived->currentFormVersion->id,
            'answers' => ['full_name' => 'Jane'],
        ])->assertNotFound();
    }

    public function test_required_fields_and_required_files_are_enforced(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();
        $this->actingAs($user);

        $payload = $this->validPayload($service);
        unset($payload['answers']['full_name'], $payload['files']['national_id_image']);

        $this->post('/api/services/'.$service->id.'/submissions', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['answers.full_name', 'files.national_id_image']);
    }

    public function test_invalid_field_values_are_rejected(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();
        $this->actingAs($user);

        $payload = $this->validPayload($service);
        $payload['answers']['age'] = 10;
        $payload['answers']['gender'] = 'unknown';
        $payload['answers']['interests'] = ['unknown'];

        $this->post('/api/services/'.$service->id.'/submissions', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'answers.age',
                'answers.gender',
                'answers.interests',
            ]);
    }

    public function test_unknown_or_misplaced_field_identifiers_are_rejected(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();
        $this->actingAs($user);

        $payload = $this->validPayload($service);
        $payload['answers']['unknown_field'] = 'value';
        $payload['answers']['national_id_image'] = 'not allowed here';

        $this->post('/api/services/'.$service->id.'/submissions', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'answers.unknown_field',
                'answers.national_id_image',
            ]);

        $filePayload = $this->validPayload($service);
        $filePayload['files']['unknown_file'] = $this->fakePng('other.png');

        $this->post('/api/services/'.$service->id.'/submissions', $filePayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['files.unknown_file']);
    }

    public function test_a_stale_form_version_is_rejected_after_the_form_changes(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->submissionService();

        // A submission makes the version immutable, so the admin edit below
        // creates version 2 and leaves version 1 as history.
        $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertCreated();

        $oldVersion = $service->currentFormVersion()->firstOrFail();
        $field = $oldVersion->fields->firstOrFail();

        $this->actingAs($admin)
            ->putJson('/api/admin/services/'.$service->id.'/fields/'.$field->id, [
                'label' => 'Full legal name',
                'type' => 'text',
            ])->assertOk();

        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $oldVersion->id,
                'answers' => ['full_name' => 'Jane Doe', 'gender' => 'female'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['form_version_id']);
    }

    public function test_file_mime_type_and_size_are_validated_before_storage(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();
        $this->actingAs($user);

        $wrongType = $this->validPayload($service);
        $wrongType['files']['national_id_image'] = UploadedFile::fake()
            ->create('malware.exe', 10, 'application/x-msdownload');

        $this->post('/api/services/'.$service->id.'/submissions', $wrongType)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['files.national_id_image']);

        $tooLarge = $this->validPayload($service);
        $tooLarge['files']['national_id_image'] = UploadedFile::fake()
            ->create('large.png', 2048, 'image/png');

        $this->post('/api/services/'.$service->id.'/submissions', $tooLarge)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['files.national_id_image']);

        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('service_submission_files', 0);
    }

    public function test_users_can_only_view_their_own_submissions_but_admins_can_view_all(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $other = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->submissionService();

        $created = $this->actingAs($owner)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertCreated();

        $id = $created->json('id');

        $this->actingAs($owner)
            ->getJson('/api/me/service-submissions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($owner)
            ->getJson('/api/me/service-submissions/'.$id)
            ->assertOk()
            ->assertJsonPath('id', $id);

        $this->actingAs($other)
            ->getJson('/api/me/service-submissions/'.$id)
            ->assertForbidden();

        $this->actingAs($other)
            ->getJson('/api/me/service-submissions')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($admin)
            ->getJson('/api/admin/service-submissions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($admin)
            ->getJson('/api/admin/service-submissions/'.$id)
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('user.id', $owner->id);
    }

    public function test_optional_fields_can_be_omitted_and_multiple_submissions_are_allowed(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();

        $minimal = [
            'form_version_id' => $service->currentFormVersion->id,
            'answers' => [
                'full_name' => 'Jane Doe',
                'gender' => 'female',
            ],
            'files' => [
                'national_id_image' => $this->fakePng('id.png'),
            ],
        ];

        $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', $minimal)
            ->assertCreated()
            ->assertJsonPath('fields.1.value', null)
            ->assertJsonPath('fields.3.value', null);

        $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', $minimal)
            ->assertCreated();

        $this->assertDatabaseCount('service_submissions', 2);
        $this->assertSame(2, ServiceSubmission::query()->where('user_id', $user->id)->count());
    }

    public function test_form_version_id_is_required_and_must_exist_for_the_service(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();
        $this->actingAs($user);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'answers' => ['full_name' => 'Jane Doe', 'gender' => 'female'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['form_version_id']);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => 999999,
            'answers' => ['full_name' => 'Jane Doe', 'gender' => 'female'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['form_version_id']);
    }

    public function test_all_seven_field_types_are_validated_and_stored(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name', [
                'validation' => ['min_length' => 2, 'max_length' => 50],
            ]),
            $this->fieldDefinition('notes', [
                'type' => 'textarea',
                'validation' => ['max_length' => 100],
            ]),
            $this->fieldDefinition('age', [
                'type' => 'number',
                'validation' => ['min' => 18, 'max' => 60],
            ]),
            $this->fieldDefinition('gender', [
                'type' => 'select',
                'options' => [
                    ['value' => 'male', 'label' => 'Male'],
                    ['value' => 'female', 'label' => 'Female'],
                ],
            ]),
            $this->fieldDefinition('contact_method', [
                'type' => 'radio',
                'options' => [
                    ['value' => 'phone', 'label' => 'Phone'],
                    ['value' => 'sms', 'label' => 'SMS'],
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
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['jpg', 'png', 'pdf'],
                    'min_files' => 1,
                    'max_files' => 2,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);

        $version = $service->currentFormVersion()->firstOrFail();

        $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $version->id,
                'answers' => [
                    'full_name' => 'Jane Doe',
                    'notes' => 'A long form note.',
                    'age' => 30,
                    'gender' => 'female',
                    'contact_method' => 'sms',
                    'interests' => ['books', 'music'],
                ],
                'files' => [
                    'documents' => [$this->fakePng('document.png')],
                ],
            ])
            ->assertCreated()
            ->assertJsonCount(7, 'fields')
            ->assertJsonPath('fields.0.value', 'Jane Doe')
            ->assertJsonPath('fields.1.value', 'A long form note.')
            ->assertJsonPath('fields.2.value', 30)
            ->assertJsonPath('fields.3.value', 'female')
            ->assertJsonPath('fields.4.value', 'sms')
            ->assertJsonPath('fields.5.value', ['books', 'music'])
            ->assertJsonPath('fields.6.value', null)
            ->assertJsonPath('fields.6.files.0.original_name', 'document.png');
    }

    public function test_text_number_choice_and_multiple_select_constraints_are_enforced(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('code', [
                'validation' => ['min_length' => 5, 'max_length' => 8],
            ]),
            $this->fieldDefinition('essay', [
                'type' => 'textarea',
                'validation' => ['max_length' => 5],
            ]),
            $this->fieldDefinition('age', [
                'type' => 'number',
                'validation' => ['min' => 18, 'max' => 60],
            ]),
            $this->fieldDefinition('category', [
                'type' => 'select',
                'options' => [
                    ['value' => 'one', 'label' => 'One'],
                    ['value' => 'two', 'label' => 'Two'],
                ],
            ]),
            $this->fieldDefinition('contact_method', [
                'type' => 'radio',
                'options' => [
                    ['value' => 'phone', 'label' => 'Phone'],
                    ['value' => 'sms', 'label' => 'SMS'],
                ],
            ]),
            $this->fieldDefinition('interests', [
                'type' => 'checkbox',
                'options' => [
                    ['value' => 'a', 'label' => 'A'],
                    ['value' => 'b', 'label' => 'B'],
                    ['value' => 'c', 'label' => 'C'],
                    ['value' => 'd', 'label' => 'D'],
                ],
                'validation' => ['min_selections' => 2, 'max_selections' => 3],
            ]),
        ]);

        $version = $service->currentFormVersion()->firstOrFail();
        $this->actingAs($user);

        $invalid = [
            'form_version_id' => $version->id,
            'answers' => [
                'code' => 'abc',
                'essay' => '123456',
                'age' => 10,
                'category' => 'three',
                'contact_method' => 'fax',
                'interests' => ['a'],
            ],
        ];

        $this->postJson('/api/services/'.$service->id.'/submissions', $invalid)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'answers.code',
                'answers.essay',
                'answers.age',
                'answers.category',
                'answers.contact_method',
                'answers.interests',
            ]);

        $tooMany = [
            'form_version_id' => $version->id,
            'answers' => [
                'code' => 'abcde',
                'essay' => 'ok',
                'age' => 20,
                'category' => 'one',
                'contact_method' => 'phone',
                'interests' => ['a', 'b', 'c', 'd'],
            ],
        ];

        $this->postJson('/api/services/'.$service->id.'/submissions', $tooMany)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['answers.interests']);

        $duplicateSelection = $tooMany;
        $duplicateSelection['answers']['interests'] = ['a', 'a'];

        $this->postJson('/api/services/'.$service->id.'/submissions', $duplicateSelection)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['answers.interests']);

        $valid = $tooMany;
        $valid['answers']['interests'] = ['a', 'b'];

        $this->postJson('/api/services/'.$service->id.'/submissions', $valid)
            ->assertCreated();
    }

    public function test_multiple_files_can_be_uploaded_to_one_file_field(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['jpg', 'png', 'pdf'],
                    'min_files' => 2,
                    'max_files' => 3,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $response = $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $version->id,
                'files' => [
                    'documents' => [
                        $this->fakePng('front.png'),
                        $this->fakePng('back.png'),
                    ],
                ],
            ]);

        $response->assertCreated()
            ->assertJsonCount(2, 'fields.0.files')
            ->assertJsonPath('fields.0.files.0.original_name', 'front.png')
            ->assertJsonPath('fields.0.files.1.original_name', 'back.png');

        $this->assertDatabaseCount('service_submission_files', 2);
        $this->assertDatabaseCount('service_submission_answers', 1);

        $files = ServiceSubmissionFile::query()->get();
        $this->assertCount(2, $files);
        $this->assertCount(1, $files->pluck('field_id')->unique());
        $this->assertCount(1, $files->pluck('submission_id')->unique());

        foreach ($files as $file) {
            Storage::disk('local')->assertExists($file->path);
        }
    }

    public function test_file_count_limits_are_enforced(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 2,
                    'max_files' => 3,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $this->actingAs($user);

        $this->post('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
            'files' => [
                'documents' => [$this->fakePng('one.png')],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->post('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
            'files' => [
                'documents' => [
                    $this->fakePng('one.png'),
                    $this->fakePng('two.png'),
                    $this->fakePng('three.png'),
                    $this->fakePng('four.png'),
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('service_submission_files', 0);
    }

    public function test_optional_file_field_accepts_zero_files_but_enforces_minimum_when_files_are_supplied(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'is_required' => false,
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 2,
                    'max_files' => 3,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $this->actingAs($user);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
        ])->assertCreated()
            ->assertJsonPath('fields.0.value', null)
            ->assertJsonPath('fields.0.files', []);

        $this->post('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
            'files' => [
                'documents' => [$this->fakePng('one.png')],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->assertDatabaseCount('service_submissions', 1);
        $this->assertDatabaseCount('service_submission_files', 0);
    }

    public function test_invalid_file_input_shapes_are_rejected(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 2,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $this->actingAs($user);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
            'files' => ['documents' => 'not-an-upload'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'form_version_id' => $version->id,
            'files' => ['documents' => ['not-an-upload']],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->assertDatabaseCount('service_submissions', 0);
    }

    public function test_users_cannot_edit_submitted_answers(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();

        $created = $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertCreated();

        $this->actingAs($user)
            ->putJson('/api/me/service-submissions/'.$created->json('id'), [
                'answers' => ['full_name' => 'Changed Name'],
            ])
            ->assertStatus(405);

        $this->assertDatabaseHas('service_submission_answers', [
            'value' => json_encode('Jane Doe'),
        ]);
    }

    public function test_submission_files_are_downloadable_only_by_owner_or_admin(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $other = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 2,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $created = $this->actingAs($owner)
            ->post('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $version->id,
                'files' => [
                    'documents' => [$this->fakePng('id.png')],
                ],
            ])
            ->assertCreated();

        $submissionId = $created->json('id');
        $fileId = $created->json('fields.0.files.0.id');
        $downloadUrl = $created->json('fields.0.files.0.download_url');

        $this->assertStringContainsString('/api/me/service-submissions/'.$submissionId.'/files/'.$fileId, $downloadUrl);

        $this->actingAs($owner)
            ->get('/api/me/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertOk()
            ->assertDownload('id.png');

        $this->actingAs($other)
            ->get('/api/me/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertForbidden();

        $this->actingAs($admin)
            ->get('/api/admin/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertOk()
            ->assertDownload('id.png');

        // A file id from another submission must not be reachable by mixing
        // route parameters.
        $second = $this->actingAs($owner)
            ->post('/api/services/'.$service->id.'/submissions', [
                'form_version_id' => $version->id,
                'files' => [
                    'documents' => [$this->fakePng('second.png')],
                ],
            ])
            ->assertCreated();

        $this->actingAs($owner)
            ->get('/api/me/service-submissions/'.$submissionId.'/files/'.$second->json('fields.0.files.0.id'))
            ->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function submissionService(array $attributes = []): Service
    {
        return $this->createServiceWithForm($attributes, [
            $this->fieldDefinition('full_name', ['label' => 'Full name']),
            $this->fieldDefinition('age', [
                'type' => 'number',
                'is_required' => false,
                'validation' => ['min' => 18, 'max' => 99],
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
                'is_required' => false,
                'options' => [
                    ['value' => 'books', 'label' => 'Books'],
                    ['value' => 'music', 'label' => 'Music'],
                ],
                'validation' => [
                    'min_selections' => 1,
                    'max_selections' => 2,
                ],
            ]),
            $this->fieldDefinition('national_id_image', [
                'type' => 'file',
                'validation' => [
                    'max_size_mb' => 1,
                    'min_files' => 1,
                    'max_files' => 1,
                    'allowed_mimes' => ['jpg', 'png', 'pdf'],
                ],
            ]),
            $this->fieldDefinition('note', [
                'type' => 'textarea',
                'is_required' => false,
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(Service $service): array
    {
        return [
            'form_version_id' => $service->currentFormVersion->id,
            'answers' => [
                'full_name' => 'Jane Doe',
                'age' => 21,
                'gender' => 'female',
                'interests' => ['books'],
                'note' => 'Please process this request.',
            ],
            'files' => [
                'national_id_image' => $this->fakePng('id.png'),
            ],
        ];
    }
}
