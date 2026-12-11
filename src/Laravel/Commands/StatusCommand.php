<?php

namespace Voikit\Laravel\Commands;

use Illuminate\Console\Command;
use Voikit\Sync\Worker;

class StatusCommand extends Command
{
    protected $signature = 'voikit:status';

    protected $description = 'The connection to Voikit: state, queue, last syncs, last error';

    public function handle(Worker $worker)
    {
        $this->line(json_encode($worker->status(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return 0;
    }
}
