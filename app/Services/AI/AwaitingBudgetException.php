<?php

namespace App\Services\AI;

use RuntimeException;

/** Claude is required but today's budget cannot cover it; run again after the UTC rollover. */
class AwaitingBudgetException extends RuntimeException {}
