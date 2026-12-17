<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Extract the first human-readable validation error message for API consumers.
     */
    protected function firstValidationMessage(\Illuminate\Validation\ValidationException $e, string $fallback = 'Validation failed.'): string
    {
        $first = collect($e->errors())->flatten()->first();
        return is_string($first) && trim($first) !== '' ? $first : $fallback;
    }

    /**
     * Resolve the authenticated user from Sanctum or default guard.
     */
    protected function currentAuthUser(?Request $request = null): ?User
    {
        $req = $request ?? request();
        return $req->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
    }

    /**
     * Normalize role string across legacy and current display names.
     */
    protected function normalizeUserRole(?User $user): string
    {
        $raw = strtolower(trim((string) ($user?->role ?? '')));
        $norm = preg_replace('/[\s-]+/', '_', $raw);

        return match ($norm) {
            'super_admin', 'admin' => 'super_admin',
            'sales_manager', 'manager' => 'sales_manager',
            'sales_executive', 'sales_rep', 'sales_consultant', 'executive', 'sales' => 'sales_executive',
            'receptionist', 'backoffice', 'back_office' => 'receptionist',
            'accountant', 'accounts' => 'accountant',
            default => $norm,
        };
    }

    protected function isSuperAdminRole(?User $user): bool
    {
        return $this->normalizeUserRole($user) === 'super_admin';
    }

    protected function isSalesManagerRole(?User $user): bool
    {
        return $this->normalizeUserRole($user) === 'sales_manager';
    }

    protected function isSalesExecutiveRole(?User $user): bool
    {
        return $this->normalizeUserRole($user) === 'sales_executive';
    }

    protected function isBackofficeRole(?User $user): bool
    {
        return $this->normalizeUserRole($user) === 'receptionist';
    }

    /**
     * Return user IDs visible to the given user based on team hierarchy.
     * Sales Manager sees their assigned Sales Executives (+ optionally themselves).
     * Sales Executive sees only themselves.
     * Returns empty array for global roles (Admin / Backoffice / Accountant).
     */
    protected function getScopedTeamUserIds(?User $user, bool $includeSelf = true): array
    {
        if (!$user) {
            return [];
        }

        if ($this->isSalesManagerRole($user)) {
            $execIds = User::where('sales_manager_id', $user->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if ($includeSelf) {
                $execIds[] = (int) $user->id;
            }

            return array_values(array_unique($execIds));
        }

        if ($this->isSalesExecutiveRole($user)) {
            return [(int) $user->id];
        }

        return [];
    }

    /**
     * Restrict a query by a user ID column when the caller is Sales Manager or Sales Executive.
     */
    protected function applyUserColumnScope($query, string $column, ?User $user, bool $includeSelf = true)
    {
        if (!$user || (!$this->isSalesManagerRole($user) && !$this->isSalesExecutiveRole($user))) {
            return $query;
        }

        $ids = $this->getScopedTeamUserIds($user, $includeSelf);
        return $query->whereIn($column, !empty($ids) ? $ids : [-1]);
    }

    /**
     * Restrict a query where records link via direct user column(s) OR an indirect lead.assigned_to relation.
     */
    protected function applyUserOrLeadScope($query, ?User $user, string|array $directColumns = 'user_id', string $leadRelation = 'lead', bool $includeTrashedLead = true)
    {
        if (!$user || (!$this->isSalesManagerRole($user) && !$this->isSalesExecutiveRole($user))) {
            return $query;
        }

        $ids = $this->getScopedTeamUserIds($user, true);
        $ids = !empty($ids) ? $ids : [-1];
        $cols = is_array($directColumns) ? $directColumns : [$directColumns];

        return $query->where(function ($q) use ($cols, $ids, $leadRelation, $includeTrashedLead) {
            foreach ($cols as $idx => $col) {
                $method = $idx === 0 ? 'whereIn' : 'orWhereIn';
                $q->{$method}($col, $ids);
            }
            if ($leadRelation !== '') {
                $q->orWhereHas($leadRelation, function ($leadQuery) use ($ids, $includeTrashedLead) {
                    if ($includeTrashedLead && method_exists($leadQuery->getModel(), 'bootSoftDeletes')) {
                        $leadQuery->withTrashed();
                    }
                    $leadQuery->whereIn('assigned_to', $ids);
                });
            }
        });
    }

    /**
     * Check whether the authenticated user can access a specific record owned by any of the given user IDs.
     */
    protected function canAccessTeamRecord(?User $user, ...$ownerIds): bool
    {
        if (!$user || (!$this->isSalesManagerRole($user) && !$this->isSalesExecutiveRole($user))) {
            return true;
        }

        $allowed = $this->getScopedTeamUserIds($user, true);
        foreach ($ownerIds as $ownerId) {
            if ($ownerId !== null && $ownerId !== '' && in_array((int) $ownerId, $allowed, true)) {
                return true;
            }
        }

        return false;
    }
}
