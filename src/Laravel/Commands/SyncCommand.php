<?php

namespace Voikit\Laravel\Commands;

use Illuminate\Console\Command;
use Voikit\Sync\Worker;

class SyncCommand extends Command
{
    protected $signature = 'voikit:sync {stream? : products, faq or pages (default: all)} {--seconds=600}';

    protected $description = 'A full sync now: Voikit removes what the shop no longer has';

    public function handle(Worker $worker)
    {
        if (!$worker->connected()) {
            $this->error('Not connected to Voikit.');

            return 1;
        }
        $stream = $this->argument('stream');
        $worker->requestFullSync($stream ? [$stream] : null);
        $r = $worker->work((int) $this->option('seconds'));
        $this->line(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $r['stopped'] && $r['stopped'] !== 'busy' ? 1 : 0;
    }
}
