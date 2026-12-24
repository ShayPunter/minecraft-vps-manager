<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Minecraft\InstallPlan;
use App\Models\Server;
use App\Models\User;
use App\Servers\ServerPresenter;
use App\Servers\StartRefused;
use App\Servers\UpdateRefused;
use App\Servers\VersionUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * A server's version updates (#6115): on the next start or now, cancel, and roll back.
 */
class VersionUpdateController extends Controller
{
    public function __construct(private readonly VersionUpdates $updates) {}

    public function store(Request $request, Server $server): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:40', 'regex:'.InstallPlan::VERSION_PATTERN],
            'when' => ['required', Rule::in(['next', 'now'])],
        ], [
            'version.required' => 'Pick a version to update to.',
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            if ($data['when'] === 'now') {
                $run = $this->updates->now($server, $data['version'], $user, $request->ip())->refresh();
                $failed = $run->ended_at !== null ? ServerPresenter::errorFor($run->error, $user) : null;

                Inertia::flash('toast', $failed !== null
                    ? ['type' => 'error', 'message' => "{$server->name} wasn't updated. {$failed}"]
                    : ['type' => 'success', 'message' => "Updating {$server->name} to {$data['version']}. Nobody can join until it's done."]);

                return back();
            }

            $this->updates->queue($server, $data['version']);
        } catch (UpdateRefused|StartRefused $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} updates to {$data['version']} on its next start."]);

        return back();
    }

    public function destroy(Server $server): RedirectResponse
    {
        try {
            $this->updates->cancel($server);
        } catch (UpdateRefused $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "The update of {$server->name} is cancelled."]);

        return back();
    }

    public function rollback(Server $server): RedirectResponse
    {
        try {
            $archive = $this->updates->rollback($server);
        } catch (UpdateRefused $e) {
            throw ValidationException::withMessages(['rollback' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} is back on {$server->software->label()} {$archive->minecraft_version}, with the world from before the update."]);

        return back();
    }

    /**
     * Fabric mods against a version, for the page's warning. Called with fetch(), so a refusal
     * is a 200 with `error` (a 4xx would be a console error).
     */
    public function mods(Request $request, Server $server): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:40', 'regex:'.InstallPlan::VERSION_PATTERN],
        ]);

        try {
            return response()->json($this->updates->mods($server, $data['version']));
        } catch (UpdateRefused $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    }
}
