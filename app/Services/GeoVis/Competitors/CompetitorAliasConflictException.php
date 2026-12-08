<?php

namespace App\Services\GeoVis\Competitors;

use InvalidArgumentException;

/**
 * The alias no-steal rule: a spelling already attached to one entity
 * (as its name or one of its aliases) is refused — not moved — when
 * another entity tries to claim it.
 */
final class CompetitorAliasConflictException extends InvalidArgumentException
{
    public function __construct(
        public readonly string $term,
        public readonly string $ownerName,
    ) {
        parent::__construct(
            "The spelling '{$term}' already belongs to '{$ownerName}' and cannot be attached to another competitor."
        );
    }
}
