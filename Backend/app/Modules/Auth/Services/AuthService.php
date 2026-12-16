<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AuthService
{
    /**
     * @param array{email:string, password:string} $data
     * @return array{token:string, tokenType:string}
     */
    public function issueToken(array $data): array
    {
        // Normalize email to lowercase to handle case-insensitive matching
        $email = \Illuminate\Support\Str::lower(trim((string) $data['email']));

        $user = User::query()
            ->where('email', $email)
            ->first();

        if (!$user || !Hash::check((string) $data['password'], (string) $user->password)) {
            // 401 + a machine-readable code so clients can show a proper, translated message.
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => 'Invalid credentials.',
                'code' => 'invalid_credentials',
            ], 401));
        }

        // SECURITY: suspended accounts cannot sign in (checked only after the password,
        // so the response doesn't reveal account status to someone guessing passwords).
        if ($user->isSuspended()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => 'This account has been suspended.',
                'code' => 'account_suspended',
            ], 403));
        }

        // Record the successful sign-in time. Written quietly so it doesn't touch
        // updated_at and can't break login if the column hasn't been migrated yet.
        try {
            $user->forceFill(['last_login_at' => now()]);
            $user->timestamps = false;
            $user->saveQuietly();
        } catch (\Throwable $e) {
            report($e);
        } finally {
            $user->timestamps = true;
        }

        $tokenName = 'ticketing-api';
        $token = $user->createToken($tokenName)->plainTextToken;

        return [
            'token' => $token,
            'tokenType' => 'Bearer',
        ];
    }

    // No self-registration: accounts are created only by an administrator
    // (POST /api/admin/users) or through the official student import.
}
