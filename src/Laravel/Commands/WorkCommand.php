<?php

namespace Voikit\Laravel\Commands;

use Illuminate\Console\Command;
use Voikit\Sync\Worker;

class WorkCommand extends Command
{
    protected $signature = 'voikit:work {--seconds=50 : stop before this many seconds}';

    protected $description = 'Send what waits for Voikit: heartbeat, full syncs, changes, events (schedule every minute)';

    public function handle(Worker $worker)
    {
        $r = $worker->work((int) $this->option('seconds'));
        if ($this->output->isVerbose()) {
            $this->line(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return 0;
    }
}
