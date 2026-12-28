<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\User;
use App\Servers\PackUpdates;
use App\Servers\ServerPresenter;
use App\Servers\StartRefused;
use App\Servers\UpdateRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Update a modpack server on its next start or now (#7095). VersionUpdateController cancels it
 * and rolls it back.
 */
class PackUpdateController extends Controller
{
    public function __invoke(Request $request, Server $server, PackUpdates $updates): RedirectResponse
    {
        $data = $request->validate([
            'update_pack_url' => ['nullable', 'string', 'max:2048'],
            'update_pack_sha256' => ['nullable', 'string', 'max:100'],
            'update_java_version' => ['nullable', 'integer'],
            'update_modrinth_version' => ['nullable', 'string', 'max:20'],
            'when' => ['required', Rule::in(['next', 'now'])],
        ]);
        $wanted = [
            'pack_url' => isset($data['update_pack_url']) ? trim($data['update_pack_url']) : null,
            'pack_sha256' => $data['update_pack_sha256'] ?? null,
            'java_version' => isset($data['update_java_version']) ? (int) $data['update_java_version'] : null,
            'modrinth_version_id' => $data['update_modrinth_version'] ?? null,
        ];

        /** @var User $user */
        $user = $request->user();

        try {
            if ($data['when'] === 'now') {
                $run = $updates->now($server, $wanted, $user, $request->ip())->refresh();
                $failed = $run->ended_at !== null ? ServerPresenter::errorFor($run->error, $user) : null;

                Inertia::flash('toast', $failed !== null
                    ? ['type' => 'error', 'message' => "{$server->name} wasn't updated. {$failed}"]
                    : ['type' => 'success', 'message' => "Updating {$server->name} to {$run->update_to}. Nobody can join until it's done."]);

                return back();
            }

            $updates->queue($server, $wanted);
        } catch (UpdateRefused|StartRefused $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} updates to {$server->updating_to} on its next start."]);

        return back();
    }
}
