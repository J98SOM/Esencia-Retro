<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\StoreUserRequest;
use App\Http\Requests\Auth\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ProteccionAdministradores;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    // El registro público (register) se eliminó: no tenía consumidores y permitía
    // crear cuentas sin autorización. Las cuentas se crean con store() (solo admin).

    /**
     * Login user
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        if (! Auth::attempt($credentials)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], 401);
        }

        $user = User::where('email', $credentials['email'])->first();

        // Denegación por defecto: sin rol reconocido no se emite token
        if ($user->rolNormalizado() === null) {
            Auth::guard('web')->logout();

            return response()->json([
                'message' => 'Tu usuario no tiene un rol autorizado. Contacta al administrador.',
            ], 403);
        }

        return response()->json([
            'message' => 'Login successful',
            'user' => new UserResource($user),
            'token' => $user->createToken('auth_token')->plainTextToken,
        ], 200);
    }

    /**
     * Get current authenticated user
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $user->loadMissing('role');
        }

        return response()->json([
            'user' => new UserResource($user),
        ], 200);
    }

    /**
     * Logout user
     */
    public function logout(Request $request): JsonResponse
    {
        // For TransientToken (SPA usage), no deletion needed
        // For PersonalAccessToken, delete it from database
        $token = $request->user()->currentAccessToken();

        if ($token) {
            try {
                if (method_exists($token, 'delete')) {
                    $token->delete();
                }
            } catch (\Throwable $e) {
                // Ignore any deletion errors for transient tokens
            }
        }

        if ($request->hasSession()) {
            $request->session()->forget('api_token');
        }

        return response()->json([
            'message' => 'Logged out successfully',
        ], 200);
    }

    /**
     * Create a new user (admin endpoint)
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = User::create([
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'password' => Hash::make($request->validated('password')),
            'role_id' => $request->validated('role_id'),
        ]);

        return response()->json([
            'message' => 'User created successfully',
            'user' => new UserResource($user),
        ], 201);
    }

    /**
     * Get all users
     */
    public function index(): JsonResponse
    {
        $users = User::with('role')
            ->select('id', 'name', 'email', 'role_id', 'created_at')
            ->get();

        return response()->json([
            'users' => UserResource::collection($users),
        ], 200);
    }

    /**
     * Get a specific user
     */
    public function show(User $user): JsonResponse
    {
        $user->load('role');

        return response()->json([
            'user' => new UserResource($user),
        ], 200);
    }

    /**
     * Update a user
     */
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();

        if (isset($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        $bloqueado = DB::transaction(function () use ($user, $data) {
            if (array_key_exists('role_id', $data) && ProteccionAdministradores::bloqueaCambioDeRol($user, $data['role_id'])) {
                return true;
            }
            $user->update($data);

            return false;
        });

        if ($bloqueado) {
            return response()->json(['message' => ProteccionAdministradores::MENSAJE], 422);
        }

        return response()->json([
            'message' => 'User updated successfully',
            'user' => new UserResource($user),
        ], 200);
    }

    /**
     * Delete a user
     */
    public function destroy(User $user): JsonResponse
    {
        $bloqueado = DB::transaction(function () use ($user) {
            if (ProteccionAdministradores::bloqueaEliminacion($user)) {
                return true;
            }
            $user->delete();

            return false;
        });

        if ($bloqueado) {
            return response()->json(['message' => ProteccionAdministradores::MENSAJE], 422);
        }

        return response()->json([
            'message' => 'User deleted successfully',
        ], 200);
    }
}
