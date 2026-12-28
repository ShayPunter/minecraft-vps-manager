<?php

namespace Tests\Feature\WorldStorage;

use App\WorldStorage\StorageSettings;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Tests\TestCase;
use Throwable;

/**
 * Against a real FTPS server (#7198): tests/ftps/server.sh starts one whose certificate is for
 * "localhost", from its own CA. CI runs it and sets MVM_FTPS_TEST_CA to that CA (+ _PORT).
 * Skipped everywhere else.
 */
class FtpsIntegrationTest extends TestCase
{
    private function ca(): string
    {
        $ca = getenv('MVM_FTPS_TEST_CA');

        if (! is_string($ca) || $ca === '') {
            $this->markTestSkipped('No FTPS test server (MVM_FTPS_TEST_CA).');
        }

        return $ca;
    }

    private function settings(string $host = 'localhost', string $password = 'mvm-test', string $root = 'minecraft worlds/live'): StorageSettings
    {
        return new StorageSettings(
            driver: 'ftp',
            host: $host,
            port: (int) (getenv('MVM_FTPS_TEST_PORT') ?: 2121),
            username: 'mvm',
            password: $password,
            privateKey: null,
            root: $root,
            ftps: true,
            hostKey: null,
        );
    }

    private function storage(): WorldStorage
    {
        return new WorldStorage(fake: false, fakeRoot: '', ftpsCaFile: $this->ca());
    }

    private function disk(string $root = 'minecraft worlds/live'): Filesystem
    {
        return $this->storage()->disk($this->settings(root: $root));
    }

    public function test_the_connection_test_passes_with_a_valid_certificate(): void
    {
        $result = $this->storage()->test($this->settings(), null, false);

        $this->assertTrue($result->ok, $result->message);
        $this->assertNull($this->storage()->warning($this->settings()));
        $this->assertFalse($this->disk()->exists('.mvm-connection-test/probe'));
    }

    public function test_an_unknown_certificate_authority_is_refused_before_the_login(): void
    {
        $this->ca();
        $result = (new WorldStorage(fake: false, fakeRoot: ''))->test($this->settings(password: 'never-sent-pw'), null, false);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString("The certificate of localhost can't be trusted, so the login wasn't sent", $result->message);
        $this->assertStringNotContainsString('never-sent-pw', $result->message);
        $this->assertStringContainsString("can't be trusted", (string) (new WorldStorage(fake: false, fakeRoot: ''))->warning($this->settings()));
    }

    public function test_a_certificate_for_another_name_is_refused(): void
    {
        $result = $this->storage()->test($this->settings(host: '127.0.0.1'), null, false);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString("The certificate of 127.0.0.1 can't be trusted", $result->message);
    }

    public function test_a_wrong_password_fails_without_echoing_it(): void
    {
        $result = $this->storage()->test($this->settings(password: 'definitely-wrong-pw'), null, false);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString("Couldn't sign in or write", $result->message);
        $this->assertStringNotContainsString('definitely-wrong-pw', $result->message);
        // Not a certificate problem, so nothing for the page to warn about.
        $this->assertNull($this->storage()->warning($this->settings(password: 'definitely-wrong-pw')));
    }

    public function test_files_round_trip(): void
    {
        foreach (['minecraft worlds/live', '/home/mvm/absolute'] as $root) {
            $disk = $this->disk($root);
            $folder = 'it-'.bin2hex(random_bytes(4));
            $bytes = random_bytes(3_000_000);
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);

            $this->assertSame([], $disk->files($folder), 'A folder that is not there yet.');
            $this->assertFalse($disk->exists("{$folder}/world.zip"));
            $disk->writeStream("{$folder}/world.zip", $stream);
            $disk->put("{$folder}/deep/er/odd #1 % name.txt", 'x');
            $disk->put("{$folder}/empty.txt", '');

            $this->assertTrue($disk->exists("{$folder}/world.zip"));
            $this->assertSame(3_000_000, $disk->size("{$folder}/world.zip"));
            $this->assertEqualsWithDelta(time(), $disk->lastModified("{$folder}/world.zip"), 120);
            $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) $disk->get("{$folder}/world.zip")));
            $this->assertSame('', $disk->get("{$folder}/empty.txt"));
            $this->assertEqualsCanonicalizing(["{$folder}/empty.txt", "{$folder}/world.zip"], $disk->files($folder));
            $this->assertEqualsCanonicalizing(["{$folder}/deep/er/odd #1 % name.txt", "{$folder}/empty.txt", "{$folder}/world.zip"], $disk->allFiles($folder));

            // Written over, not added to.
            $disk->put("{$folder}/world.zip", 'short');
            $this->assertSame('short', $disk->get("{$folder}/world.zip"));
            $disk->move("{$folder}/world.zip", "{$folder}/moved/again.zip");
            $this->assertFalse($disk->exists("{$folder}/world.zip"));
            $disk->copy("{$folder}/moved/again.zip", "{$folder}/copy.zip");
            $this->assertSame('short', $disk->get("{$folder}/copy.zip"));

            $disk->delete("{$folder}/copy.zip");
            $disk->delete("{$folder}/copy.zip"); // already gone: fine
            $this->assertFalse($disk->exists("{$folder}/copy.zip"));

            $disk->deleteDirectory($folder);
            $this->assertSame([], $disk->allFiles($folder));
        }
    }

    public function test_a_server_that_cant_be_reached_isnt_a_missing_file(): void
    {
        $this->ca();
        $settings = new StorageSettings('ftp', 'localhost', 1, 'mvm', 'x', null, 'worlds', true, null);

        $this->expectException(Throwable::class);
        $this->storage()->disk($settings)->exists('world.zip');
    }
}
