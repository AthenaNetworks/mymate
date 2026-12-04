<?php

namespace App\Console\Commands;

use App\Actions\Links\SuggestHostLinks;
use Illuminate\Console\Command;

/**
 * Place hosts without LLDP on their switch port from the forwarding and ARP tables (#106). Runs
 * on the scheduler; safe to run by hand, it only adds to the link suggestion queue.
 */
class SuggestHostLinksCommand extends Command
{
    protected $signature = 'mymate:links:suggest-hosts';

    protected $description = 'Suggest links for hosts without LLDP from switch forwarding tables and ARP';

    public function handle(SuggestHostLinks $suggest): int
    {
        $this->info($suggest().' host link suggestion(s) added or refreshed.');

        return self::SUCCESS;
    }
}
