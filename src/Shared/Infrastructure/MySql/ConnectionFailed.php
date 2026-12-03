<?php

declare(strict_types=1);

namespace Emorfiq\Shared\Infrastructure\MySql;

/**
 * A MySQL connection could not be opened or set up; never chains the cause, whose trace may hold the password.
 */
final class ConnectionFailed extends \RuntimeException {}
