<?php

namespace GoftinoBridge\Console;

use GoftinoBridge\Bridge;
use Illuminate\Console\Command;

class RetryCommand extends Command
{
    protected $signature = 'goftino:retry';
    protected $description = 'Send the Telegram/Bale/Goftino messages that are still waiting';

    public function handle(Bridge $bridge): int
    {
        $this->info($bridge->deliverDue() . ' chat(s) handled');
        return self::SUCCESS;
    }
}
