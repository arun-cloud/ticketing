<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Models\User;

class TokenController extends Controller
{
    /**
     * POST /api/auth/token
     * Body: { "email": "...", "password": "..." }
     *
     * Returns: { "token": "..." }
     */
    public function issue(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', (string) $data['email'])->first();
        if (!$user || !Hash::check((string) $data['password'], (string) $user->password)) {
            return response()->json(['error' => 'Invalid credentials.'], 401);
        }

        $tokenName = 'ticketing-api';
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'token' => $token,
            'tokenType' => 'Bearer',
        ]);
    }

    /**
     * GET /api/me (auth:sanctum)
     */
    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role ?? null,
            'department' => $user->department ?? null,
            'studentId' => $user->student_id ?? null,
        ]);
    }
}
