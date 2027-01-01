<?php

namespace App\Http\Controllers\Admin;

use App\Dns\Dns;
use App\Enums\Visibility;
use App\Http\Controllers\Controller;
use App\Http\Controllers\ServerStopController;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Requests\Admin\ServerRequest;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Minecraft\VersionSourceException;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\WorldArchive;
use App\Servers\FileManager;
use App\Servers\GuestStarts;
use App\Servers\PackUpdates;
use App\Servers\RunningNow;
use App\Servers\SavedSettings;
use App\Servers\ServerCatalog;
use App\Servers\ServerConfigForm;
use App\Servers\ServerLauncher;
use App\Servers\ServerPresenter;
use App\Servers\UpdateRefused;
use App\Servers\VersionUpdates;
use App\Support\SecurityLog;
use App\WorldStorage\Archives;
use App\WorldStorage\DeletedWorlds;
use App\WorldStorage\DirectUploads;
use App\WorldStorage\LinkImports;
use App\WorldStorage\StorageUnavailable;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Admin → Servers: define Minecraft servers, and stop a running one by hand.
 */
class ServerController extends Controller
{
    public function index(Request $request, WorldStorage $storage, RunningNow $running): Response
    {
        return Inertia::render('admin/servers/Index', [
            'storageProblem' => $this->storageProblem($storage),
            'servers' => ServerPresenter::list(Server::query(), $request->user()),
            // Polled with the servers.
            'running' => fn (): array => $running->props(),
            'maxRunning' => (int) config('minecraft.max_running'),
            'keepDeletedDays' => DeletedWorlds::days(),
        ]);
    }

    public function create(ServerCatalog $catalog, WorldStorage $storage): Response
    {
        return Inertia::render('admin/servers/Create', [
            'storageProblem' => $this->storageProblem($storage),
            'catalog' => $catalog->formOptions(),
            'javaVersions' => config('minecraft.java_versions'),
            'dnsDomain' => app(Dns::class)->saved()?->domain,
            'wakerAddress' => app(Dns::class)->wakerAddress(),
            'software' => $this->softwareOptions(),
            'config' => ServerConfigForm::props(null),
            'guestStarts' => GuestStarts::props(null),
            'bootTimeouts' => $this->bootTimeouts(),
        ]);
    }

    public function store(ServerRequest $request): RedirectResponse
    {
        $server = Server::query()->create($request->serverAttributes());
        SecurityLog::write('server.created', ['server' => $server->id]);
        $this->recordEula($request, $server);
        $this->syncWakerRecord($server);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Created {$server->name}."]);

        return to_route('admin.servers.index');
    }

