<?php

namespace App\Console\Commands;

use App\Services\SupportAccess;
use Illuminate\Console\Command;

/** Switches the support user off once its window has run out, even if nobody is clicking. */
class SupportSweep extends Command
{
    protected $signature = 'support:sweep';

    protected $description = 'Close an expired MensaOS support session';

    public function handle(SupportAccess $svc): int
    {
        if (! SupportAccess::window() && $svc->end('expired')) {
            $this->info('Closed an expired support session.');
        }

        return self::SUCCESS;
    }
}
