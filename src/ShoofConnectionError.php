<?php

declare(strict_types=1);

namespace ShoofAI;

/** The request got no response: a network error or a timeout. */
final class ShoofConnectionError extends \RuntimeException implements ShoofException
{
}
