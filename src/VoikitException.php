<?php

namespace Voikit;

/**
 * Anything Voikit refused or that could not reach it.
 *
 *   $status      the HTTP status (0 when Voikit could not be reached)
 *   $errorCode   a stable code: INVALID_CODE, PAUSED, REVOKED, RATE_LIMIT_EXCEEDED, NETWORK, TIMEOUT…
 *   $retryAfter  seconds, from Retry-After (null when Voikit did not say)
 *   $requestId   give this to Voikit support
 */
class VoikitException extends \Exception
{
    public $status;
    public $errorCode;
    public $retryAfter;
    public $requestId;
    public $details;

    public function __construct($status, $errorCode, $message, $retryAfter = null, $requestId = null, $details = null)
    {
        parent::__construct((string) $message);
        $this->status = (int) $status;
        $this->errorCode = (string) $errorCode;
        $this->retryAfter = $retryAfter === null ? null : (int) $retryAfter;
        $this->requestId = $requestId === null ? null : (string) $requestId;
        $this->details = $details;
    }
}
