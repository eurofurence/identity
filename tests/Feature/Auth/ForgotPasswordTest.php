<?php

use App\Models\User;
use App\Notifications\PasswordResetQueuedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\post;

uses(RefreshDatabase::class);

test('forgot password answers the same for known and unknown addresses', function () {
    Notification::fake();
    $user = User::factory()->create();

    $known = post(route('auth.forgot-password.store'), ['email' => $user->email]);
    $unknown = post(route('auth.forgot-password.store'), ['email' => 'nobody@example.org']);

    $known->assertOk()->assertSessionHasNoErrors();
    $unknown->assertOk()->assertSessionHasNoErrors();
    $known->assertInertia(fn ($page) => $page->component('Auth/ForgotPassword')->has('status'));
    $unknown->assertInertia(fn ($page) => $page->component('Auth/ForgotPassword')->has('status'));

    Notification::assertSentToTimes($user, PasswordResetQueuedNotification::class, 1);
    Notification::assertCount(1);
});

test('password reset answers the same for an unknown address and a wrong token', function () {
    $user = User::factory()->create();
    $payload = ['token' => 'not-a-token', 'password' => 'Another-pw-2x', 'password_confirmation' => 'Another-pw-2x'];

    $known = $this->from('/auth/password-reset')->post(route('auth.password-reset.store'), $payload + ['email' => $user->email]);
    $unknown = $this->from('/auth/password-reset')->post(route('auth.password-reset.store'), $payload + ['email' => 'nobody@example.org']);

    $known->assertSessionHasErrors(['email' => __('passwords.token')]);
    $unknown->assertSessionHasErrors(['email' => __('passwords.token')]);
});
