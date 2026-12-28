<?php

namespace Tests\Feature\Imports;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\SubscriberImport;
use App\Models\User;
use App\Services\Imports\ImportCsv;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

trait CreatesImports
{
    private Account $account;

    private User $owner;

    private function setUpImports(): void
    {
        Storage::fake('local');
        $this->account = Account::query()->create(['company_name' => 'Acme', 'timezone' => 'Africa/Kampala', 'country_code' => 'UG']);
        $this->owner = $this->member($this->account);
        app(TenantContext::class)->set($this->account);
    }

    private function upload(array $rows): SubscriberImport
    {
        $response = $this->actingAs($this->owner)->post(route('imports.store'), ['file' => $this->file($rows)]);
        $response->assertSessionHasNoErrors();
        $import = SubscriberImport::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('imports.show', $import));

        return $import;
    }

    private function row(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'pppoe',
            'name' => 'Jane Doe',
            'username' => 'jane',
            'password' => 's3cret-pass',
            'phone' => '+256700123456',
            'email' => 'jane@example.com',
            'address' => 'Plot 4',
            'package' => '',
            'router' => '',
            'expires_at' => '',
        ];
    }

    private function file(array $rows): UploadedFile
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ImportCsv::COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn ($column) => $row[$column], ImportCsv::COLUMNS), ',', '"', '');
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return UploadedFile::fake()->createWithContent('customers.csv', $contents);
    }

    private function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function router(Account $account, string $name): MikrotikDevice
    {
        return app(TenantContext::class)->runAs($account, function () use ($account, $name) {
            $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);

            return MikrotikDevice::query()->create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'name' => $name,
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'online',
            ]);
        });
    }
}
