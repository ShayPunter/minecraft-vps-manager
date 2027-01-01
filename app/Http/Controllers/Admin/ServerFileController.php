<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Servers\FileConflict;
use App\Servers\FileManager;
use App\Servers\FileRefused;
use App\Servers\LiveFiles;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The file manager on a server's page (#6116): the saved world of a stopped server, or the folder
 * on the VPS of one that's online (#6496). Called with fetch(), so a refusal is a 200 with
 * `error` (a 4xx would be a console error). Every answer has the pending changes.
 */
class ServerFileController extends Controller
{
    public function __construct(
        private readonly FileManager $files,
        private readonly LiveFiles $live,
    ) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $folder = $request->string('folder')->toString();
            $run = LiveFiles::runOf($server);

            return $run === null ? $this->files->list($server, $folder) : $this->live->list($run, $folder);
        });
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $path = $request->string('path')->toString();
            $run = LiveFiles::runOf($server);

            return $run === null ? $this->files->read($server, $path) : $this->live->read($run, $path);
        });
    }

    /**
     * One file as it is, whatever is in it (#6765). Always sent as a download of unknown type, so
     * a browser never shows an HTML or SVG file from a server as a page of this app. A refusal
     * is the usual JSON answer.
     */
    public function download(Request $request, Server $server): Response
    {
        $file = null;
        $answer = $this->answer($server, function () use ($request, $server, &$file): array {
            $path = $request->string('path')->toString();
            $run = LiveFiles::runOf($server);
            $local = $run === null ? $this->files->download($server, $path) : $this->live->download($run, $path);
            $file = response()->download($local, Str::afterLast($path, '/'), [
                'Content-Type' => 'application/octet-stream',
                'Cache-Control' => 'no-store, private',
            ])->deleteFileAfterSend();
            // Without the path: a player's own files have their id in the name.
            SecurityLog::write('server.file-download', ['server' => $server->id]);

            return [];
        });

        return $file ?? $answer;
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $path = $this->raw($request, 'path');
            $contents = $this->raw($request, 'contents');
            $version = $this->raw($request, 'version');
            FileManager::assertVersion($version);
            $run = $this->runShown($request, $server);
            $run === null
                ? $this->files->write($server, $this->user($request), $path, $contents, $version)
                : $this->live->write($run, $this->user($request), $path, $contents, $version);

            return [];
        });
    }

    public function upload(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $file = $request->file('file');
            $maxMb = FileManager::maxUploadMb();

            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw new FileRefused('The upload didn\'t arrive: it may be over the server\'s upload limit.');
            }

            if ($file->getSize() > $maxMb * 1024 * 1024) {
                throw new FileRefused("That file is over the {$maxMb} MB limit.");
            }

            $folder = $request->string('folder')->toString();
            $run = $this->runShown($request, $server);
            $run === null
                ? $this->files->upload($server, $this->user($request), $folder, $file)
                : $this->live->upload($run, $this->user($request), $folder, $file, $request->boolean('replace'));

            return [];
        });
    }

    public function makeFolder(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $path = $this->raw($request, 'path');
            $run = $this->runShown($request, $server);
            $run === null
                ? $this->files->makeFolder($server, $this->user($request), $path)
                : $this->live->makeFolder($run, $this->user($request), $path);

            return [];
        });
    }

    public function destroy(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $path = $this->raw($request, 'path');
            $run = $this->runShown($request, $server);
            $run === null
                ? $this->files->delete($server, $this->user($request), $path)
                : $this->live->delete($run, $this->user($request), $path);

            return [];
        });
    }

    /**
     * Take back one pending change, or without an id the `ids` the page showed (all of them
     * when it names none), so one another admin made meanwhile stays.
     */
    public function discard(Request $request, Server $server, ?int $change = null): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server, $change): array {
            $shown = $request->input('ids');
            $ids = $change !== null ? [$change] : (is_array($shown) ? array_values(array_map(intval(...), array_filter($shown, is_numeric(...)))) : null);

            return ['discarded' => $this->files->discard($server, $ids)];
        });
    }

    /**
     * Restart Minecraft on the running VPS, so it reads the changed files (#6496).
     */
    public function restart(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $run = LiveFiles::runOf($server) ?? throw new FileRefused("{$server->name} isn't online.");
            $this->live->restart($run, $this->user($request));

            return [];
        });
    }

    /**
     * The run a change goes to, null for the saved world. The page says which one it was showing:
     * when that isn't what's there any more, nothing is changed, since an edit made on one of
     * them could undo what the other has.
     */
    private function runShown(Request $request, Server $server): ?ServerRun
    {
        $run = LiveFiles::runOf($server);

        if ($request->string('run')->toString() !== (string) $run?->id) {
            throw new FileRefused("{$server->name} started or stopped since this page showed its files. Open the folder again, then make the change.");
        }

        return $run;
    }

    /**
     * @param  Closure(): array<string, mixed>  $do
     */
    private function answer(Server $server, Closure $do): JsonResponse
    {
        try {
            $answer = $do();
        } catch (FileConflict $e) {
            $answer = ['error' => $e->getMessage(), 'conflict' => $e->toArray()];
        } catch (FileRefused $e) {
            $answer = ['error' => $e->getMessage()];
        }

        $run = LiveFiles::runOf($server);

        return response()->json([
            ...$answer,
            'pending' => $this->files->pending($server),
            // The run whose folder this is, null = the saved world.
            'run' => $run?->id,
            // Starting, stopping or updating: neither can be changed now.
            'busy' => $run === null && $server->activeRun()->exists(),
            'restarting' => $run?->restarting_since !== null,
        ]);
    }

    /**
     * A field of the JSON body as it was sent: Laravel trims $request's strings, which would
     * eat a text file's last newline.
     */
    private function raw(Request $request, string $key): string
    {
        $body = json_decode($request->getContent(), true);
        $value = is_array($body) ? ($body[$key] ?? null) : null;

        if (! is_string($value)) {
            throw new FileRefused('The request didn\'t arrive whole. Try again.');
        }

        return $value;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
