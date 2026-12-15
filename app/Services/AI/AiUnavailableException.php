<?php

namespace App\Services\AI;

use RuntimeException;

/** Neither provider can complete the task; it is marked for review (PRD §9.4). */
class AiUnavailableException extends RuntimeException {}
