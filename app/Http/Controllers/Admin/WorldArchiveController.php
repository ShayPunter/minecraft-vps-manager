<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\UpdateRefused;
use App\Servers\VersionUpdates;
use App\WorldStorage\ArchiveFormat;
use App\WorldStorage\Archives;
use App\WorldStorage\DirectUploads;
use App\WorldStorage\LinkImports;
use App\WorldStorage\StorageUnavailable;
use App\WorldStorage\UnsafeArchive;
use App\WorldStorage\WorldStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A server's world archives on the storage server (#5288): an admin uploads a world or
 * modpack zip (it becomes what the next start downloads) and downloads any kept archive,
 * streamed through the app so the storage server is never exposed.
 */
class WorldArchiveController extends Controller
{
    public function store(Request $request, Server $server, Archives $archives): RedirectResponse
    {
        $request->validate([
            'archive' => ['required', 'file', 'max:'.((int) config('world_storage.upload_max_mb') * 1024), function (string $attribute, mixed $value, \Closure $fail): void {
                if (! $value instanceof UploadedFile || ArchiveFormat::fromName($value->getClientOriginalName()) === null) {
                    $fail('Upload a .zip or .tar.gz file.');
                }
            }],
        ], [
            'archive.max' => 'That zip is over the '.config('world_storage.upload_max_mb').' MB limit.',
            'archive.uploaded' => 'The upload didn\'t arrive: it may be over the server\'s upload limit.',
        ]);

        if ($server->activeRun()->exists()) {
            throw ValidationException::withMessages(['archive' => "Stop {$server->name} first: its stop would save over the upload."]);
        }

        /** @var User $user */
        $user = $request->user();

        $replaces = $server->current_world_archive_id !== null;

        try {
            $archive = $archives->storeUpload($server, $request->file('archive'), $user);
        } catch (UnsafeArchive|StorageUnavailable|RuntimeException $e) {
            throw ValidationException::withMessages(['archive' => $e->getMessage()]);
        }

        self::flashNewWorld($archive, "Uploaded {$archive->fileName()}. {$server->name} starts with it next time.", $replaces);

        return back();
    }

    /**
     * What became of the world from before, and whether there's one in the new file (#6731). A
     * server pack without a world is fine, so that's a warning only.
     */
    private static function flashNewWorld(WorldArchive $archive, string $message, bool $replaces): void
    {
        $message .= $replaces ? ' The world from before is kept.' : '';

        Inertia::flash('toast', $archive->has_level === false
            ? ['type' => 'warning', 'message' => "{$message} It has no level.dat, so there may be no world in it."]
            : ['type' => 'success', 'message' => $message]);
    }

