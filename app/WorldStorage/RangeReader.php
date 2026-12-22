<?php

namespace App\WorldStorage;

use Aws\S3\S3Client;
use Closure;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use RuntimeException;

/**
 * Reads parts of a file on world storage (#6116), so the file manager can look inside a 17 GB
 * world without downloading it. SFTP and S3 can do that; the FTP disk can't.
 */
class RangeReader
{
    public function __construct(private readonly WorldStorage $storage) {}

    public static function supports(StorageSettings $settings): bool
    {
        return $settings->driver !== 'ftp';
    }

    /**
     * @return Closure(int, int): string read(offset, length); throws when it gets fewer bytes
     */
    public function open(StorageSettings $settings, string $path): Closure
    {
        $read = match (true) {
            $this->storage->isFake() => $this->fake($settings, $path),
            $settings->isS3() => $this->s3($settings, $path),
            $settings->driver === 'sftp' => $this->sftp($settings, $path),
            default => throw new RuntimeException('FTP storage can\'t read parts of a file.'),
        };

        return function (int $offset, int $length) use ($read, $path): string {
            if ($length <= 0) {
                return '';
            }

            $bytes = $read($offset, $length);

            if (! is_string($bytes) || strlen($bytes) !== $length) {
                throw new RuntimeException("World storage didn't return all of the part asked for from {$path}.");
            }

            return $bytes;
        };
    }

    /**
     * @return Closure(int, int): (string|false)
     */
    private function fake(StorageSettings $settings, string $path): Closure
    {
        $stream = $this->storage->disk($settings)->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("World storage has no file at {$path}.");
        }

        return fn (int $offset, int $length): string|false => stream_get_contents($stream, max(1, $length), $offset);
    }

    /**
     * @return Closure(int, int): (string|false)
     */
    private function sftp(StorageSettings $settings, string $path): Closure
    {
        // Flysystem's own provider: it refuses a server without the pinned host key.
        $connection = SftpConnectionProvider::fromArray($settings->diskConfig())->provideConnection();
        $remote = rtrim($settings->root, '/').'/'.$path;

        return function (int $offset, int $length) use ($connection, $remote): string|false {
            $bytes = $connection->get($remote, false, $offset, $length);

            return is_string($bytes) ? $bytes : false;
        };
    }

    /**
     * @return Closure(int, int): (string|false)
     */
    private function s3(StorageSettings $settings, string $path): Closure
    {
        $client = new S3Client($settings->s3ClientConfig());

        return fn (int $offset, int $length): string => (string) $client->getObject([
            'Bucket' => $settings->bucket,
            'Key' => $settings->objectKey($path),
            'Range' => 'bytes='.$offset.'-'.($offset + $length - 1),
        ])->get('Body');
    }
}
