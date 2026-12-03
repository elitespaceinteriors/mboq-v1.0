<?php

namespace App\Services;

final class AccessControlService
{
    private const FEATURES = [
        ['MBOQ', 'mboq.quotations', 'Quotations', ['create', 'read', 'update', 'delete', 'submit', 'approve', 'export']],
        ['MBOQ', 'mboq.historical_rates', 'Historical rates', ['read', 'propose', 'edit', 'approve']],
        ['MBOQ', 'mboq.purchase_orders', 'Purchase orders', ['create', 'read', 'update', 'amend', 'approve', 'export']],
        ['MBOQ', 'mboq.clients', 'Clients', ['read']],
        ['MBOQ', 'mboq.suppliers', 'Suppliers', ['read']],
        ['MBOQ', 'mboq.audit', 'Operational audit', ['read']],
        ['Finance', 'finance.invoices', 'Invoices', ['create', 'read', 'update', 'export']],
        ['CRM', 'crm.leads', 'Leads', ['create', 'read', 'update', 'delete', 'assign', 'export']],
        ['Projects', 'projects.site_reports', 'Site reports', ['create', 'read', 'update', 'approve']],
        ['HR', 'hr.attendance', 'Attendance', ['check_in', 'read', 'correct', 'approve']],
        ['HUB', 'hub.access_management', 'Employee access control', ['read', 'assign', 'revoke', 'preview']],
        ['HUB', 'hub.integrations', 'Integration status', ['read_status', 'configure', 'rotate_secret']],
    ];

    private const MANAGER_ACTIONS = ['create', 'read', 'update', 'submit', 'approve', 'export', 'amend', 'assign', 'preview', 'read_status', 'check_in', 'correct', 'propose', 'edit'];

    private const MEMBER_ACTIONS = ['read', 'read_status', 'preview'];

    public function capabilities(string $role): array
    {
        return match ($role) {
            'admin' => ['workspace:read', 'workspace:write', 'records:approve', 'settings:write'],
            'manager' => ['workspace:read', 'workspace:write', 'records:approve'],
            'member' => ['workspace:read'],
            default => [],
        };
    }

    public function hasCapability(string $role, string $capability): bool
    {
        return in_array($capability, $this->capabilities($role), true);
    }

    public function grantsForRole(string $role): array
    {
        $normalized = strtolower($role ?: 'member');
        $allowed = match ($normalized) {
            'admin' => null,
            'manager' => self::MANAGER_ACTIONS,
            default => self::MEMBER_ACTIONS,
        };

        $grants = [];
        foreach (self::FEATURES as [, $featureKey, , $actions]) {
            foreach ($actions as $actionKey) {
                if ($allowed !== null && ! in_array($actionKey, $allowed, true)) {
                    continue;
                }

                $grants[] = [
                    'featureKey' => $featureKey,
                    'actionKey' => $actionKey,
                    'scopeDefinition' => ['scope' => 'organization'],
                    'source' => 'role:'.$normalized,
                ];
            }
        }

        return $grants;
    }

    public function context(array $identity): array
    {
        $organizationId = (string) config('hub.organization_id');
        $authorityRole = match ($identity['role'] ?? 'member') {
            'admin' => 'Admin',
            'manager' => 'Manager',
            default => 'Team',
        };

        return [
            'userId' => (string) $identity['id'],
            'role' => (string) ($identity['role'] ?? 'member'),
            'authorityRole' => $authorityRole,
            'selectedOrganizationId' => $organizationId,
            'memberships' => [[
                'organizationId' => $organizationId,
                'departmentIds' => [],
                'authorityRole' => $authorityRole,
                'status' => 'active',
            ]],
            'grants' => $this->grantsForRole((string) ($identity['role'] ?? 'member')),
            'overrides' => [],
            'delegationLimits' => [],
            'now' => now(),
        ];
    }

