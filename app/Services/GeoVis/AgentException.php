<?php

namespace App\Services\GeoVis;

use RuntimeException;

/**
 * The host agent answered with an error (4xx/5xx, unknown job, bad
 * payload). The message is the agent's own, already user-facing.
 */
class AgentException extends RuntimeException {}
