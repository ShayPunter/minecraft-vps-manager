<?php

namespace Tests\Feature\WorldStorage;

use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Models\WorldStorageSetting;
use App\WorldStorage\DirectUploads;
use App\WorldStorage\S3Transfers;
use App\WorldStorage\WorldStorage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Direct uploads to an S3 bucket (#6093): the browser PUTs the parts to pre-signed links and
 * the app completes the upload. In testing the links are the app's own fake part endpoint.
 */
class DirectUploadTest extends WorldStorageTestCase
{
    private const PART = 5 * 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        config(['world_storage.s3_part_mb' => 5, 'world_storage.s3_max_world_gb' => 1]);
    }

    private function saveS3(): void
    {
        $this->saveSettings(['driver' => 's3', 'host' => 's3.example.com', 'port' => 443, 'bucket' => 'worlds', 'root' => 'mvm', 'host_key' => null, 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1']);
    }

    /**
     * @return array{token: string, part_bytes: int, part_urls: list<string>}
     */
    private function start(User $admin, int $size, string $slug = 'atm9'): array
    {
        $response = $this->actingAs($admin)->postJson("/admin/servers/{$slug}/world/direct", ['name' => 'big-world.zip', 'size' => $size])->assertOk();
        $response->assertJsonMissingPath('error');

        /** @var array{token: string, part_bytes: int, part_urls: list<string>} */
        return $response->json();
    }

    private function putPart(string $url, string $bytes): TestResponse
    {
        return $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => ''], $bytes);
    }

    public function test_the_browser_uploads_parts_and_the_app_completes_it(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveS3();
        $bytes = random_bytes(2 * self::PART + 1234);

        $started = $this->start($admin, strlen($bytes));
        $this->assertSame(self::PART, $started['part_bytes']);
        $this->assertCount(3, $started['part_urls']);
        $this->assertStringContainsString('/_fake-s3/'.$started['token'].'/1?', $started['part_urls'][0]);
        $this->assertStringContainsString('signature=', $started['part_urls'][0]);

        $etags = [];
        foreach (str_split($bytes, self::PART) as $i => $chunk) {
            $put = $this->putPart($started['part_urls'][$i], $chunk)->assertOk();
            $etags[$i + 1] = (string) $put->headers->get('ETag');
            $this->assertSame('"'.md5($chunk).'"', $etags[$i + 1]);
        }

        $this->actingAs($admin)->from('/admin/servers/atm9/edit')
            ->post('/admin/servers/atm9/world/direct/complete', ['token' => $started['token'], 'etags' => $etags])
            ->assertRedirect('/admin/servers/atm9/edit')
            ->assertSessionHasNoErrors();

        $archive = WorldArchive::query()->sole();
        $this->assertSame('upload', $archive->source);
        $this->assertSame(strlen($bytes), $archive->size);
        $this->assertNull($archive->sha256, 'Checked by its first start, like an import.');
        $this->assertSame($admin->id, $archive->uploaded_by);
        $this->assertSame($archive->id, $server->fresh()?->current_world_archive_id);
        $this->assertSame($bytes, file_get_contents($this->storageRoot.'/'.$archive->path));
        $this->assertDirectoryDoesNotExist($this->storageRoot.'/'.DirectUploads::FAKE_PARTS_FOLDER.'/'.$started['token']);
        $this->assertSame(['started', 'completed'], array_column(app(S3Transfers::class)->fakeLog(), 'action'));

        // Asked again, by a browser that never got the answer (#6756): the same archive, once.
        $this->actingAs($admin)->post('/admin/servers/atm9/world/direct/complete', ['token' => $started['token'], 'etags' => $etags])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', "Uploaded {$archive->fileName()}. {$server->name} starts with it next time, and that start checks it.");
        $this->assertSame(1, WorldArchive::query()->count());
        $this->assertNull($archive->refresh()->pinned_at);
        $this->assertSame(['started', 'completed'], array_column(app(S3Transfers::class)->fakeLog(), 'action'));
    }

    public function test_expired_links_are_renewed_while_the_upload_goes_on(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'atm9']);
        Server::factory()->create(['slug' => 'other']);
        $this->saveS3();
        $started = $this->start($admin, self::PART + 10);
        $renew = fn (string $slug = 'atm9') => $this->postJson("/admin/servers/{$slug}/world/direct/renew", ['token' => $started['token']])->assertOk();

        $this->travel(7)->hours();
        $links = $renew()->json('part_urls');
        $this->assertCount(2, $links);

        // Past the first links' 12 hours, inside the new ones'. The upload itself lives on too.
        $this->travel(6)->hours();
        $this->putPart($started['part_urls'][0], 'x')->assertForbidden();
        $this->putPart($links[0], str_repeat('a', self::PART))->assertOk();
        $this->putPart($links[1], str_repeat('b', 10))->assertOk();
        $renew('other')->assertExactJson(['error' => 'That upload has expired or was cancelled: start it again.']);
        $this->post('/admin/servers/atm9/world/direct/complete', ['token' => $started['token'], 'etags' => [1 => '"a"', 2 => '"b"']])
            ->assertSessionHasNoErrors();

        $renew()->assertExactJson(['error' => 'That upload has expired or was cancelled: start it again.']);
        $this->actingAs(User::factory()->create())->postJson('/admin/servers/atm9/world/direct/renew', ['token' => $started['token']])->assertNotFound();
    }

    public function test_a_missing_part_or_a_short_upload_is_refused_and_aborted(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'atm9']);
        $this->saveS3();

        $started = $this->start($admin, self::PART + 10);
        $this->putPart($started['part_urls'][0], str_repeat('a', self::PART))->assertOk();

        $this->actingAs($admin)->post('/admin/servers/atm9/world/direct/complete', ['token' => $started['token'], 'etags' => [1 => '"x"']])
            ->assertSessionHasErrors(['direct' => 'Some parts of the upload are missing: start it again.']);

        // A last part shorter than the browser said: the size check catches it.
        $started = $this->start($admin, self::PART + 10);
        $this->putPart($started['part_urls'][0], str_repeat('a', self::PART))->assertOk();
        $this->putPart($started['part_urls'][1], 'short')->assertOk();

        $this->actingAs($admin)->post('/admin/servers/atm9/world/direct/complete', ['token' => $started['token'], 'etags' => [1 => '"a"', 2 => '"b"']])
            ->assertSessionHasErrors(['direct' => 'The bucket has '.(self::PART + 5).' bytes of the '.(self::PART + 10).' uploaded: nothing was changed.']);

        $this->assertSame(0, WorldArchive::query()->count());
        $this->assertContains('aborted', array_column(app(S3Transfers::class)->fakeLog(), 'action'));
    }

    public function test_cancel_drops_the_parts(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'atm9']);
        $this->saveS3();
        $started = $this->start($admin, self::PART * 2);
        $this->putPart($started['part_urls'][0], str_repeat('a', self::PART))->assertOk();

        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct/abort', ['token' => $started['token']])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertNull(app(DirectUploads::class)->pending($started['token']));
        $this->assertDirectoryDoesNotExist($this->storageRoot.'/'.DirectUploads::FAKE_PARTS_FOLDER.'/'.$started['token']);
        $this->assertSame(['started', 'aborted'], array_column(app(S3Transfers::class)->fakeLog(), 'action'));
        // Its links stop working.
        $this->putPart($started['part_urls'][1], 'late')->assertNotFound();
    }

    public function test_refusals_come_back_as_an_error_field(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);

        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.zip', 'size' => 10])
            ->assertOk()->assertJson(['error' => 'World storage isn\'t set up yet: fill it in under Admin → World storage.']);

        $this->saveSettings();
        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.zip', 'size' => 10])
            ->assertOk()->assertJson(['error' => 'Direct uploads need S3 world storage.']);

        WorldStorageSetting::query()->delete();
        $this->saveS3();
        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.rar', 'size' => 10])
            ->assertJson(['error' => 'Upload a .zip or .tar.gz file.']);
        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.zip', 'size' => 0])
            ->assertJson(['error' => 'That file is empty.']);
        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.zip', 'size' => 1024 ** 3 + 1])
            ->assertJson(['error' => 'That zip is over the 1 GB limit.']);

        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;
        $run->status = RunStatus::Online;
        $run->save();
        $this->actingAs($admin)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.zip', 'size' => 10])
            ->assertJson(['error' => "Stop {$server->name} first: its stop would save over the upload."]);
        $this->assertSame([], app(S3Transfers::class)->fakeLog());
    }

    public function test_a_token_only_completes_its_own_server(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'atm9']);
        Server::factory()->create(['slug' => 'other']);
        $this->saveS3();
        $started = $this->start($admin, 10);
        $this->putPart($started['part_urls'][0], str_repeat('a', 10))->assertOk();

        $this->actingAs($admin)->post('/admin/servers/other/world/direct/complete', ['token' => $started['token'], 'etags' => [1 => '"a"']])
            ->assertSessionHasErrors(['direct' => 'That upload has expired or was cancelled: start it again.']);
        $this->assertSame(0, WorldArchive::query()->count());
    }

    public function test_part_links_need_their_signature_and_players_get_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $player = User::factory()->create();
        Server::factory()->create(['slug' => 'atm9']);
        $this->saveS3();
        $started = $this->start($admin, 10);

        $unsigned = strtok($started['part_urls'][0], '?');
        $this->putPart((string) $unsigned, 'x')->assertForbidden();

        $this->actingAs($player)->postJson('/admin/servers/atm9/world/direct', ['name' => 'w.zip', 'size' => 10])->assertNotFound();
        $this->actingAs($player)->post('/admin/servers/atm9/world/direct/complete', ['token' => $started['token'], 'etags' => [1 => '"a"']])->assertNotFound();
    }

    /**
     * @return array<string, array{string|null, bool, string}>
     */
    public static function buckets(): array
    {
        return [
            'the bucket in the path' => ['https://s3.example.com', true, 'https://s3.example.com'],
            'the bucket in the host name' => ['https://s3.example.com', false, 'https://mvm-worlds.s3.example.com'],
            'a port, in the path' => ['https://s3.example.com:9443', true, 'https://s3.example.com:9443'],
            'a port, in the host name' => ['https://s3.example.com:9443', false, 'https://mvm-worlds.s3.example.com:9443'],
            'AWS without an endpoint' => [null, false, 'https://mvm-worlds.s3.eu-central-1.amazonaws.com'],
        ];
    }

    #[DataProvider('buckets')]
    public function test_the_pages_policy_names_the_address_the_part_links_go_to(?string $endpoint, bool $pathStyle, string $origin): void
    {
        // Real signing (#7185), which asks nobody: the fake links all go to one made-up host.
        $storage = new WorldStorage(fake: false, fakeRoot: '');
        $this->app->instance(WorldStorage::class, $storage);
        $this->saveSettings(['driver' => 's3', 'bucket' => 'mvm-worlds', 'endpoint' => $endpoint, 'region' => 'eu-central-1', 'path_style' => $pathStyle, 'host_key' => null]);

        $links = $this->app->make(S3Transfers::class)->partUrls($storage->settings(), 'vanilla/world.zip', 'upload-1', 900, 2);

        $this->assertSame($origin, $this->app->make(DirectUploads::class)->origin());
        $this->assertCount(2, $links);

        foreach ($links as $link) {
            $this->assertStringStartsWith($origin.'/', $link);
        }

        $server = Server::factory()->create();
        $policy = (string) $this->actingAs(User::factory()->admin()->create())
            ->get("/admin/servers/{$server->slug}/edit")->assertOk()->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("connect-src 'self' {$origin};", $policy);
    }

    public function test_the_pages_offer_it_only_for_s3_and_show_the_cors_rule(): void
    {
        config(['app.url' => 'https://minecraft.example.com']);
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();

        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('world.direct', null));

        WorldStorageSetting::query()->delete();
        $this->saveS3();

        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('world.direct.maxGb', 1));

        $this->actingAs($admin)->get('/admin/world-storage')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('corsRule', fn (string $rule) => json_decode($rule, true) === [[
                'AllowedOrigins' => ['https://minecraft.example.com'],
                'AllowedMethods' => ['PUT'],
                'AllowedHeaders' => ['*'],
                'ExposeHeaders' => ['ETag'],
                'MaxAgeSeconds' => 3600,
            ]]));
    }
}