    public function evaluate(array $context, string $featureKey, string $actionKey, array $resource = []): array
    {
        $feature = collect(self::FEATURES)->first(fn (array $candidate): bool => $candidate[1] === $featureKey);
        if (! $feature || ! in_array($actionKey, $feature[3], true)) {
            return ['allowed' => false, 'reason' => 'unknown_feature_or_action', 'featureKey' => $featureKey, 'actionKey' => $actionKey];
        }

        $organizationId = $context['selectedOrganizationId'] ?? null;
        $membership = collect($context['memberships'] ?? [])->first(fn (array $candidate): bool => ($candidate['organizationId'] ?? null) === $organizationId && ($candidate['status'] ?? 'active') !== 'revoked');
        if (! $organizationId || ! $membership) {
            return ['allowed' => false, 'reason' => 'organization_not_authorized', 'featureKey' => $featureKey, 'actionKey' => $actionKey];
        }

        $now = $context['now'] instanceof \DateTimeInterface ? $context['now']->getTimestamp() : now()->timestamp;
        $matches = fn (array $item): bool => ($item['featureKey'] ?? null) === $featureKey && ($item['actionKey'] ?? null) === $actionKey;
        $active = fn (array $item): bool => ! isset($item['expiresAt']) || strtotime((string) $item['expiresAt']) > $now;
        $inScope = fn (array $item): bool => $this->scopeMatches($item['scopeDefinition'] ?? [], $context, $resource);

        $denial = collect($context['overrides'] ?? [])->first(fn (array $item): bool => $matches($item) && ($item['effect'] ?? null) === 'deny' && $active($item) && $inScope($item));
        if ($denial) {
            return ['allowed' => false, 'reason' => 'explicit_denial', 'source' => $denial['source'] ?? 'override', 'featureKey' => $featureKey, 'actionKey' => $actionKey];
        }

        if (($context['authorityRole'] ?? null) === 'Manager') {
            $withinCeiling = collect($context['delegationLimits'] ?? [])->contains(fn (array $item): bool => $matches($item) && $active($item) && $inScope($item));
            if (! $withinCeiling) {
                return ['allowed' => false, 'reason' => 'delegation_ceiling', 'featureKey' => $featureKey, 'actionKey' => $actionKey];
            }
        }

        $grant = collect($context['grants'] ?? [])->first(fn (array $item): bool => $matches($item) && ($item['effect'] ?? null) !== 'deny' && $active($item) && $inScope($item));
        if (! $grant) {
            return ['allowed' => false, 'reason' => 'no_matching_grant', 'featureKey' => $featureKey, 'actionKey' => $actionKey];
        }

        $scope = $grant['scopeDefinition']['scope'] ?? $grant['scopeDefinition']['type'] ?? 'organization';

        return ['allowed' => true, 'reason' => 'grant', 'source' => $grant['source'] ?? 'template', 'scope' => $scope, 'featureKey' => $featureKey, 'actionKey' => $actionKey];
    }

    public function effectivePermissions(array $context): array
    {
        $permissions = [];
        foreach (self::FEATURES as [$app, $featureKey, $featureName, $actions]) {
            foreach ($actions as $actionKey) {
                $permissions[] = array_merge(
                    ['app' => $app, 'featureKey' => $featureKey, 'featureName' => $featureName, 'actionKey' => $actionKey],
                    $this->evaluate($context, $featureKey, $actionKey, ['organizationId' => $context['selectedOrganizationId'] ?? null]),
                );
            }
        }

        return $permissions;
    }

    public function registry(): array
    {
        return array_map(fn (array $feature): array => [
            'app' => $feature[0],
            'key' => $feature[1],
            'name' => $feature[2],
            'actions' => $feature[3],
        ], self::FEATURES);
    }

    private function scopeMatches(array $definition, array $context, array $resource): bool
    {
        $scope = $definition['scope'] ?? $definition['type'] ?? 'organization';
        $userId = (string) ($context['userId'] ?? '');
        $departmentIds = array_map('strval', $context['departmentIds'] ?? []);

        return match ($scope) {
            'own' => ($resource['ownerUserId'] ?? null) === $userId || ($resource['createdBy'] ?? null) === $userId,
            'assigned' => in_array($userId, array_map('strval', $resource['assignedUserIds'] ?? []), true)
                || (bool) array_intersect($departmentIds, array_map('strval', $resource['assignedDepartmentIds'] ?? [])),
            'department' => in_array((string) ($resource['departmentId'] ?? ''), $departmentIds, true),
            'organization' => (string) ($resource['organizationId'] ?? '') === (string) ($context['selectedOrganizationId'] ?? ''),
            'custom' => $this->customScopeMatches($definition, $resource),
            default => false,
        };
    }

    private function customScopeMatches(array $definition, array $resource): bool
    {
        foreach (['organizationIds' => 'organizationId', 'departmentIds' => 'departmentId', 'projectIds' => 'projectId', 'clientIds' => 'clientId', 'teamIds' => 'teamId'] as $scopeKey => $resourceKey) {
            if (isset($definition[$scopeKey]) && ! in_array((string) ($resource[$resourceKey] ?? ''), array_map('strval', $definition[$scopeKey]), true)) {
                return false;
            }
        }

        return true;
    }
}
