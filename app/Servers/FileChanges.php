<?php

namespace App\Servers;

use App\Enums\FileAction;
use App\Models\ServerFileChange;
use App\WorldStorage\StorageSettings;
use InvalidArgumentException;

/**
 * prepare.sh's step for the file manager's pending changes (#6116): one call per change, in the
 * order they were made, on the unpacked world. Text files' contents and S3 links go over SFTP
 * into /root/.mvm/changes, never into the script.
 */
final class FileChanges
{
    public const DIR = WorldSync::DIR.'/changes';

    /** prepare.sh's exit code when a change can't be applied: nothing is started. */
    public const EXIT_REFUSED = 29;

    private const UPLOAD_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*\/pending\/[A-Za-z0-9-]+\.bin$/D';

    /**
     * @param  list<ServerFileChange>  $changes
     * @param  array<int, string>  $downloadUrls  S3 only: change id => pre-signed link
     * @return array<string, array{0: string, 1: int}> remote path => [contents, mode]
     */
    public static function files(array $changes, array $downloadUrls): array
    {
        $files = [];

        foreach ($changes as $change) {
            if ($change->action === FileAction::Write) {
                $files[self::DIR.'/'.$change->id] = [(string) $change->contents, 0600];
            } elseif ($change->action === FileAction::Upload && isset($downloadUrls[$change->id])) {
                $files[self::DIR.'/'.$change->id.'.conf'] = [WorldSync::curlUrl($downloadUrls[$change->id]), 0600];
            }
        }

        return $files;
    }

    /**
     * Uses fetch (and cu for S3) from WorldSync::transferFunctions.
     *
     * @param  list<ServerFileChange>  $changes
     */
    public static function script(array $changes, StorageSettings $storage): string
    {
        if ($changes === []) {
            return '';
        }

        $script = "# The file manager's pending changes (#6116), on the world just unpacked.\n".<<<'SH'
            change_refused() {
                echo "$1 The file manager's changes are kept: discard the one in the way and start again."
                exit 29
            }
            # The folder a change is in must exist (made for a new file) and be inside the server folder.
            change_place() {
                p=$(dirname "$DIR/$1")
                if ! mkdir -p "$p" 2>/dev/null; then change_refused "Couldn't make the folder for $1: a file is in its place."; fi
                case "$(cd "$p" && pwd -P)/" in
                    "$(cd "$DIR" && pwd -P)/"*) ;;
                    *) change_refused "$1 is outside the server folder." ;;
                esac
            }
            change_put() {
                change_place "$1"
                if [ -d "$DIR/$1" ]; then change_refused "Couldn't write $1: it's a folder in the saved world."; fi
                if [ -L "$DIR/$1" ]; then change_refused "Couldn't write $1: it's a link."; fi
                # Written into the old file, so a script keeps its executable bit.
                cat "$2" > "$DIR/$1"
            }
            change_write() { change_put "$2" "$M/changes/$1"; echo "Wrote $2 from the file manager."; }
            change_upload() {
                if ! change_fetch "$1" "$2" "$M/work/change"; then change_refused "Couldn't download the uploaded $5 from world storage."; fi
                if [ "$(wc -c < "$M/work/change" | tr -d ' ')" != "$3" ] || [ "$(sha256sum "$M/work/change" | cut -d " " -f 1)" != "$4" ]; then
                    change_refused "The uploaded $5 isn't the same file any more (its size or SHA-256 differs)."
                fi
                change_put "$5" "$M/work/change"
                echo "Added $5 from the file manager."
            }
            change_folder() {
                change_place "$1"
                if ! mkdir -p "$DIR/$1" 2>/dev/null; then change_refused "Couldn't make the folder $1: a file is in its place."; fi
                echo "Made the folder $1."
            }
            change_delete() {
                if [ -e "$DIR/$1" ]; then
                    change_place "$1"
                    rm -rf "${DIR:?}/${1:?}"
                    echo "Deleted $1."
                fi
            }

            SH
            .($storage->isS3()
                ? "change_fetch() { cu --config \"\$M/changes/\$1.conf\" -o \"\$3\"; }\n"
                : "change_fetch() { fetch \"\$2\" \"\$3\"; }\n");

        foreach ($changes as $change) {
            // Checked when it was saved, and again here: it's about to be root's argument.
            $path = WorldSync::quote(FileManager::cleanPath($change->path));

            $script .= match ($change->action) {
                FileAction::Write => "change_write {$change->id} {$path}\n",
                FileAction::Upload => "change_upload {$change->id} ".self::upload($change)." {$path}\n",
                FileAction::Folder => "change_folder {$path}\n",
                FileAction::Delete => "change_delete {$path}\n",
            };
        }

        return $script."\n";
    }

    private static function upload(ServerFileChange $change): string
    {
        if (preg_match(self::UPLOAD_PATTERN, (string) $change->storage_path) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', (string) $change->sha256) !== 1) {
            throw new InvalidArgumentException("Refusing the upload of change {$change->id}.");
        }

        return WorldSync::quote((string) $change->storage_path)." {$change->size} {$change->sha256}";
    }
}
