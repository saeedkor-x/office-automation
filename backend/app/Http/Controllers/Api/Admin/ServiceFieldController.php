<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceField\ReorderServiceFieldsRequest;
use App\Http\Requests\ServiceField\StoreServiceFieldRequest;
use App\Http\Requests\ServiceField\UpdateServiceFieldRequest;
use App\Http\Resources\ServiceFormFieldResource;
use App\Http\Resources\ServiceFormVersionResource;
use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Services\ServiceFormManager;
use Illuminate\Http\JsonResponse;

final class ServiceFieldController extends Controller
{
    public function index(Service $service, ServiceFormManager $forms): JsonResponse
    {
        $version = $this->currentVersionOrFail($service, $forms);
        $version->load('fields');

        return response()->json(new ServiceFormVersionResource($version));
    }

    public function store(
        StoreServiceFieldRequest $request,
        Service $service,
        ServiceFormManager $forms,
    ): JsonResponse {
        $field = $forms->addField($service, $request->validated());
        $field->load('formVersion');

        return (new ServiceFormFieldResource($field))
            ->response()
            ->setStatusCode(201);
    }

    public function show(
        Service $service,
        ServiceFormField $field,
        ServiceFormManager $forms,
    ): ServiceFormFieldResource {
        $this->assertFieldIsEditable($service, $field, $forms);
        $field->load('formVersion');

        return new ServiceFormFieldResource($field);
    }

    public function update(
        UpdateServiceFieldRequest $request,
        Service $service,
        ServiceFormField $field,
        ServiceFormManager $forms,
    ): ServiceFormFieldResource {
        $this->assertFieldIsEditable($service, $field, $forms);
        $field = $forms->updateField($service, $field, $request->validated());
        $field->load('formVersion');

        return new ServiceFormFieldResource($field);
    }

    public function destroy(
        Service $service,
        ServiceFormField $field,
        ServiceFormManager $forms,
    ): JsonResponse {
        $this->assertFieldIsEditable($service, $field, $forms);
        $forms->deleteField($service, $field);

        return response()->json([
            'message' => 'Field deleted.',
        ]);
    }

    public function reorder(
        ReorderServiceFieldsRequest $request,
        Service $service,
        ServiceFormManager $forms,
    ): JsonResponse {
        $current = $this->currentVersionOrFail($service, $forms);
        $fieldsById = $current->fields()->get()->keyBy('id');

        $keys = array_map(
            fn (int $id): string => $fieldsById->get($id)->key,
            array_map('intval', $request->validated('field_ids'))
        );

        $reordered = $forms->reorderFields($service, $keys);
        $version = ServiceFormVersion::query()
            ->with('fields')
            ->findOrFail($reordered->first()->form_version_id);

        return response()->json(new ServiceFormVersionResource($version));
    }

    private function currentVersionOrFail(Service $service, ServiceFormManager $forms): ServiceFormVersion
    {
        $version = $forms->currentVersion($service);

        abort_if($version === null, 404, 'This service does not have a form yet.');

        return $version;
    }

    private function assertFieldIsEditable(
        Service $service,
        ServiceFormField $field,
        ServiceFormManager $forms,
    ): void {
        $current = $this->currentVersionOrFail($service, $forms);

        // A field from an older version is history, not an editable record.
        abort_unless($field->form_version_id === $current->id, 404);
    }
}