    /**
     * Back to a world the server still has (#6731).
     */
    public function useWorld(Server $server, WorldArchive $archive, Archives $archives, VersionUpdates $updates): RedirectResponse
    {
        abort_unless($archive->server_id === $server->id, 404);

        try {
            if (! $server->activeRun()->exists()) {
                $archives->assertStored($archive);
            }

            $updates->useWorld($server, $archive);
        } catch (UpdateRefused|StorageUnavailable|RuntimeException $e) {
            throw ValidationException::withMessages(['use' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} starts with {$archive->fileName()} next time, on {$server->softwareLabel()}. The world from before is kept."]);

        return back();
    }

    /**
     * Delete a kept world for good (#6842). By id, not by model: one that's gone already gets a
     * message, not a 404.
     */
    public function destroy(Request $request, Server $server, int $archive, Archives $archives): RedirectResponse
    {
        try {
            $deleted = $archives->deleteKept($server, $archive);
        } catch (StorageUnavailable|RuntimeException $e) {
            throw ValidationException::withMessages(['delete_world' => "Not deleted: {$e->getMessage()}"]);
        }

        Log::info('Kept world deleted', ['server' => $server->slug, 'archive' => $deleted->id, 'path' => $deleted->path, 'size' => $deleted->size, 'by' => $request->user()?->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Deleted {$deleted->fileName()} for good."]);

        return back();
    }

    /**
     * Use a zip from the server's import folder (#6092), for worlds too big to upload
     * through the browser (Cloudflare refuses request bodies over 100 MB).
     */
    public function import(Request $request, Server $server, Archives $archives): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
        ]);

        if ($server->activeRun()->exists()) {
            throw ValidationException::withMessages(['import' => "Stop {$server->name} first: its stop would save over the import."]);
        }

        /** @var User $user */
        $user = $request->user();

        $replaces = $server->current_world_archive_id !== null;

        try {
            $archive = $archives->adoptImport($server, $data['name'], $user);
        } catch (StorageUnavailable|RuntimeException $e) {
            throw ValidationException::withMessages(['import' => $e->getMessage()]);
        }

        self::flashNewWorld($archive, "Imported {$archive->fileName()}. {$server->name} starts with it next time, and that start checks it.", $replaces);

        return back();
    }

    /**
     * Start a direct upload to the S3 bucket (#6093): the browser gets one pre-signed link
     * per part. Called with fetch(), so a refusal is a 200 with `error` (a 4xx would be a
     * console error).
     */
    public function startDirect(Request $request, Server $server, DirectUploads $uploads): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:0'],
        ]);

        if ($server->activeRun()->exists()) {
            return response()->json(['error' => "Stop {$server->name} first: its stop would save over the upload."]);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            return response()->json($uploads->start($server, $user, $data['name'], (int) $data['size']));
        } catch (StorageUnavailable|RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    }

    /**
     * The browser has PUT every part: finish the upload and make it the current world.
     */
    public function completeDirect(Request $request, Server $server, DirectUploads $uploads): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'etags' => ['required', 'array', 'max:10000'],
            'etags.*' => ['required', 'string', 'max:200'],
        ]);

        if ($server->activeRun()->exists() && $uploads->finished($server, $data['token']) === null) {
            $uploads->abort($server, $data['token']);

            throw ValidationException::withMessages(['direct' => "Stop {$server->name} first: its stop would save over the upload."]);
        }

        /** @var User $user */
        $user = $request->user();
        /** @var array<int|string, string> $etags */
        $etags = $data['etags'];
        $byPart = [];

        foreach ($etags as $part => $etag) {
            $byPart[(int) $part] = $etag;
        }

        $replaces = $server->current_world_archive_id !== null && $uploads->finished($server, $data['token']) === null;

        try {
            $archive = $uploads->complete($server, $user, $data['token'], $byPart);
        } catch (StorageUnavailable|RuntimeException $e) {
            throw ValidationException::withMessages(['direct' => $e->getMessage()]);
        }

        self::flashNewWorld($archive, "Uploaded {$archive->fileName()}. {$server->name} starts with it next time, and that start checks it.", $replaces);

        return back();
    }

    /**
     * New part links while an upload is going (#6756). Fetched, so a refusal is a 200 with `error`.
     */
    public function renewDirect(Request $request, Server $server, DirectUploads $uploads): JsonResponse
    {
        try {
            return response()->json($uploads->renew($server, (string) $request->input('token')));
        } catch (StorageUnavailable|RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    }

    /**
     * Cancelled in the browser: drop the parts already in the bucket.
     */
    public function abortDirect(Request $request, Server $server, DirectUploads $uploads): JsonResponse
    {
        $uploads->abort($server, (string) $request->input('token'));

        return response()->json(['ok' => true]);
    }

    /**
     * Import from a download link (#6094): a queued job streams it into world storage, and
     * the page shows its progress (`linkImport`).
     */
    public function importLink(Request $request, Server $server, LinkImports $imports): RedirectResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:4000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $imports->start($server, $user, trim($data['url']));
        } catch (StorageUnavailable|RuntimeException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        $status = $imports->status($server);
        $message = match ($status['state'] ?? null) {
            'done' => "Imported {$status['file_name']}. {$server->name} starts with it next time, and that start checks it.",
            'failed' => null,
            default => "Downloading from {$status['host']} into world storage. This page shows how far it got.",
        };

        if ($message !== null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
        }

        return back();
    }

    /**
     * The import folder's contents for the server page (#6092). Asked for by the page's
     * "Look for files" button only, so opening the page never waits on the storage server.
     *
     * @return array{folder: string|null, files: list<array{name: string, size: int, modified_at: string|null, usable: bool}>, error: string|null}
     */
    public static function importsFor(Server $server, Archives $archives, WorldStorage $storage): array
    {
        try {
            $settings = $storage->settings();
        } catch (StorageUnavailable $e) {
            return ['folder' => null, 'files' => [], 'error' => $e->getMessage()];
        }

        $folder = $archives->importFolder($server).'/';
        $shown = $settings->isS3()
            ? 's3://'.$settings->bucket.'/'.$settings->objectKey($folder)
            : rtrim($settings->root, '/').'/'.$folder.' on '.$settings->host;

        try {
            return ['folder' => $shown, 'files' => $archives->waitingImports($server), 'error' => null];
        } catch (StorageUnavailable|RuntimeException $e) {
            return ['folder' => $shown, 'files' => [], 'error' => $e->getMessage()];
        }
    }

    public function show(Request $request, Server $server, WorldArchive $archive, Archives $archives): StreamedResponse|RedirectResponse
    {
        abort_unless($archive->server_id === $server->id, 404);

        try {
            $response = $archives->download($archive->path, $archive->size);
        } catch (StorageUnavailable|RuntimeException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "Couldn't download it: {$e->getMessage()}"]);

            return back();
        }

        Log::info('World archive downloaded', ['server' => $server->slug, 'archive' => $archive->id, 'by' => $request->user()?->id]);

        return $response;
    }
}
