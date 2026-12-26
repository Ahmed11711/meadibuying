<?php

namespace App\Support;

use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;

/** Monolog "tap" مضاف لكل القنوات في config/logging.php */
class ScrubLogs
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface && ! $handler->getFormatter() instanceof SecretScrubber) {
                $handler->setFormatter(new SecretScrubber($handler->getFormatter()));
            }
        }
    }
}
