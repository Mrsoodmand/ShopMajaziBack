<?php

namespace GoftinoBridge;

/** A failed call to Goftino or a bot. The message never holds a token: it is saved in the database and logged. */
class BridgeException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $permanent = false, // trying again cannot help
        public readonly ?int $retryAfter = null, // seconds
        public readonly ?int $status = null,     // what the other side answered; null: no answer
    ) {
        parent::__construct($message);
    }
}
