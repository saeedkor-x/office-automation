<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateUserPasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserAccountDeleter;
use App\Services\UserSessionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', User::class);

        return UserResource::collection(
            User::query()->orderBy('id')->paginate(15)
        );
    }

    public function show(User $user): UserResource
    {
        $this->authorize('view', $user);

        return new UserResource($user);
    }

    public function deactivate(User $user, UserSessionManager $sessions): UserResource
    {
        $this->authorize('deactivate', $user);

        // Fail before the transaction when sessions cannot be invalidated on
        // the same connection as the user update.
        $sessions->ensureDatabaseSessionConfiguration();

        DB::transaction(function () use ($user, $sessions): void {
            $user->is_active = false;
            $user->save();

            $sessions->invalidateAll($user);
        });

        return new UserResource($user);
    }

    public function activate(User $user): UserResource
    {
        $this->authorize('activate', $user);

        $user->is_active = true;
        $user->save();

        return new UserResource($user);
    }

    public function destroy(User $user, UserAccountDeleter $deleter, UserSessionManager $sessions): JsonResponse
    {
        $this->authorize('delete', $user);

        // Account deletion also removes session rows, so the same connection
        // invariant must hold before anything is deleted.
        $sessions->ensureDatabaseSessionConfiguration();

        $deleter->delete($user);

        return response()->json([
            'message' => 'User deleted.',
        ]);
    }

    public function resetPassword(
        UpdateUserPasswordRequest $request,
        User $user,
        UserSessionManager $sessions,
    ): JsonResponse {
        $this->authorize('resetPassword', $user);

        // Check the configuration before changing anything so an unsupported
        // driver or split session connection cannot leave a new password
        // alongside still-valid sessions.
        $sessions->ensureDatabaseSessionConfiguration();

        DB::transaction(function () use ($user, $request, $sessions): void {
            $user->password = $request->validated()['password'];
            $user->save();

            $sessions->invalidateAll($user);
        });

        if ($user->is($request->user())) {
            $sessions->logoutCurrent($request);
        }

        return response()->json([
            'message' => 'User password updated.',
        ]);
    }
}
