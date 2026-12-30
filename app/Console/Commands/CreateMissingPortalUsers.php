<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\ClientPortalProvisioningService;
use Illuminate\Console\Command;

class CreateMissingPortalUsers extends Command
{
    protected $signature = 'portal:create-missing-users {--dry-run : List the customers without creating anything}';

    protected $description = 'Create the default client portal user for every customer that has none';

    public function handle(ClientPortalProvisioningService $provisioning): int
    {
        $rows = [];

        foreach (Customer::query()->whereDoesntHave('portalUsers')->orderBy('id')->get() as $customer) {
            $username = $this->option('dry-run')
                ? '(not created)'
                : ($provisioning->ensureUser($customer)?->username ?? '(skipped: client role missing)');

            $rows[] = [$customer->id, $customer->name, $username, $customer->portal_enabled ? 'enabled' : 'disabled'];
        }

        $this->table(['ID', 'Customer', 'Username', 'Portal'], $rows);
        $this->info(count($rows).' customer(s) had no portal user.');

        return self::SUCCESS;
    }
}
