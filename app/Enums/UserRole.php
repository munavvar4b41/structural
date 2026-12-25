<?php

namespace App\Enums;

use App\Models\User;
use Illuminate\Support\Str;

enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case TeamHead = 'team_head';
    case Staff = 'staff';
    case Client = 'client';

    public function isInternal(): bool
    {
        return $this !== self::Client;
    }

    public function isClient(): bool
    {
        return $this === self::Client;
    }

    /**
     * Whether this role may view or edit org-wide company settings (Spatie).
     */
    public function canManageCompanySettings(): bool
    {
        return $this === self::SuperAdmin;
    }

    /**
     * Whether this role may manage leave emails, careers emails, and task tags.
     */
    public function canManageAdminSettings(): bool
    {
        return $this === self::SuperAdmin;
    }

    public function canManageCareers(): bool
    {
        return $this === self::SuperAdmin || $this === self::Admin;
    }

    /**
     * Super Admin and Admin may approve or reject leave requests.
     */
    public function canApproveLeaveRequests(): bool
    {
        return $this === self::SuperAdmin || $this === self::Admin;
    }

    /**
     * Whether this role may use admin user management (list/create/edit/delete users).
     */
    public function canManageUsers(): bool
    {
        return $this === self::SuperAdmin || $this === self::Admin;
    }

    public function canManageProjects(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin, self::TeamHead], true);
    }

    /**
     * Whether this role may create project requirements (project policy still applies).
     */
    public function canCreateProjectRequirements(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin, self::TeamHead, self::Client], true);
    }

    /**
     * Whether this role may assign requirement reviewers by default (plus responsible user in policy).
     */
    public function canAssignRequirementReviewersByRole(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin, self::TeamHead], true);
    }

    /**
     * Whether this role may confirm, reject, or reopen project proposals.
     */
    public function canReviewProjectProposals(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin, self::TeamHead, self::Client], true);
    }

    /**
     * Whether this role may list and view every project (not limited by team membership).
     */
    public function canViewAllProjects(): bool
    {
        return $this === self::SuperAdmin || $this === self::Admin;
    }

    public function label(): string
    {
        return Str::title(str_replace('_', ' ', $this->value));
    }

    /**
     * Roles the actor may assign when creating or updating users.
     *
     * @return list<self>
     */
    public static function assignableRolesForActor(User $actor): array
    {
        if ($actor->role === self::SuperAdmin) {
            return self::cases();
        }

        if ($actor->role === self::Admin) {
            return [self::TeamHead, self::Staff, self::Client];
        }

        return [];
    }

    /**
     * Roles the actor may use when filtering the user directory.
     *
     * @return list<self>
     */
    public static function filterableRolesForActor(User $actor): array
    {
        if (! $actor->canManageUsers()) {
            return [];
        }

        return self::cases();
    }

    /**
     * @return list<string>
     */
    public static function filterableRoleValuesForActor(User $actor): array
    {
        return array_map(
            static fn (self $role): string => $role->value,
            self::filterableRolesForActor($actor),
        );
    }

    /**
     * @return list<string>
     */
    public static function assignableRoleValuesForActor(User $actor): array
    {
        return array_map(
            static fn (self $role): string => $role->value,
            self::assignableRolesForActor($actor),
        );
    }

    /**
     * @return array<int, self>
     */
    public static function internalCases(): array
    {
        return [
            self::SuperAdmin,
            self::Admin,
            self::TeamHead,
            self::Staff,
        ];
    }
}
