<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\EmailChange;
use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The link sent to a new email address (#7179). It needs the account's own login: after a typo
 * the address is somebody else's, and the link alone must not hand them the account.
 */
class EmailChangeController extends Controller
{
    public function confirm(Request $request, string $token): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $confirmed = EmailChange::findUsable($user, $token)?->confirm() ?? false;

        if ($confirmed) {
            SecurityLog::write('email.changed', ['account' => $user->id]);
        }

        Inertia::flash('toast', $confirmed
            ? ['type' => 'success', 'message' => 'Your new email address is in use now. Log in with it from now on.']
            : ['type' => 'error', 'message' => "This link doesn't work. It was already used, it's too old, or it's for another account."]);

        return to_route('profile.edit');
    }

    public function destroy(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->emailChange()->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Your email address stays as it is.']);

        return to_route('profile.edit');
    }
}