    public function edit(Request $request, Server $server, ServerCatalog $catalog, WorldStorage $storage, Archives $archives, DirectUploads $direct, LinkImports $links, VersionUpdates $updates, PackUpdates $packs, ServerLauncher $launcher): Response|SymfonyResponse
    {
        // The page's security policy names the bucket the browser uploads to (#7185), and a policy
        // is only read with a whole page. So that's how this page opens, except from itself: a
        // save comes back to it with text still open in the file manager.
        if (($bucket = $direct->origin()) !== null) {
            if ($request->hasHeader('X-Inertia') && ! $this->isFromAnEditPage($request)) {
                $request->session()->reflash();

                return Inertia::location($request->fullUrl());
            }

            $request->attributes->set(SecurityHeaders::CONNECT_TO, [$bucket]);
        }

        // While an update runs the page polls (#6115): move the run on, like the dashboard does.
        // (Only a partial reload: opening the page never waits on it.)
        if ($request->hasHeader('X-Inertia-Partial-Data')) {
            $launcher->advanceSoon();
            $server->refresh();
        }

        return Inertia::render('admin/servers/Edit', [
            'server' => [
                ...$server->only(['id', 'name', 'slug', 'description', 'icon_url', 'server_type', 'location', 'fallback_locations', 'start_command', 'java_version', 'idle_minutes', 'boot_timeout_minutes', 'max_uptime_hours', 'extra_ports', 'subdomain', 'wake_on_join', 'minecraft_version', 'pack_url', 'pack_sha256', 'modrinth_project_id', 'modrinth_version_id', 'modrinth_title', 'heap_mb']),
                'software' => $server->software->value,
                'visibility' => $server->visibility->value,
                'share_url' => $shareUrl = $server->shareUrl(),
                // The link still works (it's found by its hash), only Admin can't show it (#6587).
                'share_link_unreadable' => $server->visibility === Visibility::Link && $shareUrl === null,
                'eula_accepted_at' => $server->eula_accepted_at?->toIso8601String(),
                'eula_accepted_by' => $server->eulaAcceptor?->name,
                'version_locked' => $server->versionIsLocked(),
                'pack_locked' => $server->packIsLocked(),
                // The one in the saved folder, whatever the form said before #7095.
                ...($server->packIsLocked() ? PackUpdates::installed($server) : []),
            ],
            'dnsDomain' => app(Dns::class)->saved()?->domain,
            'wakerAddress' => app(Dns::class)->wakerAddress(),
            'catalog' => $catalog->formOptions(),
            'javaVersions' => config('minecraft.java_versions'),
            'software' => $this->softwareOptions(),
            'config' => ServerConfigForm::props($server),
            'guestStarts' => GuestStarts::props($server),
            'bootTimeouts' => $this->bootTimeouts($server),
            'update' => $updates->props($server),
            // A modpack's (#7095).
            'packUpdate' => $packs->props($server),
            // Before a start over (#6571); a server with updates has it in there.
            'rollback' => $updates->rollbackProps($server, $updates->rollbackPoint($server)),
            'world' => [
                'archives' => $server->worldArchives()->with('uploader:id,name')->orderByDesc('id')->get()
                    ->map(fn (WorldArchive $archive): array => [
                        'id' => $archive->id,
                        'file_name' => $archive->fileName(),
                        'size' => $archive->size,
                        'sha256' => $archive->sha256,
                        'checked' => $archive->isChecked(),
                        'source' => $archive->source,
                        'uploaded_by' => $archive->uploader?->name,
                        'created_at' => $archive->created_at?->toIso8601String(),
                        'current' => $archive->id === $server->current_world_archive_id,
                        // Kept as the world from before this version update (#6115).
                        'pinned_for' => $archive->pinned_for,
                        'start_over' => $archive->isBeforeStartOver(),
                        // Kept because another world took its place (#6731).
                        'replaced' => $archive->wasReplaced(),
                        'has_level' => $archive->has_level,
                        // What the server runs once it's the current world again; null = as now.
                        'software' => $archive->settings['label'] ?? null,
                    ])->all(),
                'storageProblem' => $this->storageProblem($storage),
                'running' => $server->activeRun()->exists(),
                'fileChanges' => ServerFileChange::query()->where('server_id', $server->id)->count(),
                'uploadMaxMb' => (int) config('world_storage.upload_max_mb'),
                'browserUploadMaxMb' => min((int) config('world_storage.upload_max_mb'), (int) config('world_storage.browser_upload_max_mb')),
                // The biggest single file the file manager sends (#6765).
                'fileDownloadMaxMb' => FileManager::maxDownloadMb(),
                // S3 storage (#6093): the browser uploads straight to the bucket instead.
                'direct' => $direct->available() ? ['maxGb' => (int) config('world_storage.s3_max_world_gb')] : null,
                'keep' => (int) config('world_storage.keep'),
            ],
            // The import folder (#6092), only on the page's "Look for files" partial reload.
            'imports' => Inertia::optional(fn (): array => WorldArchiveController::importsFor($server, $archives, $storage)),
            // An import from a link (#6094): its progress, from the cache.
            'linkImport' => $links->status($server),
            'linkMaxGb' => (int) config('world_storage.link_max_gb'),
        ]);
    }

