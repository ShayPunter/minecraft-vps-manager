<?php

namespace App\WorldStorage;

use Closure;
use RuntimeException;

/**
 * Reads a zip's index (the central directory at its end) and single small files out of it
 * with a few ranged reads (#6116). ZipArchive needs the whole file on disk. Understands
 * ZIP64, since a saved world can be over 4 GB.
 *
 * @phpstan-type ZipEntry array{name: string, dir: bool, size: int, at: int, packed: int, method: int, crc: int}
 */
final class ZipDirectory
{
    /** The end record, its longest comment, and the ZIP64 locator before it. */
    private const TAIL = 22 + 65535 + 20;

    /** The biggest index read into memory: about 300,000 files. */
    private const MAX_INDEX = 40 * 1024 * 1024;

    private const DAMAGED = 'The saved world\'s zip index can\'t be read.';

    /**
     * @param  Closure(int, int): string  $read
     * @return list<ZipEntry>
     *
     * @throws UnsafeArchive when it isn't a readable zip
     */
    public static function entries(Closure $read, int $size): array
    {
        $tailAt = max(0, $size - self::TAIL);
        $tail = $read($tailAt, $size - $tailAt);
        $end = strrpos($tail, "PK\x05\x06");

        if ($end === false || strlen($tail) - $end < 22) {
            throw new UnsafeArchive(self::DAMAGED);
        }

        $record = self::fields('vcount/Vsize/Vat', substr($tail, $end + 10, 10));
        [$count, $length, $at] = [$record['count'], $record['size'], $record['at']];

        if ($count === 0xFFFF || $length === 0xFFFFFFFF || $at === 0xFFFFFFFF) {
            $locator = $end >= 20 ? substr($tail, $end - 20, 20) : '';

            if (str_starts_with($locator, "PK\x06\x07")) {
                $endAt = self::fields('Pat', substr($locator, 8, 8))['at'];

                if ($endAt < 0 || $endAt + 56 > $size) {
                    throw new UnsafeArchive(self::DAMAGED);
                }

                $big = $read($endAt, 56);

                if (! str_starts_with($big, "PK\x06\x06")) {
                    throw new UnsafeArchive(self::DAMAGED);
                }

                ['size' => $length, 'at' => $at] = self::fields('Psize/Pat', substr($big, 40, 16));
            }
        }

        if ($length > self::MAX_INDEX) {
            throw new UnsafeArchive('The saved world has too many files to list here.');
        }

        if ($at < 0 || $length < 0 || $at + $length > $size) {
            throw new UnsafeArchive(self::DAMAGED);
        }

        return self::parse($at >= $tailAt ? substr($tail, $at - $tailAt, $length) : $read($at, $length));
    }

    /**
     * One file's bytes. Only for small files: the caller checks the size first.
     *
     * @param  Closure(int, int): string  $read
     * @param  ZipEntry  $entry
     *
     * @throws UnsafeArchive when it's stored in a way this can't read, or is damaged
     */
    public static function contents(Closure $read, array $entry): string
    {
        if ($entry['size'] === 0) {
            return '';
        }

        $data = $read(self::dataAt($read, $entry), $entry['packed']);
        $contents = match ($entry['method']) {
            0 => $data,
            8 => @gzinflate($data, $entry['size']),
            default => throw new UnsafeArchive('That file is packed in a way the file manager can\'t read.'),
        };

        if (! is_string($contents) || strlen($contents) !== $entry['size'] || crc32($contents) !== $entry['crc']) {
            throw new UnsafeArchive('That file is damaged in the saved world.');
        }

        return $contents;
    }

    /**
     * The same for a file of any size (#6765), a piece at a time into $to.
     *
     * @param  Closure(int, int): string  $read
     * @param  ZipEntry  $entry
     * @param  resource  $to
     *
     * @throws UnsafeArchive when it's stored in a way this can't read, or is damaged
     */
    public static function copy(Closure $read, array $entry, $to): void
    {
        if ($entry['size'] === 0) {
            return;
        }

        $inflate = match ($entry['method']) {
            0 => null,
            8 => inflate_init(ZLIB_ENCODING_RAW),
            default => throw new UnsafeArchive('That file is packed in a way the file manager can\'t read.'),
        };
        $at = self::dataAt($read, $entry);
        $end = $at + $entry['packed'];
        $crc = hash_init('crc32b');
        $size = 0;

        while ($at < $end) {
            $data = $read($at, min(4 << 20, $end - $at));
            $at += strlen($data);

            // Deflate packs up to about 1000 times, so what's unpacked at once stays small too.
            foreach ($inflate === null ? [$data] : str_split($data, 16 << 10) as $part) {
                $piece = $inflate instanceof \InflateContext ? @inflate_add($inflate, $part) : $part;

                if (! is_string($piece) || ($size += strlen($piece)) > $entry['size']) {
                    throw new UnsafeArchive('That file is damaged in the saved world.');
                }

                hash_update($crc, $piece);

                if (fwrite($to, $piece) !== strlen($piece)) {
                    throw new RuntimeException('The app\'s disk is full.');
                }
            }
        }

        if ($size !== $entry['size'] || hexdec(hash_final($crc)) !== $entry['crc']) {
            throw new UnsafeArchive('That file is damaged in the saved world.');
        }
    }

