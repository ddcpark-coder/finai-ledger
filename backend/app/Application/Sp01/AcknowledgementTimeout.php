<?php

declare(strict_types=1);
namespace App\Application\Sp01;

/** Explicit synthetic transport timeout; no payload or credential is required. */
final class AcknowledgementTimeout extends \RuntimeException {}
