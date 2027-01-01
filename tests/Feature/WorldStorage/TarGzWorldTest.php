<?php

namespace Tests\Feature\WorldStorage;

use App\Models\Server;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\WorldSync;
use App\WorldStorage\ArchiveFormat;
use App\WorldStorage\Archives;
use App\WorldStorage\Links\FakeLinkFetcher;
use App\WorldStorage\StorageSettings;
use App\WorldStorage\TarGz;
use App\WorldStorage\UnsafeArchive;
use App\WorldStorage\ZipInspector;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

/**
 * tar.gz worlds: accepted by every way in (upload, direct S3 upload, import folder, link),
 * checked with the zip rules, stored under their own ending so prepare.sh unpacks them
 * with tar. The first stop saves the folder as a zip, as for any world.
 */
class TarGzWorldTest extends WorldStorageTestCase
{
    /**
     * One tar entry: a ustar header (type 0 file, 5 folder, 1 hard link, 2 symlink, 3 device,
     * L GNU long name, x pax record) and its data padded to 512 bytes.
     */
    public static function entry(string $name, string $data = '', string $type = '0', string $link = ''): string
    {
        $header = str_pad(substr($name, 0, 100), 100, "\0")
            .str_pad('0000644', 8, "\0")
            .str_pad('0001750', 8, "\0")
            .str_pad('0001750', 8, "\0")
            .str_pad(sprintf('%011o', strlen($data)), 12, "\0")
            .str_pad(sprintf('%011o', 1764000000), 12, "\0")
            .'        '
            .$type
            .str_pad($link, 100, "\0")
            ."ustar\0".'00'
            .str_pad('', 247, "\0");
        $sum = 0;

        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }

        $header = substr_replace($header, sprintf('%06o', $sum)."\0 ", 148, 8);

