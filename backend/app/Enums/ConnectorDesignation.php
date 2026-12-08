<?php

namespace App\Enums;

/**
 * Leadership designations. Level = MIN(6, network_depth + 1), where
 * network_depth is the number of generations below the connector — never the
 * total head-count. Recognition/team-development milestones only; they carry
 * no commission or financial reward.
 */
enum ConnectorDesignation: int
{
    case Connector = 1;
    case TeamLeader = 2;
    case SeniorTeamLeader = 3;
    case TeamManager = 4;
    case SeniorTeamManager = 5;
    case TeamDirector = 6;

    public const MAX_LEVEL = 6;

    public function label(): string
    {
        return match ($this) {
            self::Connector => 'Connector',
            self::TeamLeader => 'Team Leader',
            self::SeniorTeamLeader => 'Sr. Team Leader',
            self::TeamManager => 'Team Manager',
            self::SeniorTeamManager => 'Sr. Team Manager',
            self::TeamDirector => 'Team Director',
        };
    }

    /** Generations of downline required to hold this designation. */
    public function requiredDepth(): int
    {
        return $this->value - 1;
    }

    public static function levelForDepth(int $depth): int
    {
        return min(self::MAX_LEVEL, max(0, $depth) + 1);
    }

    public static function forDepth(int $depth): self
    {
        return self::from(self::levelForDepth($depth));
    }

    public function next(): ?self
    {
        return $this->value >= self::MAX_LEVEL ? null : self::from($this->value + 1);
    }

    /**
     * @return array<int, array{level: int, label: string, required_depth: int}>
     */
    public static function catalogue(): array
    {
        return array_map(static fn (self $d): array => [
            'level' => $d->value,
            'label' => $d->label(),
            'required_depth' => $d->requiredDepth(),
        ], self::cases());
    }
}
