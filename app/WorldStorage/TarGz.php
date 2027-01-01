<?php

namespace App\WorldStorage;

use App\Servers\ServerFiles;

/**
 * Reads a .tar.gz world or modpack straight through gzip, header by header, without
 * unpacking it: the upload rules (ZipInspector's for zips) and the world's own files
 * (ServerFiles::fromZip's for zips). Understands ustar, GNU long names (L) and pax path
 * records (x); every entry must be a plain file or a folder, so links, devices and fifos
 * are refused. Worlds only come in this way: the first stop saves the folder as a zip.
 */
final class TarGz
{
    private const BLOCK = 512;

    /** A long name or a pax record (#7221): read into memory, and a few hundred bytes in practice. */
    private const MAX_METADATA_BYTES = 1024 * 1024;

    /** The gzip magic bytes, how a .tar.gz starts. */
    public const MAGIC = "\x1f\x8b";

    /**
     * @return int how many entries the archive holds
     *
     * @throws UnsafeArchive
     */
    public static function assertSafe(string $path): int
    {
        $count = 0;

        self::walk($path, function (string $name, string $type) use (&$count): void {
            if (! ZipInspector::isSafeName($name)) {
                throw new UnsafeArchive('The tar.gz has an entry that would unpack outside the server folder ('.mb_substr(str_replace("\0", '\0', $name), 0, 120).').');
            }

            if ($type === 'link') {
                throw new UnsafeArchive("The tar.gz has a link ({$name}), which isn't allowed.");
            }

            if ($type === 'other') {
                throw new UnsafeArchive("The tar.gz has a special file ({$name}), which isn't allowed.");
            }

            $count++;
        });

        if ($count === 0) {
            throw new UnsafeArchive('The tar.gz is empty.');
        }

        return $count;
    }

    /**
     * The managed files (server.properties etc.): at the top, or inside the single folder
     * the archive holds, like ServerFiles::fromZip.
     *
     * @return array<string, string>
     */
    public static function serverFiles(string $path): array
    {
        $tops = [];
        $candidates = [];

        try {
            self::walk($path, function (string $name, string $type, int $size, \Closure $read) use (&$tops, &$candidates): void {
                $name = rtrim($name, '/');
                $parts = explode('/', $name);
                $tops[$parts[0].(count($parts) > 1 || $type === 'dir' ? '/' : '')] = true;

                if ($type === 'file' && $size <= ServerFiles::MAX_BYTES && count($parts) <= 2 && in_array(end($parts), ServerFiles::FILES, true)) {
                    $candidates[$name] = $read();
                }
            });
        } catch (UnsafeArchive) {
            return [];
        }

        $prefix = '';

        if (count($tops) === 1 && str_ends_with((string) array_key_first($tops), '/')) {
            $prefix = (string) array_key_first($tops);
        }

        $files = [];

        foreach (ServerFiles::FILES as $file) {
            $contents = $candidates[$prefix.$file] ?? null;

            if (is_string($contents) && mb_check_encoding($contents, 'UTF-8')) {
                $files[$file] = $contents;
            }
        }

        return $files;
    }

    /**
     * Every entry, in ZipDirectory's shape (#6116); `at` is its number, for fileAt().
     *
     * @return list<array{name: string, dir: bool, size: int, at: int, packed: int, method: int, crc: int}>
     *
     * @throws UnsafeArchive
     */
    public static function entries(string $path): array
    {
        $entries = [];

        self::walk($path, function (string $name, string $type, int $size) use (&$entries): void {
            $entries[] = ['name' => $name, 'dir' => $type === 'dir', 'size' => $size, 'at' => count($entries), 'packed' => 0, 'method' => 0, 'crc' => 0];
        });

        return $entries;
    }

    /**
     * The contents of the entry with this number in entries(). Only for small files.
     *
     * @throws UnsafeArchive
     */
    public static function fileAt(string $path, int $number): string
    {
        $contents = null;
        $i = 0;

        self::walk($path, function (string $name, string $type, int $size, \Closure $read) use (&$contents, &$i, $number): void {
            if ($i++ === $number) {
                $contents = $read();
            }
        });

        return $contents ?? throw new UnsafeArchive('That file is gone from the saved world.');
    }

    /**
     * The same for a file of any size (#6765), a piece at a time into $to.
     *
     * @param  resource  $to
     *
     * @throws UnsafeArchive
     */
    public static function copyFileAt(string $path, int $number, $to): void
    {
        $found = false;
        $i = 0;

        self::walk($path, function (string $name, string $type, int $size, \Closure $read, \Closure $copy) use (&$found, &$i, $number, $to): void {
            if ($i++ === $number) {
                $copy($to);
                $found = true;
            }
        });

        if (! $found) {
            throw new UnsafeArchive('That file is gone from the saved world.');
        }
    }