        return $header.$data.str_repeat("\0", (512 - strlen($data) % 512) % 512);
    }

    /**
     * @param  list<string>  $entries
     */
    public static function tarGz(array $entries): string
    {
        return (string) gzencode(implode('', $entries).str_repeat("\0", 1024));
    }

    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mvm-tgz');
        file_put_contents($path, $bytes);

        return $path;
    }

    private function world(): string
    {
        return self::tarGz([
            self::entry('Big/', '', '5'),
            self::entry('Big/server.properties', "motd=From a tarball\n"),
            self::entry('Big/run.sh', "#!/bin/sh\njava -jar server.jar\n"),
            self::entry('Big/world/level.dat', 'level'),
        ]);
    }

    public function test_a_safe_tar_gz_passes_and_its_files_are_read_from_its_one_folder(): void
    {
        $path = $this->file($this->world());

        $this->assertSame(ArchiveFormat::TAR_GZ, ArchiveFormat::sniff($path));
        $this->assertSame(4, TarGz::assertSafe($path));
        $this->assertSame(['server.properties' => "motd=From a tarball\n", 'run.sh' => "#!/bin/sh\njava -jar server.jar\n"], TarGz::serverFiles($path));

        // A GNU long name (over 100 characters) is read as one name.
        $long = 'world/'.str_repeat('d', 120).'/r.0.0.mca';
        $longPath = $this->file(self::tarGz([self::entry('././@LongLink', $long."\0", 'L'), self::entry(substr($long, 0, 100), 'region'), self::entry('server.properties', "motd=top\n")]));
        $this->assertSame(2, TarGz::assertSafe($longPath));
        $this->assertSame(['server.properties' => "motd=top\n"], TarGz::serverFiles($longPath));
    }

    /**
     * @return array<string, array{0: list<string>, 1: string}>
     */
    public static function unsafeTars(): array
    {
        $outside = 'The tar.gz has an entry that would unpack outside the server folder';

        return [
            'dot dot' => [[self::entry('world/../../etc/cron.d/x', 'bad')], $outside],
            'absolute' => [[self::entry('/etc/passwd', 'bad')], $outside],
            'backslash' => [[self::entry('world\\..\\x', 'bad')], $outside],
            'symlink' => [[self::entry('link', '', '2', '/etc/shadow')], "The tar.gz has a link (link), which isn't allowed."],
            'hard link' => [[self::entry('hard', '', '1', '/etc/shadow')], "The tar.gz has a link (hard), which isn't allowed."],
            'device' => [[self::entry('dev', '', '3')], "The tar.gz has a special file (dev), which isn't allowed."],
            'fifo' => [[self::entry('pipe', '', '6')], "The tar.gz has a special file (pipe), which isn't allowed."],
            'long name' => [[self::entry('././@LongLink', '../../escape'."\0", 'L'), self::entry('innocent', 'x')], $outside],
            'pax path' => [[self::entry('PaxHeader', "24 path=../../escape.sh\n", 'x'), self::entry('innocent', 'x')], $outside],
            'empty' => [[], 'That file isn\'t a tar.gz archive.'],
        ];
    }

    /**
     * @param  list<string>  $entries
     */
    #[DataProvider('unsafeTars')]
    public function test_unsafe_tars_are_refused(array $entries, string $message): void
    {
        $this->expectException(UnsafeArchive::class);
        $this->expectExceptionMessage($message);

        TarGz::assertSafe($this->file(self::tarGz($entries)));
    }

    /** An entry whose header says another size than its data has. */
    private static function claims(string $entry, string $sizeField): string
    {
        $entry = substr_replace($entry, $sizeField, 124, 12);
        $entry = substr_replace($entry, '        ', 148, 8);
        $sum = array_sum(array_map(ord(...), str_split(substr($entry, 0, 512))));

        return substr_replace($entry, sprintf('%06o', $sum)."\0 ", 148, 8);
    }

    public function test_a_tar_that_unpacks_to_too_much_is_refused_from_its_headers(): void
    {
        config(['world_storage.unpacked_max_gb' => 20]);

        $base256 = fn (int $bytes): string => "\x80".str_pad(substr(pack('J', $bytes), 0), 11, "\0", STR_PAD_LEFT);
        $cases = [
            'one file' => [self::claims(self::entry('world/a'), $base256(20 * 1024 ** 3 + 1))],
            'a size too big for a number' => [self::claims(self::entry('world/a'), "\x80".str_repeat("\xFF", 11))],
            'the biggest number there is' => [self::entry('world/a', 'x'), self::claims(self::entry('world/b'), $base256(PHP_INT_MAX))],
        ];

        foreach ($cases as $name => $entries) {
            try {
                TarGz::assertSafe($this->file(self::tarGz($entries)));
                $this->fail("{$name}: should be refused.");
            } catch (UnsafeArchive $e) {
                $this->assertSame('The tar.gz unpacks to more than 20 GB.', $e->getMessage(), $name);
            }
        }

        // All entries together count, not each on its own.
        config(['world_storage.unpacked_max_gb' => 1]);
        $this->expectExceptionMessage('The tar.gz unpacks to more than 1 GB.');
        UnsafeArchive::addSize(UnsafeArchive::addSize(0, 600 * 1024 ** 2, 'tar.gz'), 600 * 1024 ** 2, 'tar.gz');
    }

    public function test_long_metadata_is_refused_before_it_is_read(): void
    {
        foreach (['L', 'K', 'x', 'g'] as $type) {
            $entry = self::claims(self::entry('././@LongLink', '', $type), sprintf('%011o', 1024 ** 2 + 1)."\0");

            try {
                TarGz::assertSafe($this->file(self::tarGz([$entry, self::entry('a.txt', 'x')])));
                $this->fail("{$type}: should be refused.");
            } catch (UnsafeArchive $e) {
                $this->assertSame('The tar.gz has a file name or header that is far too long.', $e->getMessage());
            }
        }
    }

    public function test_a_zip_that_unpacks_to_too_much_is_refused(): void
    {
        config(['world_storage.unpacked_max_gb' => 3]);
        $path = $this->file('');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('world/a', 'aaaa');
        $zip->addFromString('world/b', 'bbbb');
        $zip->setCompressionIndex(0, ZipArchive::CM_STORE);
        $zip->setCompressionIndex(1, ZipArchive::CM_STORE);
        $zip->close();
        $this->assertSame(2, ZipInspector::assertSafe($path));

        // Each entry's own line in the zip's index now says 2 GB.
        $bytes = (string) file_get_contents($path);
        $offset = 0;

        while (($offset = strpos($bytes, "PK\x01\x02", $offset)) !== false) {
            $bytes = substr_replace($bytes, pack('V', 2 * 1024 ** 3), $offset + 24, 4);
            $offset += 46;
        }

        $this->expectException(UnsafeArchive::class);
        $this->expectExceptionMessage('The zip unpacks to more than 3 GB.');
        ZipInspector::assertSafe($this->file($bytes));
    }

    public function test_damaged_or_not_tar_at_all_is_refused(): void
    {
        $damaged = self::entry('a.txt', 'x');
        $damaged[150] = '9';

        foreach ([self::tarGz([$damaged]), (string) gzencode('just some gzipped text, not a tar at all, '.str_repeat('x', 600)), 'plain text'] as $bytes) {
            try {
                ArchiveFormat::assertSafe($this->file($bytes));
                $this->fail('Should be refused.');
            } catch (UnsafeArchive $e) {
                $this->assertMatchesRegularExpression("/isn't a (zip or )?tar\\.gz archive/", $e->getMessage());
            }
        }
    }

    public function test_an_uploaded_tar_gz_becomes_the_current_world(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $bytes = $this->world();

        foreach (['backup.tar.gz', 'backup.tgz'] as $name) {
            $this->actingAs($admin)->post('/admin/servers/atm9/world', ['archive' => new UploadedFile($this->file($bytes), $name, 'application/gzip', null, true)])
                ->assertSessionHasNoErrors();

            $archive = WorldArchive::query()->latest('id')->firstOrFail();
            $this->assertStringEndsWith('-upload.tar.gz', $archive->path);
            $this->assertSame(hash('sha256', $bytes), $archive->sha256);
            $this->assertSame("motd=From a tarball\n", $archive->files['server.properties'] ?? null);
            $this->assertSame($archive->id, $server->fresh()?->current_world_archive_id);
        }

        // An unsafe one is refused, and something that is neither format too.
        $this->actingAs($admin)->post('/admin/servers/atm9/world', ['archive' => new UploadedFile($this->file(self::tarGz([self::entry('link', '', '2', '/etc')])), 'evil.tar.gz', 'application/gzip', null, true)])
            ->assertSessionHasErrors(['archive' => "The tar.gz has a link (link), which isn't allowed."]);
        $this->actingAs($admin)->post('/admin/servers/atm9/world', ['archive' => new UploadedFile($this->file('Rar!'), 'world.rar', 'application/octet-stream', null, true)])
            ->assertSessionHasErrors(['archive' => 'Upload a .zip or .tar.gz file.']);
        $this->assertSame(2, WorldArchive::query()->count());
    }

    public function test_tar_gz_comes_in_through_the_import_folder_and_links_too(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $bytes = $this->world();

        File::ensureDirectoryExists($this->storageRoot.'/atm9/import');
        file_put_contents($this->storageRoot.'/atm9/import/old-host.tar.gz', $bytes);
        file_put_contents($this->storageRoot.'/atm9/import/older.tgz', $bytes);
        $names = array_column(app(Archives::class)->waitingImports($server), 'usable', 'name');
        $this->assertSame(['old-host.tar.gz' => true, 'older.tgz' => true], array_intersect_key($names, ['old-host.tar.gz' => 1, 'older.tgz' => 1]));

        $import = app(Archives::class)->adoptImport($server, 'old-host.tar.gz', $admin);
        $this->assertSame('atm9/import/old-host.tar.gz', $import->path);

        // A link: the first bytes say tar.gz, so it's stored as one, byte for byte.
        File::ensureDirectoryExists($this->storageRoot.'/'.FakeLinkFetcher::FOLDER);
        file_put_contents($this->storageRoot.'/'.FakeLinkFetcher::FOLDER.'/download', $bytes);
        $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => 'https://'.FakeLinkFetcher::HOST.'/download'])
            ->assertSessionHasNoErrors();
        $linked = WorldArchive::query()->latest('id')->firstOrFail();
        $this->assertStringEndsWith('-link.tar.gz', $linked->path);
        $this->assertSame($bytes, file_get_contents($this->storageRoot.'/'.$linked->path));
    }

    public function test_prepare_unpacks_a_tar_gz_with_tar_and_its_rules(): void
    {
        $archive = new WorldArchive;
        $archive->path = 'vanilla/20261128-230000-abcdef-upload.tar.gz';
        $archive->size = 1234;
        $archive->sha256 = str_repeat('c', 64);
        $server = new Server;
        $server->slug = 'vanilla';
        $storage = new StorageSettings('sftp', 'u1.your-storagebox.de', 23, 'u1-sub1', 'pw', null, 'worlds', true, 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGZha2Utd29ybGQtc3RvcmFnZS1ob3N0LWtleQ==');

        $script = WorldSync::prepareFiles($server, $archive, $storage)['/root/.mvm/prepare.sh'][0];

        $this->assertStringContainsString('check_tar() {', $script);
        $this->assertStringContainsString('fetch "$P" "$M/work/world.tgz"', $script);
        $check = strpos($script, 'check_tar "$M/work/world.tgz" "The saved world"');
        $untar = strpos($script, 'tar -xzf "$M/work/world.tgz" -C "$M/work/unpack" --no-same-owner --no-same-permissions');
        $this->assertNotFalse($check);
        $this->assertNotFalse($untar);
        $this->assertLessThan($untar, $check);
        $this->assertStringNotContainsString('unzip -q "$M/work/world', $script);

        // #6119: an imported world's own server-port is set to the app's after the app's
        // changes are applied and before Minecraft starts.
        $apply = strpos($script, 'Applied server.properties changes from the app.');
        $port = strpos($script, '# Minecraft listens on 25565, the port the app checks (#6119).');
        $start = strpos($script, 'systemctl start "$UNIT"');
        $this->assertNotFalse($apply);
        $this->assertNotFalse($port);
        $this->assertLessThan($port, $apply);
        $this->assertLessThan($start, $port);

        // A zip world is unchanged.
        $archive->path = 'vanilla/20261128-230000-abcdef-save.zip';
        $zipScript = WorldSync::prepareFiles($server, $archive, $storage)['/root/.mvm/prepare.sh'][0];
        $this->assertStringContainsString('unzip -q "$M/work/world.zip" -d "$M/work/unpack"', $zipScript);
        $this->assertStringNotContainsString('tar -xzf', $zipScript);
    }
}
