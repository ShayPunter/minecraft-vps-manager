<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Models\PasswordLink;
use App\Models\User;
use App\Support\PasswordHint;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page behind a one-time password link (#6768): whoever has it chooses the account's
 * password. Opening it changes nothing, so a chat app's preview can't use it up.
 */
class PasswordLinkController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request, string $token): Response
    {
        $link = PasswordLink::findUsable($token);
        $actor = $request->user();

        $response = Inertia::render('auth/PasswordLink', [
            'token' => $token,
            // Null = the link doesn't work (any more). The page doesn't say why.
            'account' => $link === null ? null : ['name' => $link->user->name, 'email' => $link->user->email],
            'signedInAs' => $link !== null && $actor instanceof User && ! $actor->is($link->user) ? $actor->email : null,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'passwordHint' => PasswordHint::text(),
        ])->toResponse($request);

        // The token is in the URL: keep it out of Referer headers and search engines.
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $link = PasswordLink::findUsable($token);

        // The page then says that the link doesn't work.
        if ($link === null) {
            return to_route('password-link.show', $token);
        }

        /** @var array{password: string} $data */
        $data = $request->validate(['password' => $this->passwordRules()]);
        $user = $link->user;

        $saved = DB::transaction(function () use ($link, $user, $data): bool {
            if (! $link->consume()) {
                return false;
            }

            $user->password = $data['password'];
            $user->setRememberToken(Str::random(60));
            $user->save();

            return true;
        });

        if (! $saved) {
            return to_route('password-link.show', $token);
        }

        SecurityLog::write('password.set-with-link', ['account' => $user->id]);

        // Whoever was logged in here (an admin trying the link) leaves first.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        // The link stands in for the password only, never for the second factor.
        if ($user->hasEnabledTwoFactorAuthentication()) {
            return to_route('login')->with('status', 'Password saved. Log in with it.');
        }

        Auth::guard('web')->login($user);

        return to_route('dashboard');
    }
}
