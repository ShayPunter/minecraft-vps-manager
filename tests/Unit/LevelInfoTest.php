<?php

namespace Tests\Unit;

use App\Minecraft\LevelInfo;
use PHPUnit\Framework\TestCase;
use Tests\Support\LevelDat;

class LevelInfoTest extends TestCase
{
    public function test_it_reads_the_version_and_every_brand(): void
    {
        $this->assertSame(['version' => '26.4.1', 'brands' => ['vanilla', 'Paper']], LevelInfo::read(LevelDat::make('26.4.1', ['vanilla', 'Paper'])));
    }

    public function test_anything_else_is_not_known(): void
    {
        $level = LevelDat::make('26.4.1', ['vanilla']);

        $this->assertNull(LevelInfo::read(''));
        $this->assertNull(LevelInfo::read('saved by the fake VPS'));
        $this->assertNull(LevelInfo::read(substr($level, 0, 40)), 'A broken gzip.');
        $this->assertNull(LevelInfo::read(substr((string) gzdecode($level), 0, 60)), 'Cut off.');
        $this->assertNull(LevelInfo::read("\x0a\x00\x00\x07\x00\x01a\xff\xff\xff\xff"), 'A length past the end.');
        $this->assertNull(LevelInfo::read(LevelDat::make('26w51a', ['vanilla'], snapshot: true)));
        $this->assertNull(LevelInfo::read(LevelDat::make("26'; rm", ['vanilla'])));
    }

    public function test_deep_nesting_ends(): void
    {
        $this->assertNull(LevelInfo::read("\x0a\x00\x00".str_repeat("\x0a\x00\x01a", 5000)));
        $this->assertNull(LevelInfo::read("\x0a\x00\x00\x09\x00\x01a".str_repeat("\x09\x00\x00\x00\x01", 5000)));
    }
}