    public function update(ServerRequest $request, Server $server, VersionUpdates $updates): RedirectResponse
    {
        // Asked now: afterwards the server has no saved world.
        $startsOver = $request->startsOver();
        $saved = SavedSettings::watch($server);

        if ($startsOver) {
            try {
                $updates->startOver($server, $request->serverAttributes());
            } catch (UpdateRefused $e) {
                throw ValidationException::withMessages(['start_over' => $e->getMessage()]);
            }
        } else {
            $server->fill($request->serverAttributes());

            if ($server->isDirty(['software', 'minecraft_version'])) {
                $server->minecraft_build = null;
            }

            $server->isDirty('slug') ? $this->saveNewSlug($server) : $server->save();
        }

        SecurityLog::write('server.changed', ['server' => $server->id, 'fields' => array_keys($server->getChanges())]);

        $this->recordEula($request, $server);
        $this->syncWakerRecord($server);

        $message = "Saved {$server->name}.{$saved->summary()}";
        $change = $request->softwareChange();

        if ($startsOver) {
            $message = "Saved {$server->name}. The next start clears its files and installs {$server->softwareLabel()} with a new world. The old world is kept.";
        }

        if ($change !== null) {
            $from = "{$server->software->label()} {$server->minecraft_version}";

            try {
                $updates->queue($server, $change['version'], $change['software']);
            } catch (UpdateRefused $e) {
                throw ValidationException::withMessages(['minecraft_version' => $e->getMessage()]);
            }

            $message .= " The next start changes it from {$from} to {$server->updatingLabel()}, and keeps the world from before.";
        }

        // The file manager on the same page has text that isn't saved (#6736): leaving would drop it.
        $stay = $request->boolean('stay');
        Inertia::flash('toast', ['type' => 'success', 'message' => $message.($stay ? ' Your file is still open in the file manager.' : '')]);

        return $stay ? to_route('admin.servers.edit', $server) : to_route('admin.servers.index');
    }

    /**
     * Under the lock every start takes, so none can begin with the old slug between the form's
     * check and the save (#6730).
     */
    private function saveNewSlug(Server $server): void
    {
        try {
            Cache::lock('mvm:start', 15)->block(5, function () use ($server): void {
                if ($server->activeRun()->exists()) {
                    throw ValidationException::withMessages(['slug' => ServerRequest::slugInUse($server)]);
                }

                $server->save();
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['slug' => 'Another server is being started right now. Try again in a moment.']);
        }
    }

    /**
     * Wake on join or the subdomain changed (#5620): park the name at the waker, or stop.
     * Never in the way of the save: the sweep fixes it within 10 minutes.
     */
    private function syncWakerRecord(Server $server): void
    {
        try {
            app(Dns::class)->syncParked($server);
        } catch (Throwable $e) {
            Log::warning("Waker DNS record of {$server->slug} not synced: {$e->getMessage()}");
        }
    }

    /**
     * New share link for a link-only server (#5462): the old one stops working at once.
     */
    public function regenerateShareLink(Server $server): RedirectResponse
    {
        if ($server->visibility !== Visibility::Link) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "{$server->name} isn't link only, so it has no share link."]);

