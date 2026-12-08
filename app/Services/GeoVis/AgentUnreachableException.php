<?php

namespace App\Services\GeoVis;

/**
 * The host agent could not be reached at all (connection refused,
 * timeout, DNS). Distinct from AgentException: the agent never
 * answered, so there is no agent-side reason to show.
 */
class AgentUnreachableException extends AgentException {}
