<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\User;
use App\Services\ClientPortalProvisioningService;
use Illuminate\Database\Seeder;

/** Local manual testing only. Do not commit or run on a live server. */
class LocalTestClientSeeder extends Seeder
{
    private const EMAIL = 'client@example.test';

    private const PASSWORD = 'Test-6fad7aa1d2f6';

    public function run(): void
    {
        $host = config('database.connections.'.config('database.default').'.host');

        abort_unless(app()->environment('local', 'testing') && in_array($host, [null, 'localhost', '127.0.0.1'], true), 403, 'Local database only.');

        // Nothing leaves this machine while the account is set up.
        config(['mail.default' => 'array', 'queue.default' => 'sync']);

        $creatorId = User::role('admin')->orderBy('id')->value('id') ?? User::orderBy('id')->value('id');
        abort_unless($creatorId, 500, 'Create a staff user first.');

        $customer = Customer::firstOrCreate(
            ['email' => self::EMAIL],
            ['name' => 'Test Cafe', 'company' => 'Test Cafe', 'status' => 'active', 'portal_enabled' => true, 'created_by' => $creatorId],
        );

        $user = User::where('email', self::EMAIL)->orWhere('username', 'testclient')->first()
            ?? app(ClientPortalProvisioningService::class)->createUser($customer, ['name' => 'Test Client', 'username' => 'testclient']);

        $customer->portalUsers()->syncWithoutDetaching([$user->getKey()]);
        $user->forceFill(['password' => bcrypt(self::PASSWORD), 'is_active' => true])->save();

        $this->command?->info('Test client ready: '.self::EMAIL.' (password is in LocalTestClientSeeder.php)');
    }
}
