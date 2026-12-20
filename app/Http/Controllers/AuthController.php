<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateUserRequest;
use App\Http\Requests\LoginUserRequest;
use App\Http\Resources\UserResource;
use App\Http\Services\AuthService;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService
    ) {}

    /**
     * @response array{user: \App\Models\User, token: string}
     */
    public function login(LoginUserRequest $request)
    {
        return response()->json(
            $this->authService->loginUser(
                $request->validated()), 200
        );
    }

    /**
     * @response array{user: \App\Models\User, token: string}
     */
    public function refresh()
    {
        return response()->json($this->authService->refresh(), 200);
    }

    public function logout()
    {
        $this->authService->logout();

        return response()->json([
            'message' => 'Successfully logged out',
        ], 200);
    }

    public function createUser(CreateUserRequest $request): UserResource
    {
        return UserResource::make($this->authService->registerUser($request->validated()));
    }

    public function me(): UserResource
    {
        return UserResource::make($this->authService->me());
    }
}
