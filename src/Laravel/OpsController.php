<?php

namespace Voikit\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Voikit\Sync\Worker;

/**
 * Voikit's live questions (POST <endpoint>/ops/<key> and <endpoint>/ping):
 * signature, time window and nonce checked by the SDK, then the adapter's
 * runOperation answers.
 */
class OpsController extends Controller
{
    public function handle(Request $request, Worker $worker)
    {
        list($status, $reply) = $worker->answer($request->method(), $request->getRequestUri(), $request->headers->all(), $request->getContent());

        return response()->json($reply, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
