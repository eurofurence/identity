<?php

namespace App\Http\Controllers\Profile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Notifications\EmailChangeRequestedNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redirect;

class UpdateProfileController extends Controller
{
    public function __invoke(UpdateProfileRequest $request)
    {
        $user = $request->user();
        // Use what was validated. get() prefers the query string, the validator the body.
        $name = $request->validated('name');
        $email = $request->validated('email');

        if ($user->name !== $name) {
            activity()->by($user)->log('name.change');
            $user->update(['name' => $name]);
        }

        if ($user->email !== $email) {

            $done = RateLimiter::attempt(
                'emailVerify:' . $user->id,
                5,
                function () use ($user, $request, $email) {
                    $this->validate($request, ['unique:users,email']);
                    activity()->by($user)->log('mail.change-email');
                    // Tell the current address, so a change the owner did not request does not go unnoticed.
                    // Addressed explicitly: a queued notification to the user would go to whatever address is stored when it is sent.
                    Notification::route('mail', $user->email)->notify(new EmailChangeRequestedNotification($email));
                    $user->changeMail($email);

                    return Redirect::route('settings.profile')->with('message', 'emailVerify');
                },
                900
            );
            if (! $done) {
                return Redirect::route('settings.profile')->with('message', 'emailTooMany');
            }
        }

        return Redirect::route('settings.profile');
    }
}
