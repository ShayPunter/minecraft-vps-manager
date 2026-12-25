<?php

namespace Tests\Unit;

use App\WorldStorage\ArchiveIndex;
use App\WorldStorage\UnsafeArchive;
use App\WorldStorage\ZipDirectory;
use Closure;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Listing a zip and reading one file from it with ranged reads (#6116).
 */
class ZipDirectoryTest extends TestCase
{
    /** @var list<array{0: int, 1: int}> */
    private array $reads = [];

    /**
     * @return Closure(int, int): string
     */
    private function reader(string $bytes): Closure
    {
        return function (int $offset, int $length) use ($bytes): string {
            $this->reads[] = [$offset, $length];
            $this->assertLessThanOrEqual(strlen($bytes), $offset + $length, 'Read past the end.');

            return substr($bytes, $offset, $length);
        };
    }

    /**
     * @param  array<string, string|null>  $entries  null = a folder
     */
    private function zip(array $entries, string $comment = '', int $method = ZipArchive::CM_DEFLATE): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mvm-zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $contents) {
            if ($contents === null) {
                $zip->addEmptyDir($name);
            } else {
                $zip->addFromString($name, $contents);
                $zip->setCompressionName($name, $method);
            }
        }

        $zip->setArchiveComment($comment);
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    public function test_it_lists_a_big_zip_and_reads_one_file_without_the_rest(): void
    {
        $config = str_repeat("view-distance: 10\n", 200);
        $bytes = $this->zip(['world/region/r.0.0.mca' => random_bytes(3_000_000), 'config/paper.yml' => $config, 'plugins/' => null, 'empty.txt' => ''], 'a comment');

        $entries = ZipDirectory::entries($this->reader($bytes), strlen($bytes));
        $byName = array_column($entries, null, 'name');

        $this->assertSame(['world/region/r.0.0.mca', 'config/paper.yml', 'plugins/', 'empty.txt'], array_column($entries, 'name'));
        $this->assertSame(3_000_000, $byName['world/region/r.0.0.mca']['size']);
        $this->assertTrue($byName['plugins/']['dir']);
        $this->assertSame($config, ZipDirectory::contents($this->reader($bytes), $byName['config/paper.yml']));
        $this->assertSame('', ZipDirectory::contents($this->reader($bytes), $byName['empty.txt']));
        $this->assertLessThan(100_000, array_sum(array_column($this->reads, 1)));
    }

    public function test_a_file_of_any_size_is_copied_out(): void
    {
        $files = [
            'noise.jar' => random_bytes(5_000_000),
            // Packs about 1000 times: the unpacked pieces stay small.
            'zeros.bin' => str_repeat("\0", 30_000_000),
            'empty.txt' => '',
        ];

        foreach ([ZipArchive::CM_DEFLATE, ZipArchive::CM_STORE] as $method) {
            $bytes = $this->zip($files, method: $method);

            foreach (ZipDirectory::entries($this->reader($bytes), strlen($bytes)) as $entry) {
                $to = fopen('php://temp', 'w+b');
                ZipDirectory::copy($this->reader($bytes), $entry, $to);
                rewind($to);
                $this->assertSame(hash('sha256', $files[$entry['name']]), hash('sha256', (string) stream_get_contents($to)), $entry['name']);
            }
        }
    }

    public function test_a_damaged_file_is_not_copied_out(): void
    {
        $bytes = $this->zip(['a.jar' => random_bytes(50_000)], method: ZipArchive::CM_STORE);
        $entry = ZipDirectory::entries($this->reader($bytes), strlen($bytes))[0];
        $flipped = substr_replace($bytes, chr(ord($bytes[20_000]) ^ 1), 20_000, 1);
        $bomb = $this->zip(['a.jar' => str_repeat('a', 5_000_000)]);
        $small = [...ZipDirectory::entries($this->reader($bomb), strlen($bomb))[0], 'size' => 6000];

        foreach ([[$flipped, $entry], [$bomb, $small]] as [$from, $what]) {
            $to = fopen('php://temp', 'w+b');

            try {
                ZipDirectory::copy($this->reader($from), $what, $to);
                $this->fail('It was copied.');
            } catch (UnsafeArchive $e) {
                $this->assertStringContainsString('damaged', $e->getMessage());
                // A bomb stops at the size it said, not when it's all unpacked.
                $this->assertLessThanOrEqual(50_000, ftell($to));
            }
        }
    }

    public function test_a_stored_file_is_read_too(): void
    {
        $bytes = $this->zip(['a.txt' => 'as it is'], method: ZipArchive::CM_STORE);
        $entries = ZipDirectory::entries($this->reader($bytes), strlen($bytes));

        $this->assertSame('as it is', ZipDirectory::contents($this->reader($bytes), $entries[0]));
    }

    public function test_an_index_bigger_than_the_tail_gets_its_own_read(): void
    {
        $files = [];

        for ($i = 0; $i < 2000; $i++) {
            $files["mods/config/a-rather-long-file-name-for-a-setting-{$i}.json"] = '{}';
        }

        $bytes = $this->zip($files);
        $this->assertCount(2000, ZipDirectory::entries($this->reader($bytes), strlen($bytes)));
        $this->assertCount(2, $this->reads);
    }

    /**
     * Built by hand: a real one would be over 4 GB. Sizes, offset and index place are all in
     * the ZIP64 records, and the ordinary fields hold FFFFFFFF.
     */
    public function test_zip64_records_are_followed(): void
    {
        $name = 'server.properties';
        $data = "motd=big\n";
        $before = str_repeat('x', 100);
        $local = "PK\x03\x04".pack('vvvvvVVVvv', 45, 0, 0, 0, 0, crc32($data), 0xFFFFFFFF, 0xFFFFFFFF, strlen($name), 0).$name.$data;
        $extra = pack('vvPPP', 1, 24, strlen($data), strlen($data), strlen($before));
        $central = "PK\x01\x02".pack('vvvvvvVVVvvvvvVV', 45, 45, 0, 0, 0, 0, crc32($data), 0xFFFFFFFF, 0xFFFFFFFF, strlen($name), strlen($extra), 0, 0, 0, 0, 0xFFFFFFFF).$name.$extra;
        $at = strlen($before.$local);
        $end64 = "PK\x06\x06".pack('PvvVVPPPP', 44, 45, 45, 0, 0, 1, 1, strlen($central), $at);
        $locator = "PK\x06\x07".pack('VPV', 0, $at + strlen($central), 1);
        $end = "PK\x05\x06".pack('vvvvVVv', 0, 0, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0);
        $bytes = $before.$local.$central.$end64.$locator.$end;

        $entries = ZipDirectory::entries($this->reader($bytes), strlen($bytes));

        $this->assertSame([$name, strlen($data), strlen($before)], [$entries[0]['name'], $entries[0]['size'], $entries[0]['at']]);
        $this->assertSame($data, ZipDirectory::contents($this->reader($bytes), $entries[0]));
    }

    public function test_damaged_zips_are_refused(): void
    {
        $bytes = $this->zip(['a.txt' => str_repeat('hello ', 50)]);
        $entries = ZipDirectory::entries($this->reader($bytes), strlen($bytes));
        $flipped = substr_replace($bytes, 'XXXX', $entries[0]['at'] + 30 + 5 + 2, 4);

        foreach ([
            fn () => ZipDirectory::contents($this->reader($flipped), $entries[0]),
            fn () => ZipDirectory::entries($this->reader('not a zip at all'), 16),
            fn () => ZipDirectory::entries($this->reader(''), 0),
            // An index that claims to be longer than the file.
            fn () => ZipDirectory::entries($this->reader("PK\x05\x06".pack('vvvvVVv', 0, 0, 1, 1, 5000, 0, 0)), 22),
        ] as $i => $try) {
            try {
                $try();
                $this->fail("Case {$i} was accepted.");
            } catch (UnsafeArchive) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_index_shows_the_folder_the_way_a_start_unpacks_it(): void
    {
        $index = fn (array $names): ArchiveIndex => new ArchiveIndex(array_map(fn (string $name): array => [
            'name' => $name, 'dir' => str_ends_with($name, '/'), 'size' => 5, 'at' => 0, 'packed' => 5, 'method' => 0, 'crc' => 0,
        ], $names));

        // One folder in the zip: what's inside it. Folders without an entry of their own count.
        $inside = $index(['Pack/run.sh', 'Pack/config/a/b.toml']);
        $this->assertSame(['config' => null, 'run.sh' => 5], $inside->children(''));
        $this->assertSame(['a' => null], $inside->children('config'));
        $this->assertTrue($inside->isFolder('config/a'));
        $this->assertTrue($inside->isFile('config/a/b.toml'));

        // A tar of "." and a lone file at the top.
        $this->assertSame(['world' => null, 'run.sh' => 5], $index(['./', './run.sh', './world/level.dat'])->children(''));
        $this->assertSame(['only.txt' => 5], $index(['only.txt'])->children(''));
        // A folder called "0" is a folder like any other.
        $this->assertSame(['x' => 5], $index(['0/x', 'a'])->children('0'));
    }
}
