<?php

namespace Voikit\Laravel\Commands;

use Illuminate\Console\Command;
use Voikit\Sync\Worker;
use Voikit\VoikitException;

class PairCommand extends Command
{
    protected $signature = 'voikit:pair {code : the pairing code from the Voikit panel} {--host= : the Voikit server (default: config voikit.base_url)} {--name= : the connection\'s name}';

    protected $description = 'Connect this shop to a Voikit account with a one-time pairing code';

    public function handle(Worker $worker)
    {
        try {
            $creds = $worker->pair($this->option('host') ?: config('voikit.base_url'), $this->argument('code'), $this->option('name'));
        } catch (VoikitException $e) {
            $this->error($e->getMessage() . ($e->errorCode ? ' (' . $e->errorCode . ')' : ''));

            return 1;
        }
        $this->info('Connected: ' . $creds['host'] . ' (' . $creds['connectorId'] . '). The first full sync runs with voikit:work.');

        return 0;
    }
}
