<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\PasswordResetRequest;
use App\Services\Auth\SessionInvalidator;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Password;
use Str;

class PasswordResetController extends Controller
{
    public function view(Request $request)
    {
        return Inertia::render('Auth/ResetPassword', $request->only(['email', 'token']));
    }

    public function store(PasswordResetRequest $request)
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));

                $user->save();

                event(new PasswordReset($user));
                (new SessionInvalidator())->invalidate($user);
            }
        );

        if ($status === Password::INVALID_USER) {
            // Do not tell whether the address has an account.
            $status = Password::INVALID_TOKEN;
        }

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('auth.login.view')->with('status', __($status))
            : back()->withErrors(['email' => [__($status)]]);
    }
}