    /**
     * Where a file's data starts: its own header has names of its own length.
     *
     * @param  Closure(int, int): string  $read
     * @param  ZipEntry  $entry
     */
    private static function dataAt(Closure $read, array $entry): int
    {
        // Deflate never grows a file by more than a few bytes per block of 16 KB.
        if ($entry['packed'] > $entry['size'] + intdiv($entry['size'], 1000) + 1024) {
            throw new UnsafeArchive('That file is damaged in the saved world.');
        }

        $header = $read($entry['at'], 30);

        if (! str_starts_with($header, "PK\x03\x04")) {
            throw new UnsafeArchive('That file is damaged in the saved world.');
        }

        $lengths = self::fields('vname/vextra', substr($header, 26, 4));

        return $entry['at'] + 30 + $lengths['name'] + $lengths['extra'];
    }

    /**
     * @return list<ZipEntry>
     */
    private static function parse(string $index): array
    {
        $entries = [];
        $offset = 0;
        $total = strlen($index);

        while ($offset + 46 <= $total) {
            if (substr_compare($index, "PK\x01\x02", $offset, 4) !== 0) {
                break;
            }

            $f = self::fields('vflags/vmethod/Vtime/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Vat', substr($index, $offset + 8, 38));
            $name = substr($index, $offset + 46, $f['name']);
            $extra = substr($index, $offset + 46 + $f['name'], $f['extra']);
            $offset += 46 + $f['name'] + $f['extra'] + $f['comment'];

            if ($offset > $total) {
                throw new UnsafeArchive(self::DAMAGED);
            }

            ['name' => $name, 'size' => $size, 'packed' => $packed, 'at' => $at] = self::withExtra($extra, $name, $f['size'], $f['packed'], $f['at']);

            $entries[] = [
                'name' => $name,
                'dir' => str_ends_with($name, '/'),
                'size' => $size,
                'at' => $at,
                'packed' => $packed,
                // Encrypted (bit 0) counts as a method nothing here reads.
                'method' => ($f['flags'] & 1) === 1 ? -1 : $f['method'],
                'crc' => $f['crc'],
            ];
        }

        if ($offset !== $total) {
            throw new UnsafeArchive(self::DAMAGED);
        }

        return $entries;
    }

    /**
     * ZIP64 sizes (id 1) and Info-ZIP's UTF-8 name (id 0x7075), when an entry has them.
     *
     * @return array{name: string, size: int, packed: int, at: int}
     */
    private static function withExtra(string $extra, string $name, int $size, int $packed, int $at): array
    {
        $offset = 0;

        while ($offset + 4 <= strlen($extra)) {
            $head = self::fields('vid/vlength', substr($extra, $offset, 4));
            $data = substr($extra, $offset + 4, $head['length']);
            $offset += 4 + $head['length'];

            if ($head['id'] === 1) {
                // Only the fields that didn't fit, in this order.
                foreach (['size', 'packed', 'at'] as $field) {
                    if ($$field === 0xFFFFFFFF && strlen($data) >= 8) {
                        $$field = self::fields('Pvalue', substr($data, 0, 8))['value'];
                        $data = substr($data, 8);
                    }
                }
            } elseif ($head['id'] === 0x7075 && strlen($data) > 5 && $data[0] === "\x01"
                && self::fields('Vcrc', substr($data, 1, 4))['crc'] === crc32($name)) {
                $name = substr($data, 5);
            }
        }

        return ['name' => $name, 'size' => $size, 'packed' => $packed, 'at' => $at];
    }

    /**
     * @return array<string, int>
     */
    private static function fields(string $format, string $bytes): array
    {
        $values = @unpack($format, $bytes);

        if ($values === false) {
            throw new UnsafeArchive(self::DAMAGED);
        }

        /** @var array<string, int> $values */
        return $values;
    }
}
