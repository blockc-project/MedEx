<?php

declare(strict_types=1);

namespace MedEx\Exceptions;

/** The MySQL server is not configured or not reachable: every database route answers 503. */
final class DatabaseUnavailableException extends HttpException
{
    public function __construct(string $message = 'MySQL database is not connected. Start your MySQL server and verify .env settings.')
    {
        parent::__construct(503, $message);
    }
}
