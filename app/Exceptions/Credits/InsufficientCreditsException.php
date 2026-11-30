<?php

declare(strict_types=1);

namespace App\Exceptions\Credits;

use Exception;

class InsufficientCreditsException extends Exception
{
    protected $message = 'Insufficient credits to start a new generation.';
}
