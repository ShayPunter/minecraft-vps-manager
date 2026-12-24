<?php

namespace Tests\Support;

/**
 * A level.dat as Minecraft writes it (gzipped NBT), with the tags LevelInfo reads and a few it
 * must skip.
 */
final class LevelDat
{
    /**
     * @param  list<string>  $brands
     */
    public static function make(string $version, array $brands, bool $snapshot = false): string
    {
        $list = "\x08".pack('N', count($brands)).implode('', array_map(self::text(...), $brands));

        return (string) gzencode("\x0a".self::text('')
            ."\x0a".self::text('Data')
            ."\x04".self::text('Time').pack('J', 1200)
            ."\x0b".self::text('numbers').pack('N', 2).pack('NN', 1, 2)
            ."\x09".self::text('empty')."\x00".pack('N', 0)
            ."\x09".self::text('ServerBrands').$list
            ."\x0a".self::text('Version')
            ."\x08".self::text('Name').self::text($version)
            ."\x01".self::text('Snapshot').($snapshot ? "\x01" : "\x00")
            ."\x00"
            ."\x08".self::text('LevelName').self::text('Name')
            ."\x00\x00");
    }

    private static function text(string $text): string
    {
        return pack('n', strlen($text)).$text;
    }
}
