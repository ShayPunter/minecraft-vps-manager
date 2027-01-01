<?php

namespace Tests\Unit;

use App\Dns\DnsZone;
use App\Minecraft\Download;
use App\Minecraft\InstallPlan;
use App\Minecraft\Modrinth\ModrinthVersion;
use App\Minecraft\Packs\PackFile;
use App\Minecraft\Packs\PackPlan;
use App\Minecraft\Software;
use App\Models\Server;
use App\Servers\ServerFiles;
use App\Servers\WorldSync;
use App\WorldStorage\Archives;
use App\WorldStorage\StorageSettings;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Values that end up in a script or a list on the VPS hold one line: a line feed at the very
 * end counts too, which a pattern's `$` lets through without the `D` modifier (#7221).
 */
class PatternEndTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function patterns(): array
    {
        return [
            'slug' => [Server::SLUG_PATTERN, 'my-server'],
            'subdomain' => [Server::SUBDOMAIN_PATTERN, 'mc.atm9'],
            'version' => [InstallPlan::VERSION_PATTERN, '1.21.11'],
            'modrinth id' => [ModrinthVersion::ID_PATTERN, 'Vv1Vv1Vv'],
            'pack path' => [PackFile::PATH_PATTERN, 'mods/a.jar'],
            'pack url' => [PackPlan::URL_PATTERN, 'https://example.com/pack.zip'],
            'pack sha256' => [PackPlan::SHA256_PATTERN, str_repeat('a', 64)],
            'archive path' => [WorldSync::ARCHIVE_PATH_PATTERN, 'my-server/a.zip'],
            'import name' => [Archives::IMPORT_NAME_PATTERN, 'world.tar.gz'],
            'own archive path' => [Archives::OWN_PATH_PATTERN, 'my-server/20270101-101500-abc123-save.zip'],
            'property' => [ServerFiles::KEY_PATTERN, 'max-players'],
            'player' => [ServerFiles::PLAYER_PATTERN, 'Steve'],
            'domain' => [DnsZone::DOMAIN_PATTERN, 'example.com'],
            'zone id' => [DnsZone::ZONE_ID_PATTERN, str_repeat('a', 32)],
            'storage host' => [StorageSettings::HOST_PATTERN, 'storage.example.com'],
            'storage user' => [StorageSettings::USERNAME_PATTERN, 'u123'],
            'storage folder' => [StorageSettings::ROOT_PATTERN, '/worlds/mc'],
            'endpoint' => [StorageSettings::ENDPOINT_PATTERN, 'http://s3.example.com:9000'],
            'https endpoint' => [StorageSettings::HTTPS_ENDPOINT_PATTERN, 'https://s3.example.com'],
            'bucket' => [StorageSettings::BUCKET_PATTERN, 'my-worlds'],
            'region' => [StorageSettings::REGION_PATTERN, 'eu-central-1'],
        ];
    }

    #[DataProvider('patterns')]
    public function test_a_last_line_feed_is_refused(string $pattern, string $good): void
    {
        $this->assertSame(1, preg_match($pattern, $good));
        $this->assertSame(0, preg_match($pattern, $good."\n"));
    }

    /**
     * @return array<string, array{0: Closure(string): object}>
     */
    public static function fields(): array
    {
        $jar = 'https://cdn.modrinth.com/data/x/a.jar';
        $sha1 = str_repeat('a', 40);
        $sha512 = str_repeat('a', 128);
        $download = new Download('https://piston-data.mojang.com/server.jar', 'server.jar', 'sha1', $sha1);

        return [
            'pack file path' => [fn (string $end): object => new PackFile('mods/a.jar'.$end, $jar, $sha512)],
            'pack file url' => [fn (string $end): object => new PackFile('mods/a.jar', $jar.$end, $sha512)],
            'pack file hash' => [fn (string $end): object => new PackFile('mods/a.jar', $jar, $sha512.$end)],
            'download url' => [fn (string $end): object => new Download('https://piston-data.mojang.com/server.jar'.$end, 'server.jar', 'sha1', $sha1)],
            'download name' => [fn (string $end): object => new Download('https://piston-data.mojang.com/server.jar', 'server.jar'.$end, 'sha1', $sha1)],
            'download hash' => [fn (string $end): object => new Download('https://piston-data.mojang.com/server.jar', 'server.jar', 'sha1', $sha1.$end)],
            'install version' => [fn (string $end): object => new InstallPlan(Software::Vanilla, '26.3'.$end, 'Vanilla 26.3', [$download])],
            'install description' => [fn (string $end): object => new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3'.$end, [$download])],
            'pack plan url' => [fn (string $end): object => new PackPlan(Software::PackUrl, 'A pack', packUrl: 'https://example.com/a.zip'.$end)],
            'pack plan description' => [fn (string $end): object => new PackPlan(Software::PackUrl, 'A pack'.$end, packUrl: 'https://example.com/a.zip')],
            'pack plan hash' => [fn (string $end): object => new PackPlan(Software::PackUrl, 'A pack', packUrl: 'https://example.com/a.zip', packSha256: str_repeat('a', 64).$end)],
        ];
    }

    /**
     * @param  Closure(string): object  $make
     */
    #[DataProvider('fields')]
    public function test_each_field_of_a_plan_refuses_a_last_line_feed(Closure $make): void
    {
        $this->assertIsObject($make(''));
        $this->expectException(InvalidArgumentException::class);
        $make("\n");
    }
}
