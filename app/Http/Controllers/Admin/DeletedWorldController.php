<?php

namespace App\Http\Controllers\Admin;

use App\Dns\Dns;
use App\Http\Controllers\Controller;
use App\Models\DeletedWorld;
use App\WorldStorage\Archives;
use App\WorldStorage\DeletedWorlds;
use App\WorldStorage\StorageUnavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Admin → World storage → worlds of deleted servers (#6559): download, restore, delete now.
 */
class DeletedWorldController extends Controller
{
    public function show(Request $request, DeletedWorld $world, Archives $archives): StreamedResponse|RedirectResponse
    {
        try {
            $response = $archives->download($world->path, $world->size);
        } catch (StorageUnavailable|RuntimeException $e) {
            return $this->refused("Couldn't download it: {$e->getMessage()}");
        }

        Log::info('Deleted server\'s world downloaded', ['server' => $world->server_slug, 'path' => $world->path, 'by' => $request->user()?->id]);

        return $response;
    }

    public function restore(Request $request, DeletedWorld $world, DeletedWorlds $worlds): RedirectResponse
    {
        try {
            $server = $worlds->restore($world);
        } catch (StorageUnavailable|RuntimeException $e) {
            return $this->refused("Not restored: {$e->getMessage()}");
        }

        // Its name goes back to the waker if it wakes on join (#5620). The sweep does it otherwise.
        try {
            app(Dns::class)->syncParked($server);
        } catch (Throwable $e) {
            Log::warning("Waker DNS record of {$server->slug} not synced: {$e->getMessage()}");
        }

        Log::info('Deleted server restored', ['server' => $server->slug, 'path' => $world->path, 'by' => $request->user()?->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Restored {$server->name}. Its next start uses this world."]);

        return to_route('admin.servers.edit', $server);
    }

    public function destroy(Request $request, DeletedWorld $world, DeletedWorlds $worlds): RedirectResponse
    {
        try {
            $worlds->delete($world);
        } catch (RuntimeException $e) {
            return $this->refused("Not deleted: {$e->getMessage()}");
        }

        Log::info('Deleted server\'s world removed', ['server' => $world->server_slug, 'path' => $world->path, 'by' => $request->user()?->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Deleted {$world->server_name}'s world for good."]);

        return to_route('admin.world-storage.edit');
    }

    private function refused(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return to_route('admin.world-storage.edit');
    }
}
