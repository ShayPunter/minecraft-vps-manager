<?php

use App\Http\Controllers\Admin\AlertController;
use App\Http\Controllers\Admin\DeletedWorldController;
use App\Http\Controllers\Admin\DnsController;
use App\Http\Controllers\Admin\ModrinthController;
use App\Http\Controllers\Admin\PackUpdateController;
use App\Http\Controllers\Admin\ServerController;
use App\Http\Controllers\Admin\ServerFileController;
use App\Http\Controllers\Admin\ServerLogController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VersionUpdateController;
use App\Http\Controllers\Admin\WorldArchiveController;
use App\Http\Controllers\Admin\WorldStorageController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FakeS3PartController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\PasswordLinkController;
use App\Http\Controllers\RunLogIntakeController;
use App\Http\Controllers\ServerStartController;
use App\Http\Controllers\ServerStopController;
use App\Http\Controllers\SharedServerController;
use App\Http\Controllers\VersionController;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\PasswordLink;
use Illuminate\Support\Facades\Route;

// Public servers, which anyone may start.
Route::get('/', HomeController::class)->name('home');

// What's deployed. Outside the web group: no session, no cookies.
Route::get('/version', VersionController::class)
    ->withoutMiddleware('web')
    ->name('version');

// A run's VPS posts its log here (#5367), with the run's own token. No session, no cookies.
Route::post('runs/{run}/log', RunLogIntakeController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:run-log')
    ->where('run', '[0-9]+')
    ->name('runs.log.store');

// The browser's part uploads for a direct S3 upload (#6093) go here in testing and e2e only,
// standing in for the bucket. Signed links; no session, no cookies, no CSRF.
if (in_array(app()->environment(), ['testing', 'e2e'], true)) {
    Route::put('_fake-s3/{token}/{part}', FakeS3PartController::class)
        ->withoutMiddleware('web')
        ->middleware('signed')
        ->where(['token' => '[A-Za-z0-9]{40}', 'part' => '[0-9]+'])
        ->name('fake-s3.part');
}

// Guests may start public servers; the controller 404s private ones for them.
Route::post('servers/{server}/start', ServerStartController::class)
    ->middleware('throttle:server-start')
    ->name('servers.start');

// A link-only server's share page (#5462): anyone with the link, no account needed.
Route::get('s/{token}', [SharedServerController::class, 'show'])
    ->where('token', SharedServerController::TOKEN_PATTERN)
    ->name('share.show');
Route::get('s/{token}/login', [SharedServerController::class, 'login'])
    ->where('token', SharedServerController::TOKEN_PATTERN)
    ->name('share.login');
Route::post('s/{token}/start', [SharedServerController::class, 'start'])
    ->where('token', SharedServerController::TOKEN_PATTERN)
    ->middleware('throttle:server-start')
    ->name('share.start');

// A one-time link to choose your password (#6768), made by an admin.
Route::get('password-link/{token}', [PasswordLinkController::class, 'show'])
    ->where('token', PasswordLink::TOKEN_PATTERN)
    ->name('password-link.show');
Route::post('password-link/{token}', [PasswordLinkController::class, 'store'])
    ->where('token', PasswordLink::TOKEN_PATTERN)
    ->middleware('throttle:password-link')
    ->name('password-link.store');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    // Admins, or whoever started the run (the controller 404s everyone else).
    Route::post('servers/{server}/stop', ServerStopController::class)->name('servers.stop');
});

