<?php

namespace Tests\Feature\Profile;

use App\Notifications\EmailChangeRequestedNotification;
use App\Notifications\UpdateEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class UpdateEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_update_email()
    {
        Notification::fake();
        Mail::fake();

        Notification::assertNothingSent();

        $user = $this->makeAuthSession();
        $user->update(['password' => Hash::make('Current-pw-1')]);
        $oldMail = $user->email;
        $response = $this->postJson(route('settings.update-profile.update'), [
            'name' => 'validname',
            'email' => 'test2@email.de',
            'current_password' => 'Current-pw-1',
        ]);
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        Notification::assertSentTimes(UpdateEmailNotification::class, 1);
        // The current address is told about the request and stays in place until the new one is confirmed.
        Notification::assertSentOnDemand(EmailChangeRequestedNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $oldMail);
        $this->assertEquals($oldMail, $user->fresh()->email);
    }

    public function test_email_change_needs_current_password()
    {
        Notification::fake();

        $user = $this->makeAuthSession();
        $user->update(['password' => Hash::make('Current-pw-1')]);

        $this->postJson(route('settings.update-profile.update'), [
            'name' => 'validname',
            'email' => 'test2@email.de',
        ])->assertJsonValidationErrorFor('current_password');

        $this->postJson(route('settings.update-profile.update'), [
            'name' => 'validname',
            'email' => 'test2@email.de',
            'current_password' => 'not-the-password',
        ])->assertJsonValidationErrorFor('current_password');

        Notification::assertNothingSent();
    }

    public function test_name_change_does_not_need_password()
    {
        Notification::fake();

        $user = $this->makeAuthSession();

        $this->postJson(route('settings.update-profile.update'), [
            'name' => 'validname',
            'email' => $user->email,
        ])->assertRedirect();

        $this->assertEquals('validname', $user->fresh()->name);
        Notification::assertNothingSent();
    }

    public function test_email_in_query_string_does_not_skip_the_password()
    {
        Notification::fake();
        $user = $this->makeAuthSession();
        $oldMail = $user->email;

        $this->postJson(route('settings.update-profile.update', ['email' => 'query@example.org']), [
            'name' => 'validname',
            'email' => $oldMail,
        ]);

        Notification::assertNothingSent();
        $this->assertNull(Cache::get('user:' . $user->hashid . ':newEmail'));
        $this->assertEquals($oldMail, $user->fresh()->email);
    }

    public function test_leftover_password_is_ignored_when_email_is_unchanged()
    {
        $user = $this->makeAuthSession();

        $this->postJson(route('settings.update-profile.update'), [
            'name' => 'validname',
            'email' => $user->email,
            'current_password' => 'something-typed-earlier',
        ])->assertRedirect();

        $this->assertEquals('validname', $user->fresh()->name);
    }

    public function test_can_use_signed_route_to_update_email()
    {
        $user = $this->makeAuthSession();
        $oldMail = $user->email;

        $this->assertNotEquals($user->email, 'test2@email.de');
        Cache::put('user:' . $user->hashid . ':newEmail', 'test2@email.de');
        $response = $this->get(URL::signedRoute('settings.update-profile.email.update',
            [
                'id' => $user->hashid,
                'newEmail' => sha1('test2@email.de'),
            ]));

        $user->refresh();
        $response->assertInertia(fn ($page) => $page->component('Auth/VerifyEmailSuccess'));
        $response->assertSuccessful();
        $this->assertEquals('test2@email.de', $user->email);

    }

    public function test_signed_url_safe()
    {
        $this->makeAuthSession();
        $response = $this->get(route('settings.update-profile.email.update'));

        $response->assertForbidden();
    }
}
