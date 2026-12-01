<?php

namespace App\Console\Commands;

use App\Services\OfficeCollaboration;
use Illuminate\Console\Command;

class ExpireOfficeAccess extends Command
{
    protected $signature = 'office:expire-access {--watch : Check access every 15 seconds}';

    protected $description = 'Disconnect expired or revoked ONLYOFFICE participants';

    public function handle(OfficeCollaboration $office): int
    {
        do {
            $office->sweep();
            if (! $this->option('watch')) {
                break;
            }
            sleep(15);
        } while (true);

        return self::SUCCESS;
    }
}
