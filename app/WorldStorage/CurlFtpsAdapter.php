<?php

namespace App\WorldStorage;

use CurlHandle;
use Generator;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;

/**
 * FTPS world storage through curl (#7198). PHP's own FTP functions, which league/flysystem-ftp
 * uses, can't check a TLS certificate, so anyone on the way could pose as the storage server and
 * be given the login. Here curl refuses a certificate that isn't valid for the host before it
 * sends the user name, on the control and on every data connection.
 *
 * FTP commands (sizes, dates, deletes, renames) share one connection that never leaves the login
 * folder, so their paths can be relative to it. Each transfer and listing has its own.
 */
final class CurlFtpsAdapter implements FilesystemAdapter
{
    /** curl's codes for a certificate it won't accept (51 is the older one, 83 a wrong issuer). */
    private const CERTIFICATE_ERRORS = [51, CURLE_SSL_CACERT, 83];

    /** "Command not known": a server without MLSD (vsftpd) answers one of these. */
    private const NOT_KNOWN = [500, 501, 502, 504];

    private ?CurlHandle $commands = null;

    private bool $mlsd = true;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
        private readonly string $root,
        private readonly ?string $caFile = null,
        private readonly int $connectTimeout = 20,
    ) {}

    /**
     * Connect and sign in, nothing else.
     *
     * @throws FtpsFailed
     */
    public function signIn(): void
    {
        $this->command(['NOOP']);
    }

    public function fileExists(string $path): bool
    {
        try {
            $this->size($path);

            return true;
        } catch (FtpsFailed $e) {
            if ($e->reply === 550) {
                return false;
            }

            // Not "it's gone": the server couldn't be asked.
            throw UnableToCheckExistence::forLocation($path, $e);
        }
    }

    public function directoryExists(string $path): bool
    {
        try {
            $this->rawList($path);

            return true;
        } catch (FtpsFailed $e) {
            if ($e->curl === CURLE_FTP_ACCESS_DENIED) {
                return false;
            }

            throw UnableToCheckExistence::forLocation($path, $e);
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $stream = self::temp();
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $this->writeStream($path, $stream, $config);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $contents
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        try {
            $this->run($this->handle($this->url($path), [
                CURLOPT_UPLOAD => true,
                CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
                CURLOPT_READFUNCTION => function (CurlHandle $curl, mixed $unused, int $length) use ($contents): string {
                    // A filter can hold bytes back: an empty read only means the end at the end.
                    do {
                        $bytes = fread($contents, max(1, $length));
                    } while ($bytes === '' && ! feof($contents));

                    return $bytes === false ? '' : $bytes;
                },
            ]));
        } catch (FtpsFailed $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function read(string $path): string
    {
        $stream = $this->readStream($path);

        try {
            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return resource
     */
    public function readStream(string $path)
    {
        $stream = self::temp();

        try {
            $this->run($this->handle($this->url($path), [
                CURLOPT_WRITEFUNCTION => fn (CurlHandle $curl, string $bytes): int => (int) fwrite($stream, $bytes),
            ]));
        } catch (FtpsFailed $e) {
            fclose($stream);

            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }

        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        try {
            $this->command(['DELE '.$this->path($path)]);
        } catch (FtpsFailed $e) {
            if ($e->reply === 550 && ! $this->fileExists($path)) {
                return;
            }

            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function deleteDirectory(string $path): void
    {
        if (! $this->directoryExists($path)) {
            return;
        }

        $folders = [$path];

        try {
            foreach ($this->listContents($path, true) as $item) {
                $item->isDir() ? $folders[] = $item->path() : $this->delete($item->path());
            }

            rsort($folders);
            $this->command(array_map(fn (string $folder): string => 'RMD '.$this->path($folder), $folders));
        } catch (FtpsFailed $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        $made = '';

        try {
            foreach (explode('/', trim($path, '/')) as $part) {
                $made = ltrim("{$made}/{$part}", '/');

                if (! $this->directoryExists($made)) {
                    // The base folder may not be there yet either.
                    $this->command(['*MKD '.$this->path(''), 'MKD '.$this->path($made)]);
                }
            }
        } catch (FtpsFailed $e) {
            throw UnableToCreateDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'not supported on FTPS storage');
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'not supported on FTPS storage');
    }

    public function mimeType(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::mimeType($path, 'not supported on FTPS storage');
    }

    public function lastModified(string $path): FileAttributes
    {
        try {
            $reply = $this->ask('MDTM '.$this->path($path));
        } catch (FtpsFailed $e) {
            throw UnableToRetrieveMetadata::lastModified($path, $e->getMessage(), $e);
        }

        return new FileAttributes($path, null, null, self::time($reply)
            ?? throw UnableToRetrieveMetadata::lastModified($path, 'the server gave no date'));
    }

    public function fileSize(string $path): FileAttributes
    {
        try {
            return new FileAttributes($path, $this->size($path));
        } catch (FtpsFailed $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage(), $e);
        }
    }

    /**
     * @return Generator<int, StorageAttributes>
     */
    public function listContents(string $path, bool $deep): Generator
    {
        $path = trim($path, '/');

        try {
            $items = $this->rawList($path);
        } catch (FtpsFailed $e) {
            // A folder that isn't there has nothing in it, as with the other disks.
            if ($e->curl === CURLE_FTP_ACCESS_DENIED) {
                return;
            }

            throw UnableToListContents::atLocation($path, $deep, $e);
        }

        foreach ($items as [$name, $folder, $size, $modified]) {
            $at = ltrim("{$path}/{$name}", '/');

            if (! $folder) {
                yield new FileAttributes($at, $size, null, $modified);

                continue;
            }

            yield new DirectoryAttributes($at, null, $modified);

            if ($deep) {
                foreach ($this->listContents($at, true) as $item) {
                    yield $item;
                }
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $parent = dirname($destination);

            if ($parent !== '.') {
                $this->createDirectory($parent, $config);
            }

            $this->command(['RNFR '.$this->path($source), 'RNTO '.$this->path($destination)]);
        } catch (FtpsFailed $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $stream = $this->readStream($source);
            $this->writeStream($destination, $stream, $config);
            fclose($stream);
        } catch (UnableToReadFile|UnableToWriteFile $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    /**
     * @throws FtpsFailed
     */
    private function size(string $path): int
    {
        // Some servers only give a size in binary mode.
        $reply = $this->ask('SIZE '.$this->path($path), ['TYPE I']);

        return ctype_digit($reply) ? (int) $reply : throw new FtpsFailed('the server gave no size', 0, 0);
    }

    /**
     * What's in a folder: [name, is a folder, bytes, modified].
     *
     * @return list<array{0: string, 1: bool, 2: int|null, 3: int|null}>
     *
     * @throws FtpsFailed
     */
    private function rawList(string $path): array
    {
        $url = rtrim($this->url($path), '/').'/';

        if ($this->mlsd) {
            try {
                return self::parseMlsd($this->run($this->handle($url, [CURLOPT_CUSTOMREQUEST => 'MLSD'])));
            } catch (FtpsFailed $e) {
                if (! in_array($e->reply, self::NOT_KNOWN, true)) {
                    throw $e;
                }

                $this->mlsd = false;
            }
        }

        return self::parseList($this->run($this->handle($url, [CURLOPT_CUSTOMREQUEST => 'LIST -a'])));
    }

    /**
     * "type=file;size=12;modify=20261228170300; world.zip" lines (RFC 3659).
     *
     * @return list<array{0: string, 1: bool, 2: int|null, 3: int|null}>
     */
    public static function parseMlsd(string $listing): array
    {
        $items = [];

        foreach (preg_split('/\r?\n/', $listing) ?: [] as $line) {
            [$facts, $name] = array_pad(explode(' ', $line, 2), 2, '');
            preg_match_all('/([a-z.]+)=([^;]*);/', strtolower($facts), $m);
            $fact = array_combine($m[1], $m[2]);
            $type = $fact['type'] ?? '';

            // Not the folder itself, its parent, or a link.
            if ($name !== '' && in_array($type, ['file', 'dir'], true)) {
                $size = $fact['size'] ?? '';
                $items[] = [$name, $type === 'dir', $type === 'file' && ctype_digit($size) ? (int) $size : null, self::time($fact['modify'] ?? '')];
            }
        }

        return $items;
    }

    /**
     * "-rw-r--r-- 1 1000 1000 12 Dec 28 17:03 world.zip" lines. The date has no year or no time, so it's left out.
     *
     * @return list<array{0: string, 1: bool, 2: int|null, 3: int|null}>
     */
    public static function parseList(string $listing): array
    {
        $items = [];

        foreach (preg_split('/\r?\n/', $listing) ?: [] as $line) {
            if (preg_match('/^([d-])\S{9,}\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\S+\s+\d+\s+[\d:]+ (.+)$/', $line, $m) !== 1 || in_array($m[3], ['.', '..'], true)) {
                continue;
            }

            $items[] = [$m[3], $m[1] === 'd', $m[1] === 'd' ? null : (int) $m[2], null];
        }

        return $items;
    }

    /** An FTP "20261228170300" (UTC). */
    private static function time(string $value): ?int
    {
        $time = preg_match('/^\d{14}/', $value, $m) === 1 ? \DateTimeImmutable::createFromFormat('!YmdHis', $m[0], new \DateTimeZone('UTC')) : false;

        return $time === false ? null : $time->getTimestamp();
    }

    /**
     * One command's answer: the text after "213 ".
     *
     * @param  list<string>  $before
     *
     * @throws FtpsFailed
     */
    private function ask(string $command, array $before = []): string
    {
        $answer = '';

        $this->command([...$before, $command], function (CurlHandle $curl, string $line) use (&$answer): int {
            if (str_starts_with($line, '213 ')) {
                $answer = trim(substr($line, 4));
            }

            return strlen($line);
        });

        return $answer;
    }

    /**
     * @param  list<string>  $commands  a leading * means it may fail
     *
     * @throws FtpsFailed
     */
    private function command(array $commands, ?callable $onReply = null): void
    {
        $this->commands ??= $this->handle("ftp://{$this->host}:{$this->port}/", [CURLOPT_NOBODY => true]);

        curl_setopt($this->commands, CURLOPT_QUOTE, $commands);
        curl_setopt($this->commands, CURLOPT_HEADERFUNCTION, $onReply ?? fn (CurlHandle $curl, string $line): int => strlen($line));

        $this->run($this->commands);
    }

    /**
     * @param  array<int, mixed>  $options
     *
     * @throws FtpsFailed
     */
    private function handle(string $url, array $options): CurlHandle
    {
        // Each would end a command and start another one.
        if (preg_match('/[\r\n\0]/', $this->username.$this->password) === 1) {
            throw new FtpsFailed('the user or password has a line break in it', 0, 0);
        }

        $curl = curl_init();
        // The call's own options come last: RETURNTRANSFER after a WRITEFUNCTION would undo it.
        curl_setopt_array($curl, array_replace([
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS => CURLPROTO_FTP,
            CURLOPT_USERNAME => $this->username,
            CURLOPT_PASSWORD => $this->password,
            // The whole point: TLS before the login and on the data, with a certificate for this host.
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            // No limit on the whole transfer (worlds are big), only on one that stands still.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_SERVER_RESPONSE_TIMEOUT => 60,
        ], $this->caFile !== null ? [CURLOPT_CAINFO => $this->caFile] : [], $options));

        return $curl;
    }

    /**
     * @throws FtpsFailed
     */
    private function run(CurlHandle $curl): string
    {
        $result = curl_exec($curl);
        $code = curl_errno($curl);

        if ($code === CURLE_OK) {
            return is_string($result) ? $result : '';
        }

        $message = curl_error($curl) ?: (string) curl_strerror($code);

        if (in_array($code, self::CERTIFICATE_ERRORS, true)) {
            throw new FtpsFailed("The certificate of {$this->host} can't be trusted, so the login wasn't sent ({$message}). "
                ."It must be valid for {$this->host} and come from a known certificate authority. SFTP and S3 don't need one.", $code, 0, certificate: true);
        }

        throw new FtpsFailed($message, $code, (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
    }

    /**
     * A path for a command, from the login folder (or from the top for a base folder like /home/worlds).
     *
     * @throws FtpsFailed
     */
    private function path(string $path): string
    {
        $path = trim($path, '/');
        $full = rtrim($this->root, '/').($path === '' ? '' : '/'.$path);

        if (preg_match('/[\r\n\0]/', $full) === 1) {
            throw new FtpsFailed('a name has a line break in it', 0, 0);
        }

        return $full;
    }

    /**
     * @throws FtpsFailed
     */
    private function url(string $path): string
    {
        $full = $this->path($path);
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', ltrim($full, '/'))));

        return "ftp://{$this->host}:{$this->port}/".(str_starts_with($full, '/') ? '%2F' : '').$encoded;
    }

    /**
     * @return resource
     */
    private static function temp()
    {
        return fopen('php://temp', 'w+b') ?: throw new FtpsFailed('no temporary file', 0, 0);
    }
}
