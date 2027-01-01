<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\ClientIp;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\NeutralPasswordResetLinkResponse;
use App\Http\Responses\NeutralPasswordResetResponse;
use App\Http\TooManyTries;
use App\Support\PasswordHint;
use App\Support\SecurityLog;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Card 7182: nothing on these pages says whether an address has an account.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
        $this->app->bind(FailedPasswordResetResponse::class, NeutralPasswordResetResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'passwordHint' => PasswordHint::text(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            // This runs before RefuseListInput, so a list (email[]=x) still gets here (#6362).
            $username = $request->input(Fortify::username());
            $account = Str::transliterate(Str::lower(is_string($username) ? $username : ''));

            return [
                Limit::perMinute(5)->by($account.'|'.ClientIp::key($request)),
                // Card 7182: from many addresses together. Only wrong tries count, and there are
                // enough of them that a stranger can't easily keep the owner out.
                Limit::perHour(TooManyTries::LOGIN_PER_HOUR)->by('account:'.$account)
                    ->after(fn (Response $response): bool => TooManyTries::wasRefused($response))
                    ->response(function () {
                        SecurityLog::write('login.too-many-tries');

                        return back(303)->withErrors([Fortify::username() => TooManyTries::ACCOUNT_MESSAGE]);
                    }),
            ];
        });
    }
}
