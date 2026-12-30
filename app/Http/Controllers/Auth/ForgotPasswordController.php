<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Password;

class ForgotPasswordController extends Controller
{
    public function __invoke(ForgotPasswordRequest $request)
    {
        $key = 'reset-passwords:' . $request->ip();
        // Throttle requests
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Too many attempts.']);
        }

        RateLimiter::hit($key);

        // Same answer whether or not the address belongs to an account, and the same work inside the
        // request: looking up the user and sending the mail happens after the response went out.
        $email = $request->get('email');
        app()->terminating(function () use ($email) {
            $user = User::whereEmail($email)->first();
            if ($user !== null) {
                Password::sendResetLink(['email' => $email]);
                activity()
                    ->byAnonymous()
                    ->on($user)
                    ->log('mail-reset-password');
            }
        });

        return Inertia::render('Auth/ForgotPassword', ['status' => __(Password::RESET_LINK_SENT)]);
    }
}
