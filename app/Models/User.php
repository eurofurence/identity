<?php

namespace App\Models;

use App\Notifications\PasswordResetQueuedNotification;
use App\Notifications\UpdateEmailNotification;
use App\Notifications\VerifyEmailQueuedNotification;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\TransientToken;
use Mtvs\EloquentHashids\HasHashid;
use Mtvs\EloquentHashids\HashidRouting;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\CausesActivity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    use CausesActivity;
    use HasApiTokens;
    use HasFactory;
    use HasHashid;
    use HashidRouting;
    use HasRoles;
    use LogsActivity;
    use Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'profile_photo_path',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'two_factor_recovery_codes',
        'two_factor_secret',
        'remember_token',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = [
        'hashid',
    ];

    public function inGroup(int $id): bool
    {
        return $this->groups()->where('id', $id)->exists();
    }

    public function isStaff(): bool
    {
        $staffGroup = Group::where('system_name', 'staff')->first();

        if (! $staffGroup) {
            return false;
        }

        return $this->inGroup($staffGroup->id);
    }

    public function sendEmailVerificationNotification(): void
    {
        activity()
            ->by($this)
            ->log('mail-verify-email');
        $this->notify(new VerifyEmailQueuedNotification());
    }

    public function sendPasswordResetNotification($token): void
    {
        activity()
            ->by($this)
            ->log('mail-password-reset');
        $this->notify(new PasswordResetQueuedNotification($token));
    }

    public function changeMail(string $newEmail)
    {
        $this->email = $newEmail;
        activity()
            ->by($this)
            ->log('mail-change-mail');

        Cache::put(
            'user:' . $this->hashid . ':newEmail',
            $newEmail,
            Carbon::now()->addMinutes(Config::get('auth.verification.expire', 60)));
        Notification::route('mail', $newEmail)
            ->notify(new UpdateEmailNotification($newEmail, $this->hashid));
    }

    public function groups()
    {
        return $this->belongsToMany(Group::class)
            ->using(GroupUser::class)
            ->withPivot(
                [
                    'level',
                    'title',
                ]
            );
    }

    public function twoFactors(): HasOne
    {
        return $this->hasOne(TwoFactor::class);
    }

    public function resetTwoFactorAuth()
    {
        $this->twoFactors()->delete();
    }

    /**
     * Scopes that may be used in place of another one.
     * Hydra advertises "groups.write" while the policies ask for "groups.update".
     */
    private const SCOPE_ALIASES = [
        'groups.update' => ['groups.write'],
    ];

    /**
     * Whether the OAuth2 access token of the current request (introspected by the "api" guard) carries the scope.
     */
    public function appCan(string $scope)
    {
        $granted = Auth::guard('api')->getScopes();

        foreach ([$scope, ...(self::SCOPE_ALIASES[$scope] ?? [])] as $candidate) {
            if (in_array($candidate, $granted, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sanctum resolves API users through the Hydra backed "api" guard and then attaches a
     * TransientToken, whose can() is always true. The scopes that were really granted live
     * on the guard, so ask it instead of the transient token.
     */
    public function tokenCan(string $ability): bool
    {
        $token = $this->currentAccessToken();

        if ($token === null || $token instanceof TransientToken) {
            return $this->appCan($ability);
        }

        return $token->can($ability) || collect(self::SCOPE_ALIASES[$ability] ?? [])->contains(fn ($alias) => $token->can($alias));
    }

    public function permCheck(string $ability)
    {
        $adminCheck = $this->can('admin.' . $ability);

        return $adminCheck || $this->scopeCheck($ability);
    }

    public function scopeCheck(string $ability)
    {
        if (Auth::guard('web')->check() || Auth::guard('staff')->check()) {
            return true;
        }

        return $this->tokenCan($ability);
    }

    public function canAccessPanel($panel): bool
    {
        return $this->hasRole('superadmin');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'email', 'profile_photo_path']);
    }

    public function getHashidsConnection(): string
    {
        return 'user';
    }
}
