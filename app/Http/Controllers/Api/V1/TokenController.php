<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Sanctum token issuance for the v1 API: `POST /tokens` exchanges an
 * email + password for a Bearer token (the dashboard's JS does not use
 * this — same-origin browser calls authenticate with the session cookie
 * via Sanctum's stateful middleware instead). `DELETE /tokens` revokes
 * the token the request authenticated with.
 *
 * The plain-text token is returned exactly once, at creation; store it
 * — it cannot be retrieved again.
 */
class TokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();
        if (! $user instanceof User || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['detail' => 'Invalid credentials.'], 401);
        }

        $token = $user->createToken($validated['name'] ?? 'geovis-api');

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['revoked' => true]);
    }
}
