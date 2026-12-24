<?php

namespace App\Minecraft;

/**
 * What a world's level.dat says about itself (#6553): the Minecraft version that last saved it
 * and every server brand that ever did ("vanilla", "Paper", "fabric"). It's gzipped NBT; only
 * the few tags needed are kept, the rest is skipped.
 */
final class LevelInfo
{
    /** Unpacked, level.dat is a few KB to a few MB (modded registries). */
    private const MAX_BYTES = 16 * 1024 * 1024;

    private const MAX_DEPTH = 64;

    private int $at = 0;

    private ?string $version = null;

    private bool $snapshot = false;

    /** @var list<string> */
    private array $brands = [];

    private function __construct(private readonly string $bytes) {}

    /**
     * Null when it isn't a level.dat this can read, or it names no release version.
     *
     * @return array{version: string, brands: list<string>}|null
     */
    public static function read(string $contents): ?array
    {
        $bytes = str_starts_with($contents, "\x1f\x8b") ? @gzdecode($contents, self::MAX_BYTES) : $contents;

        if (! is_string($bytes) || $bytes === '' || $bytes[0] !== "\x0a") {
            return null;
        }

        $level = new self($bytes);

        try {
            $level->at = 1;
            $level->text();
            $level->compound('', 0);
        } catch (\UnexpectedValueException) {
            return null;
        }

        if ($level->version === null || $level->snapshot || preg_match(InstallPlan::VERSION_PATTERN, $level->version) !== 1) {
            return null;
        }

        return ['version' => $level->version, 'brands' => array_values(array_unique($level->brands))];
    }

    private function compound(string $path, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('Nested too deep.');
        }

        while (($type = ord($this->take(1))) !== 0) {
            $this->value($type, $path.'/'.$this->text(), $depth);
        }
    }

    private function value(int $type, string $path, int $depth): void
    {
        switch ($type) {
            case 1:
                $byte = ord($this->take(1));
                $this->snapshot = $this->snapshot || ($path === '/Data/Version/Snapshot' && $byte !== 0);
                break;
            case 2: $this->take(2);
                break;
            case 3:
            case 5: $this->take(4);
                break;
            case 4:
            case 6: $this->take(8);
                break;
            case 7: $this->take($this->int());
                break;
            case 8:
                $text = $this->text();

                if ($path === '/Data/Version/Name') {
                    $this->version = $text;
                } elseif ($path === '/Data/ServerBrands/') {
                    $this->brands[] = $text;
                }
                break;
            case 9:
                $of = ord($this->take(1));

                for ($i = $this->int(); $i > 0; $i--) {
                    if ($of === 0) {
                        break;
                    }

                    $this->value($of, $path.'/', $depth + 1);
                }
                break;
            case 10: $this->compound($path, $depth + 1);
                break;
            case 11: $this->take($this->int() * 4);
                break;
            case 12: $this->take($this->int() * 8);
                break;
            default: throw new \UnexpectedValueException("Unknown tag {$type}.");
        }

        if ($depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('Nested too deep.');
        }
    }

    private function text(): string
    {
        $length = (ord($this->take(1)) << 8) | ord($this->take(1));

        return $this->take($length);
    }

    private function int(): int
    {
        /** @var array{1: int} $value */
        $value = unpack('N', $this->take(4));

        if ($value[1] > self::MAX_BYTES) {
            throw new \UnexpectedValueException('Longer than the file.');
        }

        return $value[1];
    }

    private function take(int $length): string
    {
        if ($this->at + $length > strlen($this->bytes)) {
            throw new \UnexpectedValueException('Ends too soon.');
        }

        $part = substr($this->bytes, $this->at, $length);
        $this->at += $length;

        return $part;
    }
}
