<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Http\Requests\Profile\DeleteAccountRequest;
use App\Http\Requests\Profile\UpdateNameRequest;
use App\Http\Requests\Profile\UpdatePhoneRequest;
use App\Http\Resources\UserResource;
use App\Services\UserAccountDeleter;
use App\Services\UserSessionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProfileController extends Controller
{
    public function updateName(UpdateNameRequest $request): UserResource
    {
        $user = $request->user();
        $user->name = $request->validated()['name'];
        $user->save();

        return new UserResource($user);
    }

    public function updatePhone(UpdatePhoneRequest $request): UserResource
    {
        $user = $request->user();
        $user->phone = $request->validated()['phone'];
        $user->save();

        return new UserResource($user);
    }

    public function changePassword(ChangePasswordRequest $request, UserSessionManager $sessions): JsonResponse
    {
        $user = $request->user();

        // Check the configuration before changing anything so an unsupported
        // driver or split session connection cannot leave a new password
        // alongside still-valid sessions.
        $sessions->ensureDatabaseSessionConfiguration();

        DB::transaction(function () use ($user, $request, $sessions): void {
            $user->password = $request->validated()['password'];
            $user->save();

            $sessions->invalidateAll($user);
        });

        $sessions->logoutCurrent($request);

        return response()->json([
            'message' => 'Password changed. Please log in again.',
        ]);
    }

    public function destroy(
        DeleteAccountRequest $request,
        UserSessionManager $sessions,
        UserAccountDeleter $deleter,
    ): JsonResponse {
        $user = $request->user();

        // The application must always keep exactly one administrator. The
        // administrator account cannot be deleted through the profile flow.
        if ($user->isAdmin()) {
            abort(403, 'The administrator account cannot be deleted.');
        }

        $sessions->ensureDatabaseSessionConfiguration();
        $deleter->delete($user);
        $sessions->logoutCurrent($request);

        return response()->json([
            'message' => 'Account deleted.',
        ]);
    }
}