            return back();
        }

        $server->regenerateShareToken();
        SecurityLog::write('server.new-share-link', ['server' => $server->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'New link made. The old one no longer works.']);

        return back();
    }

    private function isFromAnEditPage(Request $request): bool
    {
        $path = parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);

        return is_string($path) && preg_match('#^/admin/servers/[^/]+/edit$#', $path) === 1;
    }

    /** Why no server can start yet (#5288, #6749): shown before anyone presses Start. */
    private function storageProblem(WorldStorage $storage): ?string
    {
        try {
            $storage->settings();

            return null;
        } catch (StorageUnavailable $e) {
            return $e->getMessage();
        }
    }

    /**
     * The watchdog's defaults the form's "Give up on a start after" field describes, and on
     * the edit page what this server gets now with its saved world (server_default).
     *
     * @return array{default: int, pack_install: int, per_gb: int, max: int, server_default: int|null}
     */
    private function bootTimeouts(?Server $server = null): array
    {
        $default = (int) config('minecraft.boot_timeout_minutes');

        return [
            'default' => $default,
            'pack_install' => max($default, (int) config('minecraft.pack_boot_timeout_minutes')),
            'per_gb' => (int) config('minecraft.world_minutes_per_gb'),
            'max' => (int) config('minecraft.max_boot_timeout_minutes'),
            'server_default' => $server?->defaultBootTimeoutMinutes(),
        ];
    }

    /**
     * The Software choices and each one's versions, newest first (#5351). If a source can't be
     * reached its list is empty and the form says why; custom servers still save.
     *
     * @return array{options: list<array{value: string, label: string}>, versions: array<string, list<string>>, error: string|null}
     */
    private function softwareOptions(): array
    {
        $source = app(VersionSource::class);
        $versions = [];
        $error = null;

        foreach (Software::versioned() as $software) {
            try {
                $versions[$software->value] = $source->versions($software);
            } catch (VersionSourceException $e) {
                $versions[$software->value] = [];
                $error ??= $e->getMessage();
            }
        }

        return [
            'options' => array_map(fn (Software $software): array => ['value' => $software->value, 'label' => $software->label()], [...Software::installable(), Software::Custom]),
            'versions' => $versions,
            'error' => $error,
        ];
    }

    /**
     * Who accepted the Minecraft EULA for this server, and when (#5367). Ticking it again
     * keeps the first acceptance; unticking clears it.
     */
    private function recordEula(ServerRequest $request, Server $server): void
    {
        if ($request->boolean('eula') && $server->eula_accepted_at === null) {
            $server->eula_accepted_at = now();
            $server->eula_accepted_by = $request->user()?->id;
            $server->save();
            Log::info('Minecraft EULA accepted', ['server' => $server->slug, 'by' => $request->user()?->id]);
        } elseif (! $request->boolean('eula') && $server->eula_accepted_at !== null) {
            $server->eula_accepted_at = null;
            $server->eula_accepted_by = null;
            $server->save();
        }
    }

    /**
     * The saved worlds stay until an admin deletes them in Admin → World storage (#6755), unless
     * `delete_archives` is ticked: then the older ones go now, and the one it would have started
     * with next is kept for DeletedWorlds::days() (#6559).
     */
    public function destroy(Request $request, Server $server, Archives $archives, DeletedWorlds $worlds, FileManager $files): RedirectResponse
    {
        if ($server->activeRun()->exists()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "Stop {$server->name} before deleting it."]);

            return back();
        }

        $name = $server->name;
        $message = "Deleted {$name}.";
        $untilAsked = true;

        if ($request->boolean('delete_archives') && $server->worldArchives()->exists()) {
            $failed = $archives->deleteAllBut($server, array_values($worlds->worthKeeping($server)->pluck('id')->all()));

            if ($failed !== []) {
                Inertia::flash('toast', ['type' => 'error', 'message' => "{$name} wasn't deleted: ".count($failed).' saved world(s) couldn\'t be removed from storage. Try again, or delete the server without them.']);

                return back();
            }

            $untilAsked = false;
            $message = "Deleted {$name}. Its newest world stays in Admin → World storage for ".DeletedWorlds::days().' days.';
        } elseif ($server->worldArchives()->exists()) {
            $message = "Deleted {$name}. Its saved worlds stay in Admin → World storage until you delete them there.";
        }

        // The last check and the delete under the lock every start takes (#7196), so none can
        // begin in between. Every save still listed is kept, one made since the check above too.
        try {
            $changes = Cache::lock('mvm:start', 15)->block(5, function () use ($server, $worlds, $files, $untilAsked): ?array {
                if ($server->refresh()->activeRun()->exists()) {
                    return null;
                }

                $changes = $files->changes($server);
                $worlds->deleteServer($server, $server->worldArchives()->orderByDesc('id')->get()->toBase(), $untilAsked);

                return $changes;
            });
        } catch (LockTimeoutException) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "{$name} wasn't deleted: another server is being started right now. Try again in a moment."]);

            return back();
        }

        if ($changes === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "Stop {$name} before deleting it."]);

            return back();
        }

        Log::info('Server deleted', ['server' => $server->slug, 'archives_deleted' => $request->boolean('delete_archives'), 'by' => $request->user()?->id]);
        $files->dropChanges($changes);

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('admin.servers.index');
    }

    /**
     * Stop now: the world is saved, then the VPS is deleted (StopServerRun). With `force`,
     * only after a failed stop, the VPS is deleted without saving.
     */
    public function stop(Request $request, Server $server, ServerLauncher $launcher): RedirectResponse
    {
        SecurityLog::write('server.stop', ['server' => $server->id, 'without_saving' => $request->boolean('force')]);

        return ServerStopController::respond($server, $launcher, 'admin', $request->boolean('force'));
    }
}
