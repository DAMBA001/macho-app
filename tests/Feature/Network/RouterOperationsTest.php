<?php

namespace Tests\Feature\Network;

use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Jobs\Network\RunRouterOperation;
use App\Models\AuditLog;
use App\Models\RouterBackup;
use App\Models\RouterOperation;
use App\Services\Network\ApiRouterClient;
use App\Services\Network\GuardedRouterClient;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterHealth;
use App\Services\Network\RouterOsApiSocket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RouterOperationsTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_router_page_shows_cpu_memory_and_uptime(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);

        $this->actingAs($owner)->get(route('routers.show', $router))
            ->assertOk()
            ->assertSee('12%')
            ->assertSee('25%')
            ->assertSee('3d 4h');

        $this->client()->respond('/system/resource/print', [['cpu-load' => '77', 'total-memory' => '1000', 'free-memory' => '100', 'uptime' => '1w2d03:04:05']]);
        $this->travel(5)->minutes();

        $this->get(route('routers.show', $router))->assertOk()->assertSee('77%')->assertSee('90%')->assertSee('9d 3h');

        $this->client()->offline = true;
        $this->travel(5)->minutes();
        $this->get(route('routers.show', $router))->assertOk()->assertSee('could not be reached');

        $this->assertSame(62, RouterHealth::seconds('1m2s500ms'));
        $this->assertNull(RouterHealth::seconds('soon'));
    }

    public function test_reboot_is_queued_once_on_the_network_queue(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);
        Queue::fake();

        $this->actingAs($owner)->post(route('routers.reboot', $router))->assertSessionHas('success');
        $this->post(route('routers.reboot', $router))->assertSessionHas('error');

        Queue::assertPushedOn('network', RunRouterOperation::class);
        Queue::assertPushed(RunRouterOperation::class, 1);
        $this->assertNotContains('/system/reboot', $this->client()->executed());

        $this->tenant($account);
        $operation = RouterOperation::query()->sole();
        $job = new RunRouterOperation($account->id, $operation->id);
        $this->assertSame(1, $job->tries);

        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);

        $this->assertSame(1, collect($this->client()->executed())->filter(fn ($c) => $c === '/system/reboot')->count());
        $this->assertSame(RouterOperationStatus::Succeeded, $operation->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'router.reboot_requested')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'router.reboot_succeeded')->exists());
    }

    public function test_failed_and_stale_reboots_are_not_retried(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);

        $this->client()->fail('/system/reboot', 'The router rejected the command: not enough permissions (9)');
        $this->actingAs($owner)->post(route('routers.reboot', $router))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'new managed setup command'));

        $this->tenant($account);
        $failed = RouterOperation::query()->sole();
        $this->assertSame(1, $failed->attempts);

        $this->client()->respond('/system/reboot', []);
        $this->client()->commands = [];
        Queue::fake();
        $this->post(route('routers.reboot', $router));
        $this->travel(30)->minutes();

        $this->tenant($account);
        $stale = RouterOperation::query()->latest('id')->first();
        app()->call([new RunRouterOperation($account->id, $stale->id), 'handle']);

        $this->assertSame(RouterOperationStatus::Failed, $stale->fresh()->status);
        $this->assertSame([], $this->client()->executed());
    }

    public function test_time_sync_sets_clock_timezone_and_ntp(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $account->forceFill(['timezone' => 'Africa/Nairobi'])->save();
        $this->tenant($account);
        $connection = $this->connect($router);
        $this->travelTo(now('UTC')->setDate(2027, 1, 5)->setTime(10, 0));

        $this->actingAs($owner)->post(route('routers.sync-time', $router))->assertSessionHas('success', 'Router time synced.');

        $this->tenant($account);
        $clock = $this->client()->execute($connection, '/system/clock/print')[0];
        $this->assertSame('Africa/Nairobi', $clock['time-zone-name']);
        $this->assertSame('2027-01-05', $clock['date']);
        $this->assertSame('13:00:00', $clock['time']);
        $this->assertSame('false', $clock['time-zone-autodetect']);
        $this->assertSame(['enabled' => 'true', 'servers' => 'pool.ntp.org'], $this->client()->execute($connection, '/system/ntp/client/print')[0]);
    }

    public function test_read_only_routers_refuse_reboot_and_time_sync(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router, RouterMode::ReadOnly);

        $this->actingAs($owner)->post(route('routers.reboot', $router))->assertSessionHas('error');
        $this->post(route('routers.sync-time', $router))->assertSessionHas('error');

        $this->tenant($account);
        $this->assertSame(0, RouterOperation::query()->count());
    }

    public function test_backup_is_stored_privately_without_secrets(): void
    {
        Storage::fake('local');
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router, RouterMode::ReadOnly);

        $this->client()->export = implode("\r\n", [
            '# by RouterOS 7.16',
            '/ppp secret add name=bob password="hunter 2" service=pppoe',
            '/radius add address=10.0.0.1 secret=radiuspass',
            '/interface wireguard add name=wg1 private-key="abc="',
            '/snmp community add name=mycommunity',
            '/system script add name=s1 source="/tool fetch password=inline"',
            '/system scheduler add name=x on-event=":put 1"',
            '/ip address add address=10.0.0.1/24 comment="'.$connection->radius_secret.'"',
            '/user active add name='.$connection->api_username,
        ]);

        $this->actingAs($owner)->post(route('routers.backups.store', $router))->assertSessionHas('success');

        $this->tenant($account);
        $backup = RouterBackup::query()->sole();
        $this->assertSame('local', $backup->disk);
        $content = Storage::disk('local')->get($backup->path);
        $this->assertSame(hash('sha256', $content), $backup->checksum);
        $this->assertStringContainsString('/ppp secret add name=bob service=pppoe', $content);

        foreach (['hunter', 'radiuspass', 'abc=', 'mycommunity', 'inline', ':put 1', $connection->radius_secret, $connection->api_username] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }

        $response = $this->get(route('routers.backups.download', [$router, $backup->id]))->assertOk();
        $this->assertSame($content, $response->getContent());
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->tenant($account);
        $this->assertTrue(AuditLog::query()->where('action', 'router.backup_downloaded')->exists());

        Storage::disk('local')->put($backup->path, 'tampered');
        $this->get(route('routers.backups.download', [$router, $backup->id]))->assertSessionHas('error');

        $this->delete(route('routers.destroy', $router))->assertRedirect(route('routers.index'));
        Storage::disk('local')->assertMissing($backup->path);
    }

    public function test_backups_refuse_public_disks_and_are_pruned(): void
    {
        Storage::fake('local');
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);

        config(['network.backups.disk' => 'public']);
        $this->actingAs($owner)->post(route('routers.backups.store', $router))->assertSessionHas('error');

        config(['network.backups.disk' => 'local', 'network.backups.keep' => 2]);
        foreach (range(1, 3) as $_) {
            $this->post(route('routers.backups.store', $router))->assertSessionHas('success');
        }

        $this->tenant($account);
        $this->assertSame(2, RouterBackup::query()->count());
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_api_export_uses_a_fixed_script(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router, RouterMode::ReadOnly);

        $socket = $this->socket([['!done'], ['!done', "=ret=# header\r\n/system identity set name=x"]]);
        $export = app(ApiRouterClient::class)->exportConfiguration($connection);

        $this->assertSame("# header\n/system identity set name=x", $export);
        $sent = stream_get_contents($socket->peer);
        $this->assertStringContainsString('/execute', $sent);
        $this->assertStringContainsString('=script='.GuardedRouterClient::EXPORT_SCRIPT, $sent);
        $this->assertStringContainsString('=as-string=', $sent);
        $this->assertStringNotContainsString('show-sensitive', $sent);

        $this->socket([['!done'], ['!done', '=ret=*12']]);
        $this->expectException(NetworkException::class);
        app(ApiRouterClient::class)->exportConfiguration($connection);
    }

    public function test_log_viewer_shows_recent_entries_without_secrets(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->actingAs($owner)->get(route('routers.logs', $router))->assertOk()->assertSee('router rebooted');

        config(['network.logs.limit' => 2]);
        $this->client()->respond('/log/print', [
            ['time' => '1', 'topics' => 'system', 'message' => 'oldest entry'],
            ['time' => '2', 'topics' => 'system', 'message' => 'user '.$connection->api_username.' logged in'],
            ['time' => '3', 'topics' => 'script', 'message' => 'password=letmein <b>x</b>'],
        ]);

        $this->get(route('routers.logs', $router))
            ->assertOk()
            ->assertDontSee('oldest entry')
            ->assertDontSee($connection->api_username)
            ->assertDontSee('letmein')
            ->assertSee('<b>x</b>')
            ->assertSeeInOrder(['password=[redacted]', 'logged in']);

        $this->client()->offline = true;
        $this->get(route('routers.logs', $router))->assertOk()->assertSee('could not be reached');
    }

    public function test_permissions_and_reconfirmation(): void
    {
        Storage::fake('local');
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);
        $this->actingAs($owner)->post(route('routers.backups.store', $router));
        $this->tenant($account);
        $backup = RouterBackup::query()->sole();

        $this->actingAs($this->staff($account, 'finance'))->get(route('routers.logs', $router))->assertForbidden();

        $this->actingAs($this->staff($account, 'viewer'))->get(route('routers.logs', $router))->assertOk();
        $this->get(route('routers.show', $router))->assertDontSee('Reboot router')->assertDontSee('Configuration backups');
        $this->post(route('routers.reboot', $router))->assertForbidden();
        $this->post(route('routers.sync-time', $router))->assertForbidden();

        $this->actingAs($this->staff($account, 'technician'))->post(route('routers.sync-time', $router))->assertSessionHas('success');
        $this->post(route('routers.backups.store', $router))->assertForbidden();
        $this->get(route('routers.backups.download', [$router, $backup->id]))->assertForbidden();

        $this->actingAs($owner)->withoutPasswordConfirmation()->from(route('routers.show', $router))
            ->post(route('routers.reboot', $router))->assertRedirect(route('password.confirm'));
        $this->actingAs($owner)->withoutPasswordConfirmation()
            ->get(route('routers.backups.download', [$router, $backup->id]))->assertRedirect(route('password.confirm'));
    }

    public function test_other_accounts_cannot_reach_operations_or_backups(): void
    {
        Storage::fake('local');
        [$owner, $account, $site, $router] = $this->isp();
        [$otherOwner, $other, , $foreign] = $this->isp('Other');
        $this->tenant($other);
        $this->connect($foreign);
        $this->actingAs($otherOwner)->post(route('routers.backups.store', $foreign))->assertSessionHas('success');
        $this->tenant($other);
        $backup = RouterBackup::query()->sole();

        $this->tenant($account);
        $this->actingAs($owner);
        $this->post(route('routers.reboot', $foreign->id))->assertNotFound();
        $this->post(route('routers.sync-time', $foreign->id))->assertNotFound();
        $this->get(route('routers.logs', $foreign->id))->assertNotFound();
        $this->post(route('routers.backups.store', $foreign->id))->assertNotFound();
        $this->get(route('routers.backups.download', [$foreign->id, $backup->id]))->assertNotFound();
        $this->get(route('routers.backups.download', [$router->id, $backup->id]))->assertNotFound();

        $second = $this->router($site, 'Second');
        $this->tenant($account);
        $this->connect($second);
        $this->post(route('routers.backups.store', $second));
        $this->tenant($account);
        $mine = RouterBackup::query()->sole();
        $this->get(route('routers.backups.download', [$router->id, $mine->id]))->assertNotFound();
    }

    private function socket(array $replies): RouterOsApiSocket
    {
        $socket = new class($replies) extends RouterOsApiSocket
        {
            public $peer;

            public function __construct(private readonly array $replies) {}

            public function open(string $host, int $port, int $connectTimeout, int $timeout)
            {
                [$client, $this->peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

                foreach ($this->replies as $reply) {
                    $bytes = '';
                    foreach ($reply as $word) {
                        $bytes .= ApiRouterClient::encodeLength(strlen($word)).$word;
                    }
                    fwrite($this->peer, $bytes."\0");
                }

                return $client;
            }
        };

        $this->app->instance(RouterOsApiSocket::class, $socket);

        return $socket;
    }
}
