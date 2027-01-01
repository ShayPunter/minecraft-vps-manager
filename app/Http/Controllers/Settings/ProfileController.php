<?php

namespace App\Http\Controllers\Settings;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\EmailChange;
use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            // An address that waits for its link to be opened (#7179).
            'newEmail' => $request->user()->emailChange()->where('expires_at', '>', now())->value('email'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->update($request->safe()->only('name'));

        // The address only changes once its link is opened (#7179).
        if ($request->changesEmail()) {
            SecurityLog::write('email.change-asked', ['account' => $user->id]);
            EmailChange::request($user, $request->validated('email'));
            Inertia::flash('toast', ['type' => 'success', 'message' => "Now open the link we're sending to {$request->validated('email')}."]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);
        }

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile. The last admin stays (#7199): nobody could manage servers, or
     * make an admin, without the command line.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        DB::transaction(function () use ($user): void {
            // Locked, so two admins who leave at the same moment can't both be "not the last".
            $admins = User::query()->where('role', Role::Admin)->orderBy('id')->lockForUpdate()->pluck('id');

            if ($user->isAdmin() && $admins->count() <= 1) {
                throw ValidationException::withMessages([
                    'password' => 'You\'re the only admin. Make someone else an admin first, under Admin → Users.',
                ]);
            }

            SecurityLog::write('user.deleted', ['account' => $user->id]);
            Auth::logout();

            $user->delete();
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }
}