    /**
     * Calls $entry(name, type, size, read, copy) for each entry; type is file, dir, link or other,
     * read() returns the entry's data (only call it for small files) and copy() writes it to a
     * stream.
     *
     * @param  callable(string, string, int, \Closure(): string, \Closure(resource): void): void  $entry
     *
     * @throws UnsafeArchive when it isn't a readable tar.gz
     */
    private static function walk(string $path, callable $entry): void
    {
        $head = (string) @file_get_contents($path, false, null, 0, 2);

        if ($head !== self::MAGIC) {
            throw new UnsafeArchive('That file isn\'t a tar.gz archive.');
        }

        $gz = @gzopen($path, 'rb');

        if ($gz === false) {
            throw new UnsafeArchive('That file isn\'t a tar.gz archive.');
        }

        try {
            $longName = null;
            $paxPath = null;
            $first = true;
            $total = 0;

            while (true) {
                $header = self::read($gz, self::BLOCK);

                if (strlen($header) < self::BLOCK || trim($header, "\0") === '') {
                    if ($first) {
                        throw new UnsafeArchive('That file isn\'t a tar.gz archive.');
                    }

                    return;
                }

                if (! self::checksumOk($header)) {
                    throw new UnsafeArchive('That file isn\'t a tar.gz archive (a damaged header).');
                }

                $first = false;
                $size = self::size(substr($header, 124, 12));
                $total = UnsafeArchive::addSize($total, $size, 'tar.gz');
                $flag = $header[156];
                $name = rtrim(substr($header, 0, 100), "\0");

                if (substr($header, 257, 6) === "ustar\0") {
                    $prefix = rtrim(substr($header, 345, 155), "\0");
                    $name = $prefix !== '' ? $prefix.'/'.$name : $name;
                }

                $padded = (int) (ceil($size / self::BLOCK) * self::BLOCK);

                // Metadata for the next entry: a GNU long name, a pax record, a global pax header.
                if (in_array($flag, ['L', 'K', 'x', 'g'], true)) {
                    if ($size > self::MAX_METADATA_BYTES) {
                        throw new UnsafeArchive('The tar.gz has a file name or header that is far too long.');
                    }

                    $data = self::read($gz, $padded);

                    if ($flag === 'L') {
                        $longName = rtrim(substr($data, 0, $size), "\0");
                    } elseif ($flag === 'x') {
                        $paxPath = self::paxPath(substr($data, 0, $size)) ?? $paxPath;
                    }

                    continue;
                }

                $name = $paxPath ?? $longName ?? $name;
                $longName = null;
                $paxPath = null;

                $type = match ($flag) {
                    '0', "\0", '7' => 'file',
                    '5' => 'dir',
                    '1', '2' => 'link',
                    default => 'other',
                };

                $consumed = false;
                $read = function () use ($gz, $size, $padded, &$consumed): string {
                    $consumed = true;
                    $data = self::read($gz, $padded);

                    return substr($data, 0, $size);
                };

                $copy = function ($to) use ($gz, $size, $padded, &$consumed): void {
                    $consumed = true;
                    self::copy($gz, $size, $to);
                    self::skip($gz, $padded - $size);
                };

                $entry($name, $type, $size, $read, $copy);

                if (! $consumed) {
                    self::skip($gz, $padded);
                }
            }
        } finally {
            gzclose($gz);
        }
    }

    /**
     * @param  resource  $gz
     */
    private static function read($gz, int $bytes): string
    {
        $data = '';

        while (strlen($data) < $bytes) {
            $chunk = gzread($gz, min(1 << 20, $bytes - strlen($data)));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * @param  resource  $gz
     * @param  resource  $to
     */
    private static function copy($gz, int $bytes, $to): void
    {
        while ($bytes > 0) {
            $chunk = gzread($gz, min(1 << 20, $bytes));

            if ($chunk === false || $chunk === '') {
                throw new UnsafeArchive('That tar.gz ends in the middle of a file.');
            }

            if (fwrite($to, $chunk) !== strlen($chunk)) {
                throw new \RuntimeException('The app\'s disk is full.');
            }

            $bytes -= strlen($chunk);
        }
    }

    /**
     * @param  resource  $gz
     */
    private static function skip($gz, int $bytes): void
    {
        while ($bytes > 0) {
            $chunk = gzread($gz, min(1 << 20, $bytes));

            if ($chunk === false || $chunk === '') {
                throw new UnsafeArchive('That tar.gz ends in the middle of a file.');
            }

            $bytes -= strlen($chunk);
        }
    }

    private static function checksumOk(string $header): bool
    {
        $stored = trim(substr($header, 148, 8), " \0");

        if ($stored === '' || preg_match('/^[0-7]+$/', $stored) !== 1) {
            return false;
        }

        $sum = 0;

        for ($i = 0; $i < self::BLOCK; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
        }

        return $sum === octdec($stored);
    }

    /** Octal, or GNU's base-256 for files over 8 GB. */
    private static function size(string $field): int
    {
        if ((ord($field[0]) & 0x80) !== 0) {
            $size = ord($field[0]) & 0x7F;

            for ($i = 1; $i < 12; $i++) {
                $size = ($size << 8) | ord($field[$i]);
            }

            return $size;
        }

        $octal = trim($field, " \0");

        return $octal === '' ? 0 : (int) octdec($octal);
    }

    private static function paxPath(string $records): ?string
    {
        $path = null;
        $offset = 0;

        while ($offset < strlen($records) && preg_match('/\G(\d+) /', $records, $m, 0, $offset) === 1) {
            $length = (int) $m[1];
            $record = substr($records, $offset + strlen($m[0]), $length - strlen($m[0]) - 1);

            if (str_starts_with($record, 'path=')) {
                $path = substr($record, 5);
            }

            if ($length <= 0) {
                break;
            }

            $offset += $length;
        }

        return $path;
    }
}