Route::middleware(['auth', EnsureUserIsAdmin::class])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::redirect('/', '/admin/users');
        Route::resource('users', UserController::class)->except(['show']);
        Route::post('users/{user}/password-link', [UserController::class, 'passwordLink'])->name('users.password-link');
        Route::resource('servers', ServerController::class)->except(['show']);
        Route::post('servers/{server}/stop', [ServerController::class, 'stop'])->name('servers.stop');
        Route::post('servers/{server}/share-link', [ServerController::class, 'regenerateShareLink'])->name('servers.share-link');
        // Safe version updates (#6115). Each asks the version source, and "Update now" makes a
        // VPS (max_running still applies), so it's throttled. Not with Start's own limiter:
        // queueing an update must not use up an admin's starts.
        Route::post('servers/{server}/version', [VersionUpdateController::class, 'store'])
            ->middleware('throttle:version-update')->name('servers.version.store');
        // A modpack's (#7095); cancel and roll back are the version's.
        Route::post('servers/{server}/pack', PackUpdateController::class)
            ->middleware('throttle:version-update')->name('servers.pack.update');
        Route::delete('servers/{server}/version', [VersionUpdateController::class, 'destroy'])->name('servers.version.destroy');
        Route::post('servers/{server}/version/rollback', [VersionUpdateController::class, 'rollback'])->name('servers.version.rollback');
        Route::get('servers/{server}/version/mods', [VersionUpdateController::class, 'mods'])
            ->middleware('throttle:version-mods')->name('servers.version.mods');
        // The server form's Modrinth picker (#5352).
        Route::get('modrinth/search', [ModrinthController::class, 'search'])->name('modrinth.search');
        Route::get('modrinth/projects/{project}/versions', [ModrinthController::class, 'versions'])
            ->where('project', '[A-Za-z0-9]{8}')->name('modrinth.versions');
        // Each run's log (#5367).
        Route::get('servers/{server}/log', [ServerLogController::class, 'show'])->name('servers.log');
        Route::get('servers/{server}/log/lines', [ServerLogController::class, 'lines'])->name('servers.log.lines');
        Route::get('servers/{server}/log/download', [ServerLogController::class, 'download'])
            ->middleware('throttle:log-download')->name('servers.log.download');

        // A server's files: the saved world (#6116), or its VPS while it's online (#6496). Both ask
        // another machine, so it's throttled.
        Route::prefix('servers/{server}/files')->name('servers.files.')->middleware('throttle:server-files')->group(function () {
            Route::get('/', [ServerFileController::class, 'index'])->name('index');
            Route::get('content', [ServerFileController::class, 'show'])->name('show');
            Route::put('content', [ServerFileController::class, 'update'])->name('update');
            Route::get('download', [ServerFileController::class, 'download'])
                ->middleware('throttle:file-download')->name('download');
            Route::post('upload', [ServerFileController::class, 'upload'])->name('upload');
            Route::post('folder', [ServerFileController::class, 'makeFolder'])->name('folder');
            Route::delete('/', [ServerFileController::class, 'destroy'])->name('destroy');
            Route::post('restart', [ServerFileController::class, 'restart'])->name('restart');
            Route::delete('changes/{change?}', [ServerFileController::class, 'discard'])
                ->where('change', '[0-9]+')->name('discard');
        });

        // World storage (#5288).
        Route::get('world-storage', [WorldStorageController::class, 'edit'])->name('world-storage.edit');
        Route::put('world-storage', [WorldStorageController::class, 'update'])->name('world-storage.update');
        Route::post('world-storage/test', [WorldStorageController::class, 'test'])
            ->middleware('throttle:storage-test')
            ->name('world-storage.test');
        // Worlds of deleted servers (#6559).
        Route::get('world-storage/deleted/{world}', [DeletedWorldController::class, 'show'])->name('deleted-worlds.show');
        Route::post('world-storage/deleted/{world}/restore', [DeletedWorldController::class, 'restore'])->name('deleted-worlds.restore');
        Route::delete('world-storage/deleted/{world}', [DeletedWorldController::class, 'destroy'])->name('deleted-worlds.destroy');
        Route::post('servers/{server}/world', [WorldArchiveController::class, 'store'])->name('servers.world.store');
        Route::post('servers/{server}/world/import', [WorldArchiveController::class, 'import'])->name('servers.world.import');
        // Straight from the browser to an S3 bucket (#6093).
        Route::post('servers/{server}/world/direct', [WorldArchiveController::class, 'startDirect'])->name('servers.world.direct.start');
        Route::post('servers/{server}/world/direct/renew', [WorldArchiveController::class, 'renewDirect'])->name('servers.world.direct.renew');
        Route::post('servers/{server}/world/direct/complete', [WorldArchiveController::class, 'completeDirect'])->name('servers.world.direct.complete');
        Route::post('servers/{server}/world/direct/abort', [WorldArchiveController::class, 'abortDirect'])->name('servers.world.direct.abort');
        // From a download link, streamed into storage by a queued job (#6094).
        Route::post('servers/{server}/world/link', [WorldArchiveController::class, 'importLink'])
            ->middleware('throttle:world-link')
            ->name('servers.world.link');
        // Back to a kept world (#6731).
        Route::post('servers/{server}/world/{archive}/use', [WorldArchiveController::class, 'useWorld'])
            ->whereNumber('archive')->name('servers.world.use');
        Route::delete('servers/{server}/world/{archive}', [WorldArchiveController::class, 'destroy'])
            ->whereNumber('archive')->name('servers.world.destroy');
        Route::get('servers/{server}/world/{archive}', [WorldArchiveController::class, 'show'])->name('servers.world.show');

        // DNS names for servers (#5338). Saving calls Cloudflare, so it's throttled.
        Route::get('dns', [DnsController::class, 'edit'])->name('dns.edit');
        Route::put('dns', [DnsController::class, 'update'])->middleware('throttle:dns-save')->name('dns.update');

        // Where alerts go (#6545). Saving and testing make a request, so they're throttled.
        Route::get('alerts', [AlertController::class, 'edit'])->name('alerts.edit');
        Route::put('alerts', [AlertController::class, 'update'])->middleware('throttle:alert-save')->name('alerts.update');
        Route::delete('alerts', [AlertController::class, 'destroy'])->name('alerts.destroy');
        Route::post('alerts/test', [AlertController::class, 'test'])->middleware('throttle:alert-test')->name('alerts.test');
    });

require __DIR__.'/settings.php';
