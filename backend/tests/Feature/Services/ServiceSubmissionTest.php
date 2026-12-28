<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServiceSubmission;
use App\Models\ServiceSubmissionAnswer;
use App\Models\ServiceSubmissionFile;
use App\Models\User;
use App\Services\ServiceSubmissionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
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
            'delivery_method' => 'online',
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
            'delivery_method' => 'online',
            'form_version_id' => $inactive->currentFormVersion->id,
            'answers' => ['full_name' => 'Jane'],
        ])->assertNotFound();

        $this->postJson('/api/services/'.$archived->id.'/submissions', [
            'delivery_method' => 'online',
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
                'delivery_method' => 'online',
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

    public function test_optional_fields_can_be_omitted_and_resubmission_requires_the_previous_case_to_end(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->submissionService();

        $minimal = [
            'delivery_method' => 'online',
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

        $this->actingAs($user)->postJson('/api/services/'.$service->id.'/submissions', $minimal)->assertConflict()->assertJsonPath('code', 'OPEN_TICKET_EXISTS');
        $this->postJson('/api/me/tickets/'.$user->tickets()->firstOrFail()->id.'/cancel')->assertOk();
        $this->post('/api/services/'.$service->id.'/submissions', $minimal)->assertCreated();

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
            'delivery_method' => 'online',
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
                'delivery_method' => 'online',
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
            'delivery_method' => 'online',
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
            'delivery_method' => 'online',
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
                'delivery_method' => 'online',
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
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'files' => [
                'documents' => [$this->fakePng('one.png')],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->post('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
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
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
        ])->assertCreated()
            ->assertJsonPath('fields.0.value', null)
            ->assertJsonPath('fields.0.files', []);

        $this->post('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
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
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'files' => ['documents' => 'not-an-upload'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files.documents']);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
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
                'delivery_method' => 'online',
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
        $this->actingAs($owner)->postJson('/api/me/tickets/'.$owner->tickets()->firstOrFail()->id.'/cancel')->assertOk();
        $second = $this->actingAs($owner)
            ->post('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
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

    public function test_failed_submission_rolls_back_database_writes_and_removes_stored_files(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        ServiceSubmissionFile::creating(static function (): void {
            throw new RuntimeException('Simulated submission failure.');
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', [
                    'delivery_method' => 'online',
                    'form_version_id' => $version->id,
                    'files' => [
                        'documents' => [$this->fakePng('id.png')],
                    ],
                ]);

            $this->fail('Expected the simulated submission failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated submission failure.', $exception->getMessage());
        }

        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('service_submission_answers', 0);
        $this->assertDatabaseCount('service_submission_files', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_submission_file_remains_downloadable_after_service_is_archived(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $created = $this->actingAs($owner)
            ->post('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $version->id,
                'files' => [
                    'documents' => [$this->fakePng('id.png')],
                ],
            ])
            ->assertCreated();

        $submissionId = $created->json('id');
        $fileId = $created->json('fields.0.files.0.id');
        $storedFile = ServiceSubmissionFile::query()->findOrFail($fileId);

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id)
            ->assertOk();

        $this->assertDatabaseHas('service_submissions', ['id' => $submissionId]);
        $this->assertDatabaseHas('service_submission_files', ['id' => $fileId]);
        Storage::disk('local')->assertExists($storedFile->path);

        $this->actingAs($owner)
            ->get('/api/me/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertOk()
            ->assertDownload('id.png');

        $this->actingAs($admin)
            ->get('/api/admin/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertOk()
            ->assertDownload('id.png');
    }

    public function test_download_returns_not_found_when_physical_file_is_missing(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $admin = $this->createAdmin();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $created = $this->actingAs($owner)
            ->post('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $version->id,
                'files' => [
                    'documents' => [$this->fakePng('id.png')],
                ],
            ])
            ->assertCreated();

        $submissionId = $created->json('id');
        $fileId = $created->json('fields.0.files.0.id');
        $storedFile = ServiceSubmissionFile::query()->findOrFail($fileId);

        Storage::disk('local')->delete($storedFile->path);

        $this->actingAs($owner)
            ->get('/api/me/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertNotFound();

        $this->actingAs($admin)
            ->get('/api/admin/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertNotFound();

        $this->assertDatabaseHas('service_submission_files', ['id' => $fileId]);
    }

    public function test_guests_and_non_admin_users_cannot_access_admin_submission_endpoints(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $submission = app(ServiceSubmissionService::class)->submit(
            $owner,
            $service,
            $version,
            [],
            ['documents' => [$this->fakePng('id.png')]],
            'online',
        );
        $submissionId = $submission->id;
        $fileId = $submission->files->firstOrFail()->id;

        $this->getJson('/api/admin/service-submissions')->assertUnauthorized();
        $this->getJson('/api/admin/service-submissions/'.$submissionId)->assertUnauthorized();
        $this->getJson('/api/admin/service-submissions/'.$submissionId.'/files/'.$fileId)->assertUnauthorized();
        $this->getJson('/api/me/service-submissions/'.$submissionId.'/files/'.$fileId)->assertUnauthorized();

        $this->actingAs($owner)
            ->getJson('/api/admin/service-submissions')
            ->assertForbidden();
        $this->actingAs($owner)
            ->getJson('/api/admin/service-submissions/'.$submissionId)
            ->assertForbidden();
        $this->actingAs($owner)
            ->get('/api/admin/service-submissions/'.$submissionId.'/files/'.$fileId)
            ->assertForbidden();

        $this->assertDatabaseHas('service_submissions', ['id' => $submissionId]);
        $this->assertDatabaseHas('service_submission_files', ['id' => $fileId]);
    }

    public function test_numeric_answers_are_normalized_for_new_submissions_and_historical_values_are_preserved(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('age', [
                'type' => 'number',
                'is_required' => false,
                'validation' => ['min' => 18, 'max' => 99],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $field = $version->fields->firstOrFail();

        $created = $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $version->id,
                'answers' => ['age' => '21'],
            ])
            ->assertCreated()
            ->assertJsonPath('fields.0.value', 21);

        $this->assertDatabaseHas('service_submission_answers', [
            'submission_id' => $created->json('id'),
            'field_id' => $field->id,
            'value' => '21',
        ]);

        $this->postJson('/api/me/tickets/'.$created->json('ticket.id').'/cancel')->assertOk();
        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $version->id,
                'answers' => ['age' => '21.5'],
            ])
            ->assertCreated()
            ->assertJsonPath('fields.0.value', 21.5);

        $historical = ServiceSubmission::create([
            'service_id' => $service->id,
            'user_id' => $user->id,
            'form_version_id' => $version->id,
        ]);
        ServiceSubmissionAnswer::create([
            'submission_id' => $historical->id,
            'field_id' => $field->id,
            'value' => '21',
        ]);

        $this->actingAs($user)
            ->getJson('/api/me/service-submissions/'.$historical->id)
            ->assertOk()
            ->assertJsonPath('fields.0.value', '21');
    }

    public function test_text_answers_use_a_default_maximum_length_and_respect_configuration(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('notes', [
                'type' => 'text',
                'is_required' => false,
            ]),
            $this->fieldDefinition('short', [
                'type' => 'text',
                'is_required' => false,
                'validation' => ['max_length' => 5],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $this->actingAs($user);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'answers' => ['notes' => str_repeat('a', 20001)],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['answers.notes']);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'answers' => [
                'notes' => str_repeat('a', 20000),
                'short' => 'abcdef',
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['answers.short']);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'answers' => [
                'notes' => str_repeat('a', 20000),
                'short' => 'abcde',
            ],
        ])->assertCreated();

        $this->assertDatabaseCount('service_submissions', 1);
    }

    public function test_submission_is_rejected_when_the_last_active_category_is_deactivated(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $first = $this->createCategory(['title' => 'First']);
        $second = $this->createCategory(['title' => 'Second']);
        $service = $this->createServiceWithForm([
            'category_ids' => [$first->id, $second->id],
        ], [
            $this->fieldDefinition('full_name'),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $this->actingAs($admin)
            ->patchJson('/api/admin/categories/'.$first->id.'/status', [
                'is_active' => false,
            ])
            ->assertOk();

        $this->actingAs($user)
            ->postJson('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $version->id,
                'answers' => ['full_name' => 'Jane Doe'],
            ])
            ->assertCreated();

        $this->actingAs($admin)
            ->patchJson('/api/admin/categories/'.$second->id.'/status', [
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

        $this->assertDatabaseCount('service_submissions', 1);
    }

    public function test_text_field_with_a_minimum_at_the_submission_cap_is_submittable(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('essay', [
                'type' => 'textarea',
                'validation' => ['min_length' => 20000],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $this->actingAs($user);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'answers' => ['essay' => str_repeat('a', 19999)],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['answers.essay']);

        $this->postJson('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'answers' => ['essay' => str_repeat('a', 20000)],
        ])->assertCreated();

        $this->assertDatabaseCount('service_submissions', 1);
    }

    public function test_submission_endpoint_applies_a_configurable_per_user_rate_limit(): void
    {
        Storage::fake('local');
        config([
            'service_submissions.rate_limit.max_attempts' => 2,
            'service_submissions.rate_limit.decay_minutes' => 1,
        ]);

        $firstUser = $this->createUser();
        $secondUser = $this->createUser();
        $service = $this->submissionService();

        $this->actingAs($firstUser)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertCreated();
        $this->postJson('/api/me/tickets/'.$firstUser->tickets()->firstOrFail()->id.'/cancel')->assertOk();

        $this->actingAs($firstUser)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertCreated();

        $this->actingAs($firstUser)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many submission attempts. Please try again later.');

        $this->assertDatabaseCount('service_submissions', 2);

        // Only the submission endpoint is throttled, not the rest of the
        // authenticated submission read routes.
        $this->actingAs($firstUser)
            ->getJson('/api/me/service-submissions')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Another user has an independent bucket.
        $this->actingAs($secondUser)
            ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
            ->assertCreated();

        $this->assertDatabaseCount('service_submissions', 3);
    }

    public function test_total_files_per_submission_are_capped_while_multiple_files_remain_supported(): void
    {
        Storage::fake('local');
        config([
            'service_submissions.limits.max_files_per_field' => 2,
            'service_submissions.limits.max_files_per_submission' => 3,
        ]);

        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('first_documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 2,
                    'max_size_mb' => 1,
                ],
            ]),
            $this->fieldDefinition('second_documents', [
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

        $this->post('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'files' => [
                'first_documents' => [
                    $this->fakePng('first-1.png'),
                    $this->fakePng('first-2.png'),
                ],
                'second_documents' => [
                    $this->fakePng('second-1.png'),
                    $this->fakePng('second-2.png'),
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['files']);

        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('service_submission_files', 0);

        $this->post('/api/services/'.$service->id.'/submissions', [
            'delivery_method' => 'online',
            'form_version_id' => $version->id,
            'files' => [
                'first_documents' => [
                    $this->fakePng('first-1.png'),
                    $this->fakePng('first-2.png'),
                ],
                'second_documents' => [
                    $this->fakePng('second-1.png'),
                ],
            ],
        ])->assertCreated()
            ->assertJsonCount(2, 'fields.0.files')
            ->assertJsonCount(1, 'fields.1.files');

        $this->assertDatabaseCount('service_submissions', 1);
        $this->assertDatabaseCount('service_submission_files', 3);
    }

    public function test_submission_service_revalidates_answers_against_current_fields_after_an_in_place_edit(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('choice', [
                'type' => 'select',
                'options' => [
                    ['value' => 'a', 'label' => 'A'],
                    ['value' => 'b', 'label' => 'B'],
                ],
            ]),
            $this->fieldDefinition('legacy_note', ['is_required' => false]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $fields = $version->fields()->get()->keyBy('key');

        // These answers passed validation against the pre-edit definition.
        $oldAnswers = [
            'full_name' => 'Jane Doe',
            'choice' => 'a',
            'legacy_note' => 'Old note',
        ];

        $this->actingAs($admin)
            ->patchJson('/api/admin/services/'.$service->id.'/fields/'.$fields['choice']->id, [
                'options' => [
                    ['value' => 'c', 'label' => 'C'],
                    ['value' => 'd', 'label' => 'D'],
                ],
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/services/'.$service->id.'/fields/'.$fields['legacy_note']->id)
            ->assertOk();

        $this->actingAs($admin)
            ->postJson('/api/admin/services/'.$service->id.'/fields', [
                'key' => 'student_number',
                'label' => 'Student number',
                'type' => 'text',
                'is_required' => true,
            ])
            ->assertCreated();

        $this->assertDatabaseCount('service_form_versions', 1);
        $this->assertSame($version->id, $service->fresh()->currentFormVersion->id);

        try {
            app(ServiceSubmissionService::class)->submit(
                $user,
                $service->fresh(),
                $version,
                $oldAnswers,
                [],
                'online',
            );

            $this->fail('Expected revalidation against the current form fields to reject stale answers.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            $this->assertArrayHasKey('answers.student_number', $errors);
            $this->assertArrayHasKey('answers.choice', $errors);
            $this->assertArrayHasKey('answers.legacy_note', $errors);
        }

        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('service_submission_answers', 0);
    }

    public function test_submission_service_rejects_stale_files_after_an_in_place_edit(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $service = $this->createServiceWithForm([], [
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $oldField = $version->fields()->firstOrFail();
        $oldFiles = ['documents' => [$this->fakePng('old-id.png')]];

        $this->actingAs($admin)
            ->patchJson('/api/admin/services/'.$service->id.'/fields/'.$oldField->id, [
                'type' => 'text',
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->postJson('/api/admin/services/'.$service->id.'/fields', [
                'key' => 'passport',
                'label' => 'Passport',
                'type' => 'file',
                'is_required' => true,
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ])
            ->assertCreated();

        $this->assertDatabaseCount('service_form_versions', 1);
        $this->assertSame($version->id, $service->fresh()->currentFormVersion->id);

        try {
            app(ServiceSubmissionService::class)->submit(
                $user,
                $service->fresh(),
                $version,
                [],
                $oldFiles,
                'online',
            );

            $this->fail('Expected revalidation against the current form fields to reject stale files.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            $this->assertArrayHasKey('files.documents', $errors);
            $this->assertArrayHasKey('files.passport', $errors);
        }

        $this->assertDatabaseCount('service_submissions', 0);
        $this->assertDatabaseCount('service_submission_answers', 0);
        $this->assertDatabaseCount('service_submission_files', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_user_with_zero_current_week_submissions_can_submit(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 30]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $service = $this->submissionService();

            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->assertSame(1, ServiceSubmission::query()->where('user_id', $user->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_user_with_29_current_week_submissions_can_create_the_30th(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 30]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $service = $this->submissionService();
            $this->seedSubmissions($user, $service, 29);

            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->assertSame(30, ServiceSubmission::query()->where('user_id', $user->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_user_with_30_current_week_submissions_is_rejected_with_a_clean_429(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 30]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $service = $this->submissionService();
            $this->seedSubmissions($user, $service, 30);

            $this->actingAs($user)
                ->postJson('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertStatus(429)
                ->assertExactJson([
                    'message' => 'You have reached the weekly limit of 30 service submissions. Please try again next week.',
                ]);

            $this->assertSame(30, ServiceSubmission::query()->where('user_id', $user->id)->count());
            $this->assertSame([], Storage::disk('local')->allFiles());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_weekly_limit_is_global_across_all_services(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 30]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $firstService = $this->submissionService();
            $secondService = $this->submissionService();
            $this->seedSubmissions($user, $firstService, 30);

            $this->actingAs($user)
                ->postJson('/api/services/'.$secondService->id.'/submissions', $this->validPayload($secondService))
                ->assertStatus(429)
                ->assertJsonPath(
                    'message',
                    'You have reached the weekly limit of 30 service submissions. Please try again next week.'
                );

            $this->assertSame(30, ServiceSubmission::query()->where('user_id', $user->id)->count());
            $this->assertSame(
                0,
                ServiceSubmission::query()->where('user_id', $user->id)->where('service_id', $secondService->id)->count()
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_another_user_can_submit_while_first_user_is_at_the_weekly_limit(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 30]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $limitedUser = $this->createUser();
            $otherUser = $this->createUser();
            $service = $this->submissionService();
            $this->seedSubmissions($limitedUser, $service, 30);

            $this->actingAs($limitedUser)
                ->postJson('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertStatus(429);

            $this->actingAs($otherUser)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->assertSame(30, ServiceSubmission::query()->where('user_id', $limitedUser->id)->count());
            $this->assertSame(1, ServiceSubmission::query()->where('user_id', $otherUser->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_validation_failures_do_not_consume_weekly_quota(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 1]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $service = $this->submissionService();
            $invalid = $this->validPayload($service);
            unset($invalid['answers']['full_name'], $invalid['files']['national_id_image']);

            $this->actingAs($user)
                ->postJson('/api/services/'.$service->id.'/submissions', $invalid)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['answers.full_name', 'files.national_id_image']);

            $this->assertSame(0, ServiceSubmission::query()->where('user_id', $user->id)->count());

            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->postJson('/api/me/tickets/'.$user->tickets()->firstOrFail()->id.'/cancel')->assertOk();
            $this->actingAs($user)
                ->postJson('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertStatus(429)
                ->assertJsonPath(
                    'message',
                    'You have reached the weekly limit of 1 service submission. Please try again next week.'
                );

            $this->assertSame(1, ServiceSubmission::query()->where('user_id', $user->id)->count());
            $this->assertCount(1, Storage::disk('local')->allFiles());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_failed_submission_transactions_do_not_consume_weekly_quota_or_leave_files(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 1]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        $shouldFail = true;
        ServiceSubmissionFile::creating(function () use (&$shouldFail): void {
            if ($shouldFail) {
                $shouldFail = false;

                throw new RuntimeException('Simulated submission failure.');
            }
        });

        try {
            $user = $this->createUser();
            $service = $this->submissionService();
            $this->withoutExceptionHandling();

            try {
                $this->actingAs($user)
                    ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service));

                $this->fail('Expected the simulated submission failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Simulated submission failure.', $exception->getMessage());
            }

            $this->assertSame(0, ServiceSubmission::query()->where('user_id', $user->id)->count());
            $this->assertSame(0, ServiceSubmissionFile::query()->count());
            $this->assertSame([], Storage::disk('local')->allFiles());

            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->assertSame(1, ServiceSubmission::query()->where('user_id', $user->id)->count());
            $this->assertSame(1, ServiceSubmissionFile::query()->count());
            $this->assertCount(1, Storage::disk('local')->allFiles());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_previous_week_submissions_do_not_count_toward_the_current_week_limit(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 1]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $service = $this->submissionService();
            $this->seedSubmission(
                $user,
                $service,
                CarbonImmutable::parse('2026-12-13 23:59:59', 'UTC')
            );

            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->assertSame(2, ServiceSubmission::query()->where('user_id', $user->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_weekly_limit_uses_monday_boundaries_in_the_configured_application_timezone(): void
    {
        Storage::fake('local');
        $originalTimezone = config('app.timezone');
        $originalPhpTimezone = date_default_timezone_get();
        config([
            'app.timezone' => 'Asia/Tehran',
            'service_submissions.weekly_limit' => 1,
        ]);
        date_default_timezone_set('Asia/Tehran');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 00:30:00', 'Asia/Tehran'));

        try {
            $service = $this->submissionService();
            $previousWeekUser = $this->createUser();
            $currentWeekUser = $this->createUser();
            $nextWeekUser = $this->createUser();

            // 23:59:59 on Sunday is outside the week; 00:00:00 on Monday is
            // inside. In UTC this instant is still Sunday evening, so using
            // the configured timezone is what makes these boundaries correct.
            // The following Monday 00:00:00 is exclusive and must not count.
            $this->seedSubmission(
                $previousWeekUser,
                $service,
                CarbonImmutable::parse('2026-12-20 23:59:59', 'Asia/Tehran')
            );
            $this->seedSubmission(
                $currentWeekUser,
                $service,
                CarbonImmutable::parse('2026-12-21 00:00:00', 'Asia/Tehran')
            );
            $this->seedSubmission(
                $nextWeekUser,
                $service,
                CarbonImmutable::parse('2026-12-28 00:00:00', 'Asia/Tehran')
            );

            $this->actingAs($previousWeekUser)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->actingAs($currentWeekUser)
                ->postJson('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertStatus(429)
                ->assertJsonPath(
                    'message',
                    'You have reached the weekly limit of 1 service submission. Please try again next week.'
                );

            $this->actingAs($nextWeekUser)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->assertSame(2, ServiceSubmission::query()->where('user_id', $previousWeekUser->id)->count());
            $this->assertSame(1, ServiceSubmission::query()->where('user_id', $currentWeekUser->id)->count());
            $this->assertSame(2, ServiceSubmission::query()->where('user_id', $nextWeekUser->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
            date_default_timezone_set($originalPhpTimezone);
            config(['app.timezone' => $originalTimezone]);
        }
    }

    public function test_weekly_limit_respects_the_configured_value(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 2]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $service = $this->submissionService();
            $this->seedSubmissions($user, $service, 1);

            $this->actingAs($user)
                ->post('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertCreated();

            $this->postJson('/api/me/tickets/'.$user->tickets()->firstOrFail()->id.'/cancel')->assertOk();
            $this->actingAs($user)
                ->postJson('/api/services/'.$service->id.'/submissions', $this->validPayload($service))
                ->assertStatus(429)
                ->assertJsonPath(
                    'message',
                    'You have reached the weekly limit of 2 service submissions. Please try again next week.'
                );

            $this->assertSame(2, ServiceSubmission::query()->where('user_id', $user->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_archiving_a_service_does_not_remove_its_submissions_from_the_weekly_quota(): void
    {
        Storage::fake('local');
        config(['service_submissions.weekly_limit' => 1]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));

        try {
            $user = $this->createUser();
            $firstService = $this->submissionService();
            $secondService = $this->submissionService();

            $this->actingAs($user)
                ->post('/api/services/'.$firstService->id.'/submissions', $this->validPayload($firstService))
                ->assertCreated();

            $firstService->delete();

            $this->actingAs($user)
                ->postJson('/api/services/'.$secondService->id.'/submissions', $this->validPayload($secondService))
                ->assertStatus(429);

            $this->assertSame(1, ServiceSubmission::query()->where('user_id', $user->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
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

    private function seedSubmissions(
        User $user,
        Service $service,
        int $count,
        ?CarbonImmutable $createdAt = null,
    ): void {
        for ($index = 0; $index < $count; $index++) {
            $this->seedSubmission($user, $service, $createdAt);
        }
    }

    private function seedSubmission(
        User $user,
        Service $service,
        ?CarbonImmutable $createdAt = null,
    ): ServiceSubmission {
        $createdAt ??= CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        $version = $service->currentFormVersion()->firstOrFail();

        $id = DB::table('service_submissions')->insertGetId([
            'service_id' => $service->id,
            'user_id' => $user->id,
            'form_version_id' => $version->id,
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $createdAt->format('Y-m-d H:i:s'),
        ]);

        return ServiceSubmission::query()->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(Service $service): array
    {
        return [
            'delivery_method' => 'online',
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
