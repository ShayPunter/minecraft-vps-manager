<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\PasswordLink;
use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Users. Sign-up is off, so this is where every account is made.
 */
class UserController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', User::class);

        /** @var User $actor */
        $actor = $request->user();

        $users = User::query()
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'role_label' => $user->role->label(),
                'two_factor' => $user->two_factor_confirmed_at !== null,
                'awaiting_password' => $user->awaiting_password,
                'created_at' => $user->created_at?->toIso8601String(),
                'can_delete' => $actor->can('delete', $user),
            ]);

        return Inertia::render('admin/users/Index', [
            'users' => $users,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', User::class);

        return Inertia::render('admin/users/Create', [
            'roles' => Role::options(),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        /** @var array{name: string, email: string, role: string} $data */
        $data = $request->validated();

        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            // Nobody knows this one: the account's owner chooses theirs with the link (#6768).
            'password' => Str::random(64),
        ]);
        $user->awaiting_password = true;
        $user->role = Role::from($data['role']);
        // Admins vouch for the address; there's no sign-up mail to confirm it.
        $user->email_verified_at = now();
        $user->save();

        SecurityLog::write('user.created', ['account' => $user->id, 'new_role' => $user->role->value]);

        if ($user->isAdmin()) {
            SecurityLog::newAdmin($user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Created {$user->name}."]);

        return $this->withNewLink($user);
    }

    public function edit(Request $request, User $user): Response
    {
        Gate::authorize('update', $user);

        return Inertia::render('admin/users/Edit', [
            'editing' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'is_self' => $request->user()?->is($user) ?? false,
                'awaiting_password' => $user->awaiting_password,
                'link_expires_at' => $user->passwordLink()->where('expires_at', '>', now())->first()?->expires_at->toIso8601String(),
            ],
            'roles' => Role::options(),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        /** @var array{name: string, email: string, role: string} $data */
        $data = $request->validated();

        $before = $user->role;
        $user->name = $data['name'];
        $user->email = $data['email'];
        $user->role = Role::from($data['role']);
        $user->save();

        SecurityLog::write('user.changed', [
            'account' => $user->id,
            'old_role' => $before->value,
            'new_role' => $user->role->value,
            'new_email' => $user->wasChanged('email'),
        ]);

        if (SecurityLog::becameAdmin($before, $user)) {
            SecurityLog::newAdmin($user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Saved {$user->name}."]);

        return to_route('admin.users.index');
    }

    /**
     * A new one-time link to choose a password (#6768). The current password works until it's used.
     */
    public function passwordLink(User $user): RedirectResponse
    {
        Gate::authorize('makePasswordLink', $user);
        SecurityLog::write('user.password-link', ['account' => $user->id]);

        return $this->withNewLink($user);
    }

    public function destroy(User $user): RedirectResponse
    {
        Gate::authorize('delete', $user);

        $name = $user->name;
        $user->delete();
        SecurityLog::write('user.deleted', ['account' => $user->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Deleted {$name}."]);

        return to_route('admin.users.index');
    }

    /**
     * The link is only ever here: the database has a hash of it.
     */
    private function withNewLink(User $user): RedirectResponse
    {
        Inertia::flash('passwordLink', PasswordLink::issue($user));

        return to_route('admin.users.edit', $user);
    }
}
