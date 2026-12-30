<?php

namespace App\Http\Controllers\Profile\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePasswordRequest;
use App\Services\Auth\SessionInvalidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

class UpdatePasswordController extends Controller
{
    public function __invoke(UpdatePasswordRequest $request, SessionInvalidator $sessions)
    {
        $data = $request->validated();

        $request->user()->update(['password' => Hash::make($data['password'])]);
        // Whoever knew the old password must not stay signed in anywhere. Ending the Hydra sessions revokes the
        // tokens of this browser too, so sign it out now instead of letting it fail at the next token refresh.
        $sessions->invalidate($request->user());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Inertia::location(route('login.apps.redirect', ['app' => 'portal']));
    }
}
