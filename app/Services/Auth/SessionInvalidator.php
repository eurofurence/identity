<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Hydra\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Signs a user out everywhere, for use after the credentials changed.
 */
class SessionInvalidator
{
    /**
     * @param  string|null  $exceptSessionId  browser session to keep, usually the one that made the change
     */
    public function invalidate(User $user, ?string $exceptSessionId = null): void
    {
        // A requested email change that is not confirmed yet must not outlive the old credentials.
        Cache::forget('user:' . $user->hashid . ':newEmail');
        // Same for a TOTP secret that was shown but not confirmed yet.
        Cache::forget('user-' . $user->id . '-two-factor-user-cache');

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->when($exceptSessionId, fn ($query) => $query->where('id', '!=', $exceptSessionId))
                ->delete();
        }

        try {
            if (! (new Client())->invalidateAllSessions($user->hashid)) {
                Log::error('Could not invalidate Hydra sessions after credential change', ['user' => $user->hashid]);
            }
        } catch (Throwable $e) {
            // Do not fail the password change itself, but make the failure visible.
            Log::error('Could not invalidate Hydra sessions after credential change: ' . $e->getMessage(), ['user' => $user->hashid]);
        }
    }
}
