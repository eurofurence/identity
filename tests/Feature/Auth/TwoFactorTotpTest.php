<?php

use App\Enums\TwoFactorTypeEnum;
use App\Models\TwoFactor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use RobThree\Auth\TwoFactorAuth;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::fake(['*' => Http::response(['redirect_to' => 'https://success.com'])]);
    $this->user = User::factory()->create();
    $this->secret = (new TwoFactorAuth())->createSecret();
    TwoFactor::create(['user_id' => $this->user->id, 'type' => TwoFactorTypeEnum::TOTP, 'secret' => $this->secret]);
    $this->submit = fn (string $code) => postJson(
        URL::signedRoute('auth.two-factor.submit', ['login_challenge' => 'test', 'user' => $this->user->hashid]),
        ['login_challenge' => 'test', 'user' => $this->user->hashid, 'code' => $code, 'method' => 'totp'],
        ['X-Inertia' => 'true'],
    );
});

test('a valid TOTP code completes the login', function () {
    ($this->submit)((new TwoFactorAuth())->getCode($this->secret))
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://success.com');
});

test('a TOTP code cannot be used twice', function () {
    $code = (new TwoFactorAuth())->getCode($this->secret);

    ($this->submit)($code)->assertStatus(409);
    ($this->submit)($code)->assertJsonValidationErrorFor('code');
});

test('an older TOTP code is refused after a newer one was used', function () {
    $tfa = new TwoFactorAuth();

    ($this->submit)($tfa->getCode($this->secret))->assertStatus(409);
    ($this->submit)($tfa->getCode($this->secret, time() - 30))->assertJsonValidationErrorFor('code');
});

test('a wrong TOTP code is refused', function () {
    $code = (new TwoFactorAuth())->getCode($this->secret);
    $wrong = str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);

    ($this->submit)($wrong)->assertJsonValidationErrorFor('code');
});
