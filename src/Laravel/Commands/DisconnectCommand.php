<?php

namespace Voikit\Laravel\Commands;

use Illuminate\Console\Command;
use Voikit\Sync\Worker;

class DisconnectCommand extends Command
{
    protected $signature = 'voikit:disconnect {--local : only forget the connection here, without telling Voikit}';

    protected $description = 'Disconnect this shop from Voikit (the knowledge stays in the Voikit account)';

    public function handle(Worker $worker)
    {
        $worker->disconnect(!$this->option('local'));
        $this->info('Disconnected.');

        return 0;
    }
}
