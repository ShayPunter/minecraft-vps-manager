<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\User;
use App\Servers\FileManager;
use App\Servers\FileRefused;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * The file manager on a server's page (#6116). Called with fetch(), so a refusal is a 200 with
 * `error` (a 4xx would be a console error). Every answer has the pending changes.
 */
class ServerFileController extends Controller
{
    public function __construct(private readonly FileManager $files) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, fn (): array => $this->files->list($server, $request->string('folder')->toString()));
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, fn (): array => $this->files->read($server, $request->string('path')->toString()));
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $this->files->write($server, $this->user($request), $this->raw($request, 'path'), $this->raw($request, 'contents'));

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

            $this->files->upload($server, $this->user($request), $request->string('folder')->toString(), $file);

            return [];
        });
    }

    public function makeFolder(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $this->files->makeFolder($server, $this->user($request), $this->raw($request, 'path'));

            return [];
        });
    }

    public function destroy(Request $request, Server $server): JsonResponse
    {
        return $this->answer($server, function () use ($request, $server): array {
            $this->files->delete($server, $this->user($request), $this->raw($request, 'path'));

            return [];
        });
    }

    /**
     * Take back one pending change, or all of them without an id.
     */
    public function discard(Server $server, ?int $change = null): JsonResponse
    {
        return $this->answer($server, function () use ($server, $change): array {
            $this->files->discard($server, $change);

            return [];
        });
    }

    /**
     * @param  Closure(): array<string, mixed>  $do
     */
    private function answer(Server $server, Closure $do): JsonResponse
    {
        try {
            $answer = $do();
        } catch (FileRefused $e) {
            $answer = ['error' => $e->getMessage()];
        }

        return response()->json([...$answer, 'pending' => $this->files->pending($server)]);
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
