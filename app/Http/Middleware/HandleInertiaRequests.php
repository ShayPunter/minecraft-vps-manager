<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Forms get the first error of each field, except for a password: that one says everything
     * that's wrong with it, so nobody finds the rules one failure at a time (#6759).
     */
    public function resolveValidationErrors(Request $request)
    {
        $errors = parent::resolveValidationErrors($request);

        if (isset($errors->password)) {
            $all = $request->session()->get('errors')->getBag('default')->get('password');
            $errors->password = implode(' ', array_unique(Arr::flatten($all)));
        }

        return $errors;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                // Without relations: a controller that loaded one would otherwise send it to every page.
                'user' => $user?->withoutRelations(),
                'isAdmin' => $user instanceof User && $user->isAdmin(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
