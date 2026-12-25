<?php

namespace App\WorldStorage;

use App\Servers\ServerFiles;
use ZipArchive;

/**
 * The archive formats a world can come in: zip, and tar.gz (also .tgz). The stored file's
 * name ends with its format, which is how prepare.sh knows how to unpack it; the first
 * stop always saves a zip.
 */
final class ArchiveFormat
{
    public const ZIP = 'zip';

    public const TAR_GZ = 'tar.gz';

    /** Accepted file name endings, for patterns. */
    public const SUFFIX_PATTERN = '(?:zip|tar\.gz|tgz)';

    public const ZIP_MAGIC = "PK\x03\x04";

    /** What the admin is told the app takes. */
    public const ACCEPTED = '.zip or .tar.gz';

    public static function fromName(string $name): ?string
    {
        $name = strtolower($name);

        return match (true) {
            str_ends_with($name, '.zip') => self::ZIP,
            str_ends_with($name, '.tar.gz'), str_ends_with($name, '.tgz') => self::TAR_GZ,
            default => null,
        };
    }

    /** By the file's first bytes, whatever it is called. */
    public static function sniff(string $path): ?string
    {
        return self::fromHead((string) @file_get_contents($path, false, null, 0, 4));
    }

    public static function fromHead(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, self::ZIP_MAGIC) => self::ZIP,
            str_starts_with($head, TarGz::MAGIC) => self::TAR_GZ,
            default => null,
        };
    }

    /**
     * @throws UnsafeArchive
     */
    public static function assertSafe(string $path): string
    {
        $format = self::sniff($path);

        match ($format) {
            self::ZIP => ZipInspector::assertSafe($path),
            self::TAR_GZ => TarGz::assertSafe($path),
            default => throw new UnsafeArchive('That file isn\'t a zip or tar.gz archive.'),
        };

        return $format;
    }

    /**
     * Whether there's a world in it (#6731), for a file that passed assertSafe(). Null = can't tell.
     */
    public static function hasLevel(string $path): ?bool
    {
        if (self::sniff($path) === self::TAR_GZ) {
            foreach (TarGz::entries($path) as $entry) {
                if (basename($entry['name']) === 'level.dat') {
                    return true;
                }
            }

            return false;
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            return $zip->locateName('level.dat', ZipArchive::FL_NODIR) !== false;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, string>
     */
    public static function serverFiles(string $path): array
    {
        return match (self::sniff($path)) {
            self::ZIP => ServerFiles::fromZip($path),
            self::TAR_GZ => TarGz::serverFiles($path),
            default => [],
        };
    }
}
