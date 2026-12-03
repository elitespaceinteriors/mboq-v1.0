<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class LegacyMarketingStore
{
    private const COMPANIES = [
        ['id' => 'elite', 'name' => 'Elite Space Interiors'],
        ['id' => 'ergo', 'name' => 'Ergo India'],
        ['id' => 'designbooth', 'name' => 'Designbooth'],
    ];

    public function __construct(
        private readonly ConnectionInterface $database,
        private readonly string $actorId,
    ) {}

    public function isReady(): bool
    {
        $schema = $this->database->getSchemaBuilder();

        return $schema->hasTable('mkt_state')
            && $schema->hasTable('mkt_contacts')
            && $schema->hasTable('mkt_accounts');
    }

    public function owner(): bool
    {
        return (string) $this->database->table('mkt_state')->where('key', 'owner')->value('value') === $this->actorId;
    }

    public function requireOwner(): void
    {
        if (! $this->owner()) {
            throw new MarketingAccessException('Only the Marketing owner can perform this action.', 403);
        }
    }

    /** @return list<string> */
    public function allowedCompanies(): array
    {
        if ($this->owner()) {
            return array_column(self::COMPANIES, 'id');
        }

        return $this->database->table('mkt_roles')
            ->where('actor', $this->actorId)
            ->whereIn('role', ['admin', 'operator', 'approver', 'viewer'])
            ->pluck('company')
            ->map(static fn (mixed $company): string => (string) $company)
            ->all();
    }

    public function requireCompany(string $company): void
    {
        if (! in_array($company, $this->allowedCompanies(), true)) {
            throw new MarketingAccessException('You do not have permission for this company.', 403);
        }
    }

    public function requireCompanyWrite(string $company, bool $approval = false): void
    {
        if (! in_array($company, array_column(self::COMPANIES, 'id'), true)) {
            throw new MarketingAccessException('Choose a valid sending company.', 400);
        }

        if ($this->owner()) {
            return;
        }

        $role = $this->database->table('mkt_roles')->where('actor', $this->actorId)->where('company', $company)->value('role');
        $allowed = $approval ? ['admin', 'approver'] : ['admin', 'operator', 'approver'];
        if (! in_array($role, $allowed, true)) {
            throw new MarketingAccessException('You do not have permission for this company.', 403);
        }
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function perform(string $action, array $input): array
    {
        return match ($action) {
            'initialize' => $this->initialize(),
            'source' => $this->createSource((string) ($input['label'] ?? '')),
            'consent' => $this->saveConsent($input),
            'exclude' => $this->saveExclusion($input),
            'classify' => $this->classify($input),
            'resolveConflict' => $this->resolveConflict($input),
            'merge' => $this->merge((string) ($input['fromId'] ?? ''), (string) ($input['toId'] ?? '')),
            'undoMerge' => $this->undoMerge((string) ($input['id'] ?? '')),
            'previewImport' => $this->previewImport((string) ($input['accountId'] ?? ''), (string) ($input['csv'] ?? ''), (string) ($input['mode'] ?? '')),
            'applyImport' => $this->applyImport((string) ($input['id'] ?? ''), (bool) ($input['confirmMissing'] ?? false)),
            'rollback' => $this->rollbackImport((string) ($input['id'] ?? ''), (bool) ($input['confirmed'] ?? false)),
            'saveCampaign' => $this->saveCampaign($input),
            'approveCampaign' => $this->approveCampaign($input),
            'queueCampaign' => throw new MarketingAccessException('Sending remains disabled. Complete verified Meta test onboarding and the approved transport connection before queueing.', 409),
            'cancelCampaign' => $this->cancelCampaign((string) ($input['id'] ?? '')),
            'media' => $this->saveMedia($input),
            'draftTemplate' => $this->draftTemplate($input),
            'role' => $this->saveRole($input),
            'metaTemplates', 'internalTest', 'syncRunner', 'syncStart', 'syncStep', 'syncAccept', 'daily', 'disconnect' => throw new MarketingAccessException('The required external marketing provider is not configured. No external request was made.', 503),
            default => throw new MarketingAccessException('Unknown Marketing action.', 404),
        };
    }

    /** @return array<string, mixed> */
    private function initialize(): array
    {
        $timestamp = $this->timestamp();
        $this->database->transaction(function () use ($timestamp): void {
            foreach ([
                ['key' => 'owner', 'value' => $this->actorId, 'updated' => $timestamp],
                ['key' => 'revision', 'value' => '0', 'updated' => $timestamp],
                ['key' => 'lease', 'value' => '0', 'updated' => $timestamp],
            ] as $row) {
                $this->database->table('mkt_state')->insertOrIgnore($row);
            }
        });
        $this->requireOwner();

        return ['saved' => true];
    }

    /** @return array<string, mixed> */
    private function createSource(string $label): array
    {
        $this->requireOwner();
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 160) {
            throw new MarketingAccessException('Enter a source account label (up to 160 characters).');
        }

        $id = $this->id();
        $timestamp = $this->timestamp();
        $this->write(function () use ($id, $label, $timestamp): void {
            $this->database->table('mkt_accounts')->insert([
                'id' => $id, 'label' => $label, 'kind' => 'csv', 'owner' => $this->actorId,
                'status' => 'Active', 'created' => $timestamp, 'updated' => $timestamp,
            ]);
            $this->audit('source.created', $id, ['label' => $label]);
            $this->bump();
        });

        return ['id' => $id];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function saveConsent(array $input): array
    {
        $this->requireOwner();
        $company = (string) ($input['company'] ?? '');
        $contactId = (string) ($input['contactId'] ?? '');
        $phone = $this->normalizePhone((string) ($input['phone'] ?? ''));
        $status = (string) ($input['status'] ?? '');
        if ($phone === null || ! in_array($company, array_column(self::COMPANIES, 'id'), true) || ! in_array($status, ['granted', 'denied'], true)) {
            throw new MarketingAccessException('Choose a company, valid mobile and consent state.');
        }

        $timestamp = $this->timestamp();
        $optedAt = (string) ($input['optedAt'] ?? $timestamp);
        try {
            $optedAtInstant = Carbon::parse($optedAt)->utc();
        } catch (\Throwable) {
            throw new MarketingAccessException('Consent requires a valid past date, source and evidence.');
        }
        if ($optedAtInstant->isFuture() || trim((string) ($input['evidence'] ?? '')) === '' || trim((string) ($input['source'] ?? '')) === '') {
            throw new MarketingAccessException('Consent requires a past date, source and evidence.');
        }
        if (! $this->database->table('mkt_contacts')->where('id', $contactId)->exists()) {
            throw new MarketingAccessException('Contact not found.', 404);
        }

        $this->write(function () use ($input, $company, $contactId, $phone, $status, $timestamp, $optedAtInstant): void {
            $suppression = $this->database->table('mkt_suppressions')->where('company', $company)->where('phone', $phone)->first();
            if ($status === 'granted' && $suppression) {
                $suppressionAt = Carbon::parse($suppression->created)->utc();
                if (! ($input['renewedConsent'] ?? false) || ! $optedAtInstant->greaterThan($suppressionAt)) {
                    throw new MarketingAccessException('This number is suppressed. Only explicit renewed consent dated after the opt-out can release it.');
                }
            }

            $consent = [
                'contact_id' => $contactId, 'company' => $company, 'phone' => $phone, 'status' => $status,
                'evidence' => trim((string) $input['evidence']), 'source' => trim((string) $input['source']),
                'opted_at' => $optedAtInstant->toISOString(), 'updated' => $timestamp, 'actor' => $this->actorId,
            ];
            $this->database->table('mkt_consents')->upsert($consent, ['contact_id', 'company', 'phone'], ['status', 'evidence', 'source', 'opted_at', 'updated', 'actor']);
            $this->database->table('mkt_contacts')->where('id', $contactId)->update(['updated' => $timestamp]);
            $this->audit('consent.'.$status, $contactId, [
                'company' => $company, 'phone' => $phone, 'evidence' => $input['evidence'], 'source' => $input['source'],
                'optedAt' => $input['optedAt'] ?? $timestamp, 'renewed' => (bool) ($input['renewedConsent'] ?? false),
            ]);
            $this->bump();

            if ($status === 'denied') {
                $this->database->table('mkt_suppressions')->upsert([
                    'company' => $company, 'phone' => $phone, 'reason' => 'Recorded opt-out', 'created' => $timestamp, 'actor' => $this->actorId,
                ], ['company', 'phone'], ['reason', 'created', 'actor']);
                $campaignIds = $this->database->table('mkt_campaigns')->where('company', $company)->pluck('id');
                $this->database->table('mkt_recipients')->whereIn('campaign_id', $campaignIds)->where('phone', $phone)
                    ->whereIn('status', ['Queued', 'Scheduled', 'Pending'])->update(['status' => 'Suppressed', 'updated' => $timestamp]);
            } elseif ($suppression) {
                $this->database->table('mkt_suppressions')->where('company', $company)->where('phone', $phone)->delete();
            }
        });

        return ['saved' => true];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function saveExclusion(array $input): array
    {
        $this->requireOwner();
        $contactId = (string) ($input['contactId'] ?? '');
        $company = (string) ($input['company'] ?? '');
        $reason = trim((string) ($input['reason'] ?? ''));
        $active = (bool) ($input['active'] ?? false);
        if (! in_array($company, array_column(self::COMPANIES, 'id'), true) || $reason === '') {
            throw new MarketingAccessException('Company and exclusion reason required.');
        }
        if (! $this->database->table('mkt_contacts')->where('id', $contactId)->exists()) {
            throw new MarketingAccessException('Contact not found.', 404);
        }

        $timestamp = $this->timestamp();
        $this->write(function () use ($contactId, $company, $reason, $active, $timestamp): void {
            $this->database->table('mkt_exclusions')->upsert([
                'contact_id' => $contactId, 'company' => $company, 'reason' => $reason, 'active' => (int) $active, 'updated' => $timestamp,
            ], ['contact_id', 'company'], ['reason', 'active', 'updated']);
            $this->database->table('mkt_contacts')->where('id', $contactId)->update(['updated' => $timestamp]);
            $this->audit('contact.exclusion', $contactId, ['company' => $company, 'reason' => $reason, 'active' => $active]);
            $this->bump();
        });

        return ['saved' => true];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function classify(array $input): array
    {
        $this->requireOwner();
        $ids = $input['ids'] ?? [];
        $companies = $input['companies'] ?? [];
        $relationship = (string) ($input['relationship'] ?? '');
        if (! is_array($ids) || $ids === [] || count($ids) > 4) {
            throw new MarketingAccessException('Apply between 1 and 4 contacts per request.');
        }
        if (! is_array($companies) || array_diff($companies, array_column(self::COMPANIES, 'id')) !== [] || ! in_array($relationship, ['Client', 'Supplier', 'Labor', 'Friend', 'Other'], true)) {
            throw new MarketingAccessException('Choose valid companies and one primary relationship.');
        }

        $companies = array_values(array_unique(array_map('strval', $companies)));
        $timestamp = $this->timestamp();
        $updated = 0;
        $this->write(function () use ($ids, $companies, $relationship, $input, $timestamp, &$updated): void {
            foreach ($ids as $rawId) {
                $id = (string) $rawId;
                $contact = $this->database->table('mkt_contacts')->where('id', $id)->whereNull('merged_into')->first();
                if (! $contact) {
                    throw new MarketingAccessException('Contact not found.', 404);
                }
                $beforeCompanies = $this->database->table('mkt_memberships')->where('contact_id', $id)->pluck('company')->all();
                $this->database->table('mkt_memberships')->where('contact_id', $id)->delete();
                foreach ($companies as $company) {
                    $this->database->table('mkt_memberships')->insert(['contact_id' => $id, 'company' => $company]);
                }

                $name = count($ids) === 1 && trim((string) ($input['name'] ?? '')) !== '' ? trim((string) $input['name']) : (string) $contact->name;
                $nameKey = count($ids) === 1 && trim((string) ($input['name'] ?? '')) !== '' ? $this->nameKey($name) : (string) $contact->name_key;
                $classification = $this->database->table('mkt_conflicts')->where('contact_id', $id)->where('status', 'Open')->exists()
                    ? 'Needs Review' : ($companies === [] ? 'Unassigned' : 'Assigned');
                $this->database->table('mkt_contacts')->where('id', $id)->update([
                    'relationship' => $relationship, 'classification' => $classification, 'classified_at' => $timestamp,
                    'classified_by' => $this->actorId, 'updated' => $timestamp, 'name' => $name, 'name_key' => $nameKey,
                ]);
                $this->audit('contact.classified', $id, [
                    'before' => ['companies' => $beforeCompanies, 'relationship' => $contact->relationship],
                    'after' => ['companies' => $companies, 'relationship' => $relationship],
                ]);
                $updated++;
            }
            $this->bump();
        });

        return ['updated' => $updated];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function resolveConflict(array $input): array
    {
        $this->requireOwner();
        $id = (string) ($input['id'] ?? '');
        $keepSeparate = (bool) ($input['keepSeparate'] ?? false);
        $targetId = (string) ($input['targetId'] ?? '');
        $conflict = $this->database->table('mkt_conflicts')->where('id', $id)->where('status', 'Open')->first();
        if (! $conflict) {
            throw new MarketingAccessException('Open conflict not found.', 404);
        }

        if (! $keepSeparate) {
            $candidates = json_decode((string) $conflict->candidates, true, flags: JSON_THROW_ON_ERROR);
            if (! in_array($targetId, $candidates, true)) {
                throw new MarketingAccessException('Select a proposed identity.');
            }
            $this->merge((string) $conflict->contact_id, $targetId);
        }

        $timestamp = $this->timestamp();
        $this->write(function () use ($id, $keepSeparate, $targetId, $conflict, $timestamp): void {
            $this->database->table('mkt_conflicts')->where('id', $id)->update([
                'status' => $keepSeparate ? 'Kept Separate' : 'Merged', 'resolved' => $timestamp,
            ]);
            $hasMembership = $this->database->table('mkt_memberships')->where('contact_id', $conflict->contact_id)->exists();
            $this->database->table('mkt_contacts')->where('id', $conflict->contact_id)->update([
                'classification' => $hasMembership ? 'Assigned' : 'Unassigned',
            ]);
            $this->audit('conflict.resolved', $id, ['keepSeparate' => $keepSeparate, 'targetId' => $targetId]);
            $this->bump();
        });

        return ['resolved' => true];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function saveRole(array $input): array
    {
        $this->requireOwner();
        $actor = (string) ($input['actor'] ?? '');
        $company = (string) ($input['company'] ?? '');
        $role = (string) ($input['role'] ?? '');
        if ($actor === '' || ! in_array($company, array_column(self::COMPANIES, 'id'), true) || ! in_array($role, ['viewer', 'operator', 'approver', 'admin', 'remove'], true)) {
            throw new MarketingAccessException('A platform user ID, company and role are required.');
        }

        $this->write(function () use ($actor, $company, $role): void {
            $this->database->table('mkt_roles')->where('actor', $actor)->where('company', $company)->delete();
            if ($role !== 'remove') {
                $this->database->table('mkt_roles')->insert(['actor' => $actor, 'company' => $company, 'role' => $role]);
            }
            $this->audit('role.updated', $actor, ['company' => $company, 'role' => $role]);
        });

        return ['saved' => true];
    }

    /** @return array<string, mixed> */
    public function previewGoogleContacts(string $accountId, array $people, string $mode): array
    {
        $rows = [];
        foreach ($people as $person) {
            if (! is_array($person) || ! is_string($person['resourceName'] ?? null) || $person['resourceName'] === '') {
                throw new MarketingAccessException('Google returned a contact without a stable identity.', 409);
            }
            $rows[] = $person;
        }
        if (count($rows) > 10_000) {
            throw new MarketingAccessException('This account exceeds the current 10,000-contact review limit.', 409);
        }
        $csvRows = [['Name', 'Phone 1 - Value', 'Email 1 - Value', 'Organization 1 - Name', 'Notes', 'Group Membership']];
        foreach ($rows as $person) {
            $csvRows[] = [
                (string) ($person['names'][0]['displayName'] ?? 'Unnamed contact'),
                implode('; ', array_map(static fn (array $phone): string => (string) ($phone['canonicalForm'] ?? $phone['value'] ?? ''), is_array($person['phoneNumbers'] ?? null) ? $person['phoneNumbers'] : [])),
                implode('; ', array_map(static fn (array $email): string => (string) ($email['value'] ?? ''), is_array($person['emailAddresses'] ?? null) ? $person['emailAddresses'] : [])),
                (string) ($person['organizations'][0]['name'] ?? ''),
                (string) ($person['biographies'][0]['value'] ?? ''),
                implode('; ', array_map(static fn (array $membership): string => (string) ($membership['contactGroupMembership']['contactGroupResourceName'] ?? ''), is_array($person['memberships'] ?? null) ? $person['memberships'] : [])),
            ];
        }
        $stream = fopen('php://temp', 'r+');
        foreach ($csvRows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $this->previewImport($accountId, is_string($csv) ? $csv : '', $mode, $rows);
    }

    private function previewImport(string $accountId, string $csv, string $mode, array $googlePeople = []): array
    {
        $this->requireOwner();
        if (! in_array($mode, ['incremental', 'snapshot'], true)) {
            throw new MarketingAccessException('Choose incremental or full snapshot mode.');
        }
        $inputRows = $this->parseCsvContacts($csv);
        if ($googlePeople !== []) {
            if (count($inputRows) !== count($googlePeople)) {
                throw new MarketingAccessException('Google contacts could not be normalized for review.', 400);
            }
            foreach ($inputRows as $index => &$inputRow) {
                $inputRow['externalId'] = (string) $googlePeople[$index]['resourceName'];
                $inputRow['deleted'] = (bool) ($googlePeople[$index]['metadata']['deleted'] ?? false);
                $inputRow['raw'] = $googlePeople[$index];
            }
            unset($inputRow);
        }
        if (($inputRows === [] && $mode !== 'snapshot') || count($inputRows) > 10_000) {
            throw new MarketingAccessException('Import between 1 and 10,000 contacts per file.');
        }
        $account = $this->database->table('mkt_accounts')->where('id', $accountId)->where('owner', $this->actorId)->first();
        if (! $account) {
            throw new MarketingAccessException('Select one of your source accounts.', 403);
        }

        $fingerprint = hash('sha256', $csv);
        $existing = $this->database->table('mkt_imports')->where('account_id', $accountId)->where('fingerprint', $fingerprint)
            ->where('mode', $mode)->where('status', '!=', 'Rolled Back')->orderByDesc('created')->first(['id']);
        if ($existing) {
            return $this->importDetails((string) $existing->id);
        }

        $canonicalContacts = array_map(static fn (array $contact): array => [
            'id' => $contact['id'], 'name' => $contact['name'], 'phones' => $contact['phones'],
            'emails' => $contact['emails'],
        ], $this->contacts());
        $sourceRows = $this->database->table('mkt_source_contacts')->where('account_id', $accountId)->get()->map(static fn (object $row): array => (array) $row)->all();
        $sourcesByExternalId = [];
        foreach ($sourceRows as $source) {
            $sourcesByExternalId[(string) $source['external_id']] = $source;
        }

        $seen = [];
        $plan = [];
        $summary = ['new' => 0, 'updated' => 0, 'unchanged' => 0, 'review' => 0, 'deleted' => 0, 'missing' => 0, 'invalidPhones' => 0, 'duplicates' => 0];
        foreach ($inputRows as $input) {
            $externalId = $this->sourceExternalId($input);
            if (isset($seen[$externalId])) {
                $summary['duplicates']++;

                continue;
            }
            $seen[$externalId] = true;
            $checksum = hash('sha256', $this->json($input));
            $source = $sourcesByExternalId[$externalId] ?? null;
            $action = 'new';
            $contactId = '';
            $candidates = [];
            $reason = '';

            if ($source) {
                $contactId = (string) $source['contact_id'];
                $action = ! empty($input['deleted']) ? 'deleted' : ((hash_equals((string) $source['checksum'], $checksum) && (int) $source['active'] === 1) ? 'unchanged' : 'updated');
            } elseif (! empty($input['deleted'])) {
                continue;
            } else {
                $match = $this->findContactMatch($input, $canonicalContacts);
                if ($match['kind'] === 'match') {
                    $action = 'updated';
                    $contactId = $match['target'];
                } else {
                    $contactId = $this->id();
                    if ($match['kind'] === 'review') {
                        $action = 'review';
                        $candidates = $match['candidates'];
                        $reason = $match['reason'];
                    }
                    $canonicalContacts[] = [
                        'id' => $contactId, 'name' => $input['name'],
                        'phones' => array_values(array_filter(array_map(static fn (array $phone): ?string => $phone['value'] === null ? null : $phone['value'], $input['phones']))),
                        'emails' => array_values(array_filter($input['emails'], fn (string $email): bool => $this->validEmail($email))),
                    ];
                }
            }

            $summary[$action]++;
            $summary['invalidPhones'] += count(array_filter($input['phones'], static fn (array $phone): bool => $phone['value'] === null));
            $sourceId = $source['id'] ?? hash('sha256', $accountId.'|'.$externalId);
            $plan[] = [
                'input' => $input + ['externalId' => $externalId], 'sourceId' => $sourceId,
                'contactId' => $contactId, 'action' => $action, 'candidates' => $candidates, 'reason' => $reason, 'checksum' => $checksum,
            ];
        }

        $missing = $mode === 'snapshot'
            ? array_values(array_map(static fn (array $source): string => (string) $source['id'], array_filter($sourceRows, static fn (array $source): bool => (int) $source['active'] === 1 && ! isset($seen[$source['external_id']]))))
            : [];
        $summary['missing'] = count($missing);
        $id = $this->id();
        $timestamp = $this->timestamp();
        $payload = $this->encodeImportPayload(['plan' => $plan, 'missing' => $missing]);
        $revision = $this->revision();
        $this->write(function () use ($id, $accountId, $fingerprint, $mode, $payload, $summary, $revision, $timestamp): void {
            $this->database->table('mkt_imports')->insert([
                'id' => $id, 'account_id' => $accountId, 'fingerprint' => $fingerprint, 'mode' => $mode,
                'status' => 'Preview', 'payload' => $payload, 'summary' => $this->json($summary), 'cursor' => 0,
                'base_revision' => $revision, 'created' => $timestamp, 'actor' => $this->actorId,
            ]);
            $this->audit('import.previewed', $id, ['accountId' => $accountId, 'mode' => $mode, 'summary' => $summary]);
        });

        return [
            'id' => $id, 'status' => 'Preview', 'mode' => $mode, 'summary' => $summary, 'cursor' => 0,
            'total' => count($plan) + count($missing), 'preview' => $this->importPreviewRows($plan), 'truncated' => count($plan) > 200,
        ];
    }

    /** @return array<string, mixed> */
    private function applyImport(string $id, bool $confirmMissing): array
    {
        $this->requireOwner();

        return $this->write(function () use ($id, $confirmMissing): array {
            $import = $this->database->table('mkt_imports')->where('id', $id)->lockForUpdate()->first();
            if (! $import) {
                throw new MarketingAccessException('Import not found.', 404);
            }
            if ($import->status === 'Applied') {
                return ['done' => true, 'id' => $id];
            }
            if (! in_array($import->status, ['Preview', 'Applying'], true)) {
                throw new MarketingAccessException('This import cannot be applied.');
            }

            $payload = $this->decodeImportPayload((string) $import->payload);
            if ($payload['missing'] !== [] && ! $confirmMissing) {
                throw new MarketingAccessException('Confirm removal of the missing source associations before applying this snapshot.');
            }
            if ($this->revision() !== (int) $import->base_revision) {
                throw new MarketingAccessException('Contacts changed after this preview. Finish or roll back the current import and create a fresh preview.', 409);
            }

            $plan = $payload['plan'];
            $batch = array_slice($plan, (int) $import->cursor, 8);
            $timestamp = $this->timestamp();
            foreach ($batch as $item) {
                $input = $item['input'];
                $source = $this->database->table('mkt_source_contacts')->where('id', $item['sourceId'])->first();
                if ($source && (string) $source->contact_id !== (string) $item['contactId']) {
                    throw new MarketingAccessException('A source identity changed after preview; review it again.', 409);
                }

                if (! empty($input['deleted'])) {
                    if ($source) {
                        $this->recordImportChange($id, $item['sourceId'], $this->sourceBefore($source), $item['checksum'], $timestamp);
                        $this->database->table('mkt_source_contacts')->where('id', $source->id)->update([
                            'active' => 0, 'deleted_at' => $timestamp, 'last_synced' => $timestamp, 'checksum' => $item['checksum'],
                        ]);
                    }

                    continue;
                }

                $contact = $this->database->table('mkt_contacts')->where('id', $item['contactId'])->first();
                if (! $contact) {
                    $this->database->table('mkt_contacts')->insert([
                        'id' => $item['contactId'], 'name' => $input['name'], 'name_key' => $this->nameKey($input['name']),
                        'organization' => $input['organization'], 'notes' => $input['notes'],
                        'classification' => $item['action'] === 'review' ? 'Needs Review' : 'Unassigned', 'status' => 'Active',
                        'first_imported' => $timestamp, 'last_synced' => $timestamp, 'last_seen' => $timestamp, 'updated' => $timestamp,
                    ]);
                } else {
                    $previous = $source ? json_decode((string) $source->raw, true) : null;
                    $previous = is_array($previous) ? $previous : [];
                    $this->database->table('mkt_contacts')->where('id', $contact->id)->update([
                        'name' => isset($previous['name']) && $contact->name === $previous['name'] ? $input['name'] : $contact->name,
                        'name_key' => isset($previous['name']) && $contact->name === $previous['name'] ? $this->nameKey($input['name']) : $contact->name_key,
                        'organization' => isset($previous['organization']) && $contact->organization === $previous['organization'] ? $input['organization'] : $contact->organization,
                        'notes' => isset($previous['notes']) && $contact->notes === $previous['notes'] ? $input['notes'] : $contact->notes,
                        'status' => $contact->status === 'Needs Review' ? 'Active' : $contact->status,
                        'last_synced' => $timestamp, 'last_seen' => $timestamp, 'updated' => $timestamp,
                    ]);
                }

                if ($item['action'] !== 'unchanged') {
                    $before = [
                        'source' => $source ? (array) $source : null,
                        'phones' => $source ? $this->database->table('mkt_phones')->where('source_id', $source->id)->get()->map(static fn (object $row): array => (array) $row)->all() : [],
                        'emails' => $source ? $this->database->table('mkt_emails')->where('source_id', $source->id)->get()->map(static fn (object $row): array => (array) $row)->all() : [],
                        'contact' => $contact ? (array) $contact : null,
                    ];
                    $this->recordImportChange($id, $item['sourceId'], $before, $item['checksum'], $timestamp);
                }

                $sourceRaw = $this->json([
                    'source' => $input['raw'], 'name' => $input['name'], 'organization' => $input['organization'],
                    'notes' => $input['notes'], 'labels' => $input['labels'],
                ]);
                $this->database->table('mkt_source_contacts')->upsert([
                    'id' => $item['sourceId'], 'account_id' => $import->account_id, 'external_id' => $input['externalId'],
                    'contact_id' => $item['contactId'], 'raw' => $sourceRaw, 'checksum' => $item['checksum'], 'active' => 1,
                    'first_imported' => $source->first_imported ?? $timestamp, 'last_synced' => $timestamp, 'last_seen' => $timestamp, 'deleted_at' => null,
                ], ['id'], ['raw', 'checksum', 'active', 'contact_id', 'last_synced', 'last_seen', 'deleted_at']);

                if ($item['action'] !== 'unchanged') {
                    $this->database->table('mkt_phones')->where('source_id', $item['sourceId'])->delete();
                    $this->database->table('mkt_emails')->where('source_id', $item['sourceId'])->delete();
                    $phones = [];
                    foreach ($input['phones'] as $phone) {
                        $key = $phone['value'] ?? $phone['raw'];
                        $phones[$key] = [
                            'source_id' => $item['sourceId'], 'value' => $key, 'raw' => $phone['raw'], 'valid' => (int) ($phone['value'] !== null),
                        ];
                    }
                    if ($phones !== []) {
                        $this->database->table('mkt_phones')->insertOrIgnore(array_values($phones));
                    }
                    $emails = [];
                    foreach (array_unique($input['emails']) as $email) {
                        $emails[] = ['source_id' => $item['sourceId'], 'value' => $email];
                    }
                    if ($emails !== []) {
                        $this->database->table('mkt_emails')->insertOrIgnore($emails);
                    }
                    if ($item['action'] === 'review') {
                        $this->database->table('mkt_conflicts')->insert([
                            'id' => $this->id(), 'contact_id' => $item['contactId'], 'candidates' => $this->json($item['candidates']),
                            'reason' => $item['reason'], 'status' => 'Open', 'created' => $timestamp, 'actor' => $this->actorId,
                        ]);
                    }
                }
            }

            $missingCount = max(0, (int) $import->cursor - count($plan));
            $missingBatch = array_slice($payload['missing'], $missingCount, max(0, 8 - count($batch)));
            foreach ($missingBatch as $sourceId) {
                $source = $this->database->table('mkt_source_contacts')->where('id', $sourceId)->where('active', 1)->first();
                if (! $source) {
                    continue;
                }
                $before = $this->sourceBefore($source);
                $afterHash = hash('sha256', (string) $source->checksum.'|missing|'.$id);
                $this->recordImportChange($id, $sourceId, $before, $afterHash, $timestamp);
                $this->database->table('mkt_source_contacts')->where('id', $sourceId)->update([
                    'active' => 0, 'deleted_at' => $timestamp, 'checksum' => $afterHash,
                ]);
            }

            $cursor = (int) $import->cursor + count($batch) + count($missingBatch);
            $total = count($plan) + count($payload['missing']);
            $done = $cursor >= $total;
            $this->database->table('mkt_imports')->where('id', $id)->update([
                'cursor' => $cursor, 'status' => $done ? 'Applied' : 'Applying', 'applied_at' => $done ? $timestamp : null,
                'base_revision' => (int) $import->base_revision + 1,
            ]);
            $this->bump();
            if ($done) {
                $this->database->table('mkt_accounts')->where('id', $import->account_id)->update([
                    'last_sync' => $timestamp, 'updated' => $timestamp, 'status' => 'Active', 'last_error' => '',
                ]);
                $this->audit('import.applied', $id, ['summary' => json_decode((string) $import->summary, true), 'sourceAssociationsOnly' => true]);
            }

            return ['id' => $id, 'cursor' => $cursor, 'total' => $total, 'done' => $done];
        });
    }

    /** @return array<string, mixed> */
    private function rollbackImport(string $id, bool $confirmed): array
    {
        $this->requireOwner();
        if (! $confirmed) {
            throw new MarketingAccessException('Confirm rollback first.');
        }

        return $this->write(function () use ($id): array {
            $import = $this->database->table('mkt_imports')->where('id', $id)->lockForUpdate()->first();
            if (! $import) {
                throw new MarketingAccessException('Import not found.', 404);
            }
            if ($import->status === 'Rolled Back') {
                return ['done' => true];
            }
            if (! in_array($import->status, ['Applied', 'Applying', 'Rolling Back'], true)) {
                throw new MarketingAccessException('Only applied imports can be rolled back.');
            }
            $summary = json_decode((string) $import->summary, true, flags: JSON_THROW_ON_ERROR);
            $cursor = (int) ($summary['rollbackCursor'] ?? 0);
            $changes = $this->database->table('mkt_import_changes')->where('import_id', $id)->orderBy('created')->orderBy('id')->get();
            if ($cursor === 0) {
                $sources = $this->database->table('mkt_source_contacts')->get(['id', 'checksum'])->mapWithKeys(static fn (object $row): array => [$row->id => $row->checksum]);
                foreach ($changes as $change) {
                    if ($sources->has($change->source_id) && ! hash_equals((string) $change->after_hash, (string) $sources->get($change->source_id))) {
                        throw new MarketingAccessException('A source changed after this import. Rollback needs reconciliation before overwriting newer data.', 409);
                    }
                }
            }

            $batch = $changes->slice($cursor, 2);
            $timestamp = $this->timestamp();
            foreach ($batch as $change) {
                $before = json_decode((string) $change->before, true, flags: JSON_THROW_ON_ERROR);
                $source = $this->database->table('mkt_source_contacts')->where('id', $change->source_id)->first();
                if (isset($before['contact']) && $source) {
                    $original = $before['contact'];
                    $currentRaw = json_decode((string) $source->raw, true);
                    $currentRaw = is_array($currentRaw) ? $currentRaw : [];
                    $this->database->table('mkt_contacts')->where('id', $original['id'])->update([
                        'name' => ($this->database->table('mkt_contacts')->where('id', $original['id'])->value('name') === ($currentRaw['name'] ?? null)) ? $original['name'] : $this->database->table('mkt_contacts')->where('id', $original['id'])->value('name'),
                        'name_key' => ($this->database->table('mkt_contacts')->where('id', $original['id'])->value('name') === ($currentRaw['name'] ?? null)) ? $original['name_key'] : $this->database->table('mkt_contacts')->where('id', $original['id'])->value('name_key'),
                        'organization' => ($this->database->table('mkt_contacts')->where('id', $original['id'])->value('organization') === ($currentRaw['organization'] ?? null)) ? $original['organization'] : $this->database->table('mkt_contacts')->where('id', $original['id'])->value('organization'),
                        'notes' => ($this->database->table('mkt_contacts')->where('id', $original['id'])->value('notes') === ($currentRaw['notes'] ?? null)) ? $original['notes'] : $this->database->table('mkt_contacts')->where('id', $original['id'])->value('notes'),
                        'updated' => $timestamp,
                    ]);
                }
                if (empty($before['source'])) {
                    if ($source) {
                        $this->database->table('mkt_source_contacts')->where('id', $source->id)->update(['active' => 0, 'deleted_at' => $timestamp]);
                    }

                    continue;
                }

                $originalSource = $before['source'];
                $this->database->table('mkt_source_contacts')->where('id', $change->source_id)->update([
                    'contact_id' => $originalSource['contact_id'], 'raw' => $originalSource['raw'], 'checksum' => $originalSource['checksum'],
                    'active' => $originalSource['active'], 'first_imported' => $originalSource['first_imported'],
                    'last_synced' => $originalSource['last_synced'], 'last_seen' => $originalSource['last_seen'], 'deleted_at' => $originalSource['deleted_at'],
                ]);
                $this->database->table('mkt_phones')->where('source_id', $change->source_id)->delete();
                $this->database->table('mkt_emails')->where('source_id', $change->source_id)->delete();
                if (($before['phones'] ?? []) !== []) {
                    $this->database->table('mkt_phones')->insert($before['phones']);
                }
                if (($before['emails'] ?? []) !== []) {
                    $this->database->table('mkt_emails')->insert($before['emails']);
                }
            }

            $newCursor = $cursor + count($batch);
            $done = $newCursor >= $changes->count();
            $summary['rollbackCursor'] = $newCursor;
            $this->database->table('mkt_imports')->where('id', $id)->update([
                'status' => $done ? 'Rolled Back' : 'Rolling Back', 'summary' => $this->json($summary),
            ]);
            $this->bump();
            if ($done) {
                $this->audit('import.rolled_back', $id, ['preservedClassifications' => true, 'preservedConsents' => true]);
                $this->database->table('mkt_contacts')->whereNull('merged_into')->whereNotExists(function ($query): void {
                    $query->select('s.id')->from('mkt_source_contacts as s')->whereColumn('s.contact_id', 'mkt_contacts.id')->where('s.active', 1);
                })->update(['status' => 'Needs Review', 'updated' => $timestamp]);
            }

            return ['done' => $done, 'cursor' => min($newCursor, $changes->count()), 'total' => $changes->count()];
        });
    }

    /** @return array<string, mixed> */
    public function read(string $view, string $id = '', string $company = ''): array
    {
        return match ($view) {
            'overview' => $this->overview(),
            'contacts' => ['contacts' => $this->contacts()],
            'accounts' => $this->accountsView(),
            'imports' => ['imports' => $this->imports()],
            'import' => $this->importDetails($id),
            'classification' => [
                'contacts' => $this->contacts(),
                'conflicts' => $this->conflicts(),
                'merges' => $this->database->table('mkt_merges')
                    ->orderByDesc('created')->limit(100)->get(['id', 'from_id', 'to_id', 'status', 'created'])->all(),
            ],
            'campaigns' => $this->campaignView(),
            'preview' => $this->campaignPreview($id),
            'history' => $this->history($id),
            'templates' => $this->templateView(),
            'reports' => $this->reports(),
            'inbox' => $this->inbox($company),
            'settings' => $this->settings(),
            'backup' => $this->export(),
            'media' => $this->media($id),
            default => throw new MarketingAccessException('Unknown Marketing view.', 404),
        };
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $ownerExists = $this->database->table('mkt_state')->where('key', 'owner')->exists();
        if (! $ownerExists) {
            return [
                'initialized' => false,
                'companies' => self::COMPANIES,
                'canManage' => true,
                'transport' => 'disabled',
                'googleConfigured' => $this->googleConfigured(),
                'callback' => $this->googleCallback(),
            ];
        }

        $companies = $this->allowedCompanies();
        if ($companies === []) {
            throw new MarketingAccessException('Marketing access has not been granted.', 403);
        }

        $contacts = $this->contacts();
        $accounts = $this->owner() ? $this->accounts() : [];
        $campaigns = $this->campaigns();

        return [
            'initialized' => true,
            'companies' => array_values(array_filter(self::COMPANIES, static fn (array $item): bool => in_array($item['id'], $companies, true))),
            'canManage' => $this->owner(),
            'transport' => 'disabled',
            'counts' => [
                'contacts' => count($contacts),
                'unassigned' => count(array_filter($contacts, static fn (array $contact): bool => $contact['classification'] === 'Unassigned')),
                'review' => count(array_filter($contacts, static fn (array $contact): bool => $contact['classification'] === 'Needs Review' || $contact['status'] === 'Needs Review')),
                'accounts' => count($accounts),
                'campaigns' => count($campaigns),
                'activeCampaigns' => count(array_filter($campaigns, static fn (object $campaign): bool => in_array($campaign->state, ['Queued', 'Scheduled', 'Sending'], true))),
            ],
            'googleConfigured' => $this->googleConfigured(),
            'callback' => $this->googleCallback(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function contacts(): array
    {
        $contacts = $this->database->table('mkt_contacts')
            ->whereNull('merged_into')->orderByDesc('first_imported')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $sources = $this->database->table('mkt_source_contacts as s')
            ->join('mkt_accounts as a', 'a.id', '=', 's.account_id')
            ->get(['s.id', 's.contact_id', 's.account_id', 's.active', 's.last_seen', 's.last_synced', 'a.label'])
            ->map(static fn (object $row): array => (array) $row)->all();
        $phones = $this->database->table('mkt_phones as p')
            ->join('mkt_source_contacts as s', 's.id', '=', 'p.source_id')->where('s.active', 1)
            ->get(['s.contact_id', 'p.value', 'p.raw', 'p.valid'])->map(static fn (object $row): array => (array) $row)->all();
        $emails = $this->database->table('mkt_emails as e')
            ->join('mkt_source_contacts as s', 's.id', '=', 'e.source_id')->where('s.active', 1)
            ->get(['s.contact_id', 'e.value'])->map(static fn (object $row): array => (array) $row)->all();

        $memberships = $this->groupByContact($this->database->table('mkt_memberships')->get()->map(static fn (object $row): array => (array) $row)->all());
        $consents = $this->groupByContact($this->database->table('mkt_consents')->get()->map(static fn (object $row): array => (array) $row)->all());
        $exclusions = $this->groupByContact($this->database->table('mkt_exclusions')->where('active', 1)->get()->map(static fn (object $row): array => (array) $row)->all());
        $sourceMap = $this->groupByContact($sources);
        $phoneMap = $this->groupByContact($phones);
        $emailMap = $this->groupByContact($emails);
        $companies = $this->allowedCompanies();
        $owner = $this->owner();
        $result = [];

        foreach ($contacts as $contact) {
            $contactId = (string) $contact['id'];
            $contactPhones = $phoneMap[$contactId] ?? [];
            $contact['phones'] = array_values(array_unique(array_map(
                static fn (array $phone): string => (string) $phone['value'],
                array_filter($contactPhones, static fn (array $phone): bool => (bool) $phone['valid']),
            )));
            $contact['invalidPhones'] = array_values(array_map(
                static fn (array $phone): string => (string) $phone['raw'],
                array_filter($contactPhones, static fn (array $phone): bool => ! (bool) $phone['valid']),
            ));
            $contact['emails'] = array_values(array_unique(array_map(static fn (array $email): string => (string) $email['value'], $emailMap[$contactId] ?? [])));
            $contact['sources'] = $sourceMap[$contactId] ?? [];
            $contact['companies'] = array_values(array_map(static fn (array $membership): string => (string) $membership['company'], $memberships[$contactId] ?? []));
            $contact['consents'] = array_values(array_filter($consents[$contactId] ?? [], static fn (array $consent): bool => $owner || in_array($consent['company'], $companies, true)));
            $contact['exclusions'] = array_values(array_filter($exclusions[$contactId] ?? [], static fn (array $exclusion): bool => $owner || in_array($exclusion['company'], $companies, true)));

            if ($owner || array_intersect($contact['companies'], $companies) !== []) {
                $result[] = $contact;
            }
        }

        return $result;
    }

    /** @return list<object> */
    public function accounts(): array
    {
        if (! $this->owner()) {
            return [];
        }

        return $this->database->table('mkt_accounts')->orderByDesc('created')->get([
            'id', 'label', 'kind', 'owner', 'email', 'status', 'last_sync', 'last_error',
            'daily_enabled', 'next_sync', 'created', 'updated',
        ])->all();
    }

    /** @return list<object> */
    public function imports(): array
    {
        $this->requireOwner();

        return $this->database->table('mkt_imports as i')
            ->join('mkt_accounts as a', 'a.id', '=', 'i.account_id')
            ->orderByDesc('i.created')->limit(100)
            ->get(['i.id', 'i.account_id', 'i.mode', 'i.status', 'i.summary', 'i.cursor', 'i.created', 'i.applied_at', 'a.label'])
            ->all();
    }

    /** @return list<object> */
    public function campaigns(): array
    {
        $companies = $this->allowedCompanies();
        if ($companies === []) {
            return [];
        }

        return $this->database->table('mkt_campaigns')->orderByDesc('created')->limit(200)->get()
            ->filter(static fn (object $campaign): bool => in_array($campaign->company, $companies, true))->values()->all();
    }

    /** @return list<object> */
    public function templates(): array
    {
        $companies = $this->allowedCompanies();
        if ($companies === []) {
            return [];
        }

        return $this->database->table('mkt_templates')->orderByDesc('created')->get()
            ->filter(static fn (object $template): bool => in_array($template->company, $companies, true))->values()->all();
    }

    /** @return array<string, mixed> */
    private function accountsView(): array
    {
        return [
            'accounts' => $this->accounts(),
            'jobs' => $this->owner()
                ? $this->database->table('mkt_jobs as j')->join('mkt_accounts as a', 'a.id', '=', 'j.entity')
                    ->where('j.kind', 'google-sync')->orderByDesc('j.created')->limit(100)
                    ->get(['j.id', 'j.entity', 'j.status', 'j.cursor', 'j.attempts', 'j.next_run', 'j.last_error', 'j.updated', 'a.label'])->all()
                : [],
            'configured' => $this->googleConfigured(),
            'callback' => $this->googleCallback(),
            'runner' => [
                'active' => (bool) config('services.google_contacts.schedule_id'),
                'configured' => (bool) config('services.google_contacts.schedule_id'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function campaignView(): array
    {
        return ['campaigns' => $this->campaigns(), 'templates' => $this->templates(), 'media' => $this->listMedia(), 'meta' => $this->providerUnavailable()];
    }

    /** @return array<string, mixed> */
    private function templateView(): array
    {
        return ['templates' => $this->templates(), 'media' => $this->listMedia(), 'meta' => $this->providerUnavailable()];
    }

    /** @return list<object> */
    private function listMedia(): array
    {
        $this->requireOwner();

        return $this->database->table('mkt_media')->orderByDesc('created')->limit(100)
            ->get(['id', 'name', 'mime', 'hash', 'created'])->all();
    }

    /** @return list<object> */
    private function conflicts(): array
    {
        $this->requireOwner();

        return $this->database->table('mkt_conflicts as f')->join('mkt_contacts as c', 'c.id', '=', 'f.contact_id')
            ->orderByDesc('f.created')->get(['f.*', 'c.name'])->all();
    }

    /** @return array<string, mixed> */
    private function importDetails(string $id): array
    {
        $this->requireOwner();
        $import = $this->database->table('mkt_imports')->where('id', $id)->first();
        if (! $import) {
            throw new MarketingAccessException('Import not found.', 404);
        }

        $payload = $this->decodeImportPayload((string) $import->payload);
        $summary = json_decode((string) $import->summary, true, flags: JSON_THROW_ON_ERROR);
        $plan = $payload['plan'] ?? [];
        $missing = $payload['missing'] ?? [];

        return [
            'id' => $import->id,
            'status' => $import->status,
            'mode' => $import->mode,
            'summary' => $summary,
            'cursor' => (int) $import->cursor,
            'total' => count($plan) + count($missing),
            'preview' => array_map(static fn (array $row): array => [
                'name' => $row['input']['name'] ?? '',
                'phones' => $row['input']['phones'] ?? [],
                'action' => $row['action'] ?? '',
                'candidates' => $row['candidates'] ?? [],
                'reason' => $row['reason'] ?? '',
            ], array_slice($plan, 0, 200)),
            'truncated' => count($plan) > 200,
        ];
    }

    /** @return array<string, mixed> */
    private function history(string $id): array
    {
        $this->requireOwner();
        $contact = collect($this->contacts())->firstWhere('id', $id);
        if (! $contact) {
            throw new MarketingAccessException('Contact not found.', 404);
        }

        return [
            'contact' => $contact,
            'sources' => $this->database->table('mkt_source_contacts as s')
                ->join('mkt_accounts as a', 'a.id', '=', 's.account_id')->where('s.contact_id', $id)
                ->orderByDesc('s.last_seen')->get(['s.id', 's.external_id', 's.raw', 's.active', 's.first_imported', 's.last_synced', 's.last_seen', 's.deleted_at', 'a.label'])->all(),
            'audit' => $this->database->table('mkt_audit')->where('entity', $id)->orderByDesc('created')->limit(100)->get()->all(),
            'campaigns' => $this->database->table('mkt_recipients as r')
                ->join('mkt_campaigns as c', 'c.id', '=', 'r.campaign_id')->where('r.contact_id', $id)
                ->orderByDesc('r.updated')->limit(100)->get(['r.*', 'c.name', 'c.company'])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function reports(): array
    {
        $companies = $this->allowedCompanies();

        return [
            'campaigns' => $this->campaigns(),
            'recipients' => $this->database->table('mkt_recipients as r')->join('mkt_campaigns as c', 'c.id', '=', 'r.campaign_id')
                ->orderByDesc('r.updated')->limit(1000)->get(['r.*', 'c.company', 'c.name as campaign_name'])
                ->filter(static fn (object $row): bool => in_array($row->company, $companies, true))->values()->all(),
            'suppressions' => $this->database->table('mkt_suppressions')->orderByDesc('created')->limit(1000)->get()
                ->filter(static fn (object $row): bool => in_array($row->company, $companies, true))->values()->all(),
            'audit' => $this->owner() ? $this->database->table('mkt_audit')->orderByDesc('created')->limit(100)->get()->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    private function inbox(string $company): array
    {
        $companies = $this->allowedCompanies();
        if ($companies === [] || ($company !== '' && ! in_array($company, $companies, true))) {
            throw new MarketingAccessException('You do not have permission for this company.', 403);
        }

        $selected = $company === '' ? $companies : [$company];
        $events = $this->database->table('mkt_webhook_events')->whereIn('kind', ['reply', 'stop'])
            ->whereIn('company', $selected)->orderByDesc('created')->orderByDesc('id')->limit(100)->get();
        $suppressed = $this->database->table('mkt_suppressions')->whereIn('company', $selected)->get()
            ->mapWithKeys(static fn (object $row): array => [$row->company.'|'.$row->phone => true])->all();

        return [
            'events' => $events->map(static function (object $event) use ($suppressed): array {
                $payload = json_decode((string) $event->payload, true);
                $payload = is_array($payload) ? $payload : [];
                $phone = (string) ($payload['phone'] ?? '');

                return [
                    'id' => $event->id,
                    'company' => $event->company,
                    'kind' => $event->kind,
                    'created' => $event->created,
                    'phone' => $phone,
                    'text' => (string) ($payload['text'] ?? ''),
                    'messageType' => (string) ($payload['messageType'] ?? 'text'),
                    'suppressed' => isset($suppressed[$event->company.'|'.$phone]),
                ];
            })->all(),
            'limit' => 100,
            'replySendingEnabled' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $this->requireOwner();
        $eligibleRecipients = 0;
        foreach (self::COMPANIES as $item) {
            $eligibleRecipients += count($this->audience($item['id'])['recipients']);
        }

        return [
            'owner' => $this->actorId,
            'roles' => $this->database->table('mkt_roles')->get()->all(),
            'companies' => self::COMPANIES,
            'productionEnabled' => false,
            'googleConfigured' => $this->googleConfigured(),
            'callback' => $this->googleCallback(),
            'dailyRunnerActive' => (bool) config('services.google_contacts.schedule_id'),
            'syncRunner' => ['active' => (bool) config('services.google_contacts.schedule_id'), 'configured' => (bool) config('services.google_contacts.schedule_id')],
            'whatomateReportingConfigured' => (bool) (config('hub.whatsapp_reporting_url') && config('hub.whatsapp_reporting_token')),
            'dailySyncRequested' => (int) $this->database->table('mkt_accounts')->where('kind', 'google')->where('daily_enabled', 1)->count(),
            'meta' => $this->providerUnavailable(),
            'eligibleRecipients' => $eligibleRecipients,
            'approvedTemplates' => (int) $this->database->table('mkt_templates')->where('company', 'elite')->where('status', 'APPROVED')->whereNotNull('synced_at')->count(),
            'webhookEndpoint' => url('/api/marketing/webhook'),
            'webhookRelayConfigured' => false,
            'backup' => 'Download a Marketing backup before applying imports. Source changes also have a transaction journal.',
        ];
    }

    private function googleConfigured(): bool
    {
        $settings = config('services.google_contacts', []);

        return is_array($settings)
            && is_string($settings['client_id'] ?? null) && $settings['client_id'] !== ''
            && is_string($settings['client_secret'] ?? null) && $settings['client_secret'] !== ''
            && is_string($settings['redirect_uri'] ?? null) && $settings['redirect_uri'] !== ''
            && is_string($settings['encryption_key'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/iD', $settings['encryption_key']) === 1;
    }

    private function googleCallback(): ?string
    {
        $settings = config('services.google_contacts', []);

        return $this->googleConfigured() && is_array($settings) ? $settings['redirect_uri'] : null;
    }

    /** @return array<string, mixed> */
    private function media(string $id): array
    {
        $this->requireOwner();
        $media = $this->database->table('mkt_media')->where('id', $id)->first(['mime', 'data']);
        if (! $media) {
            throw new MarketingAccessException('Image not found.', 404);
        }

        return ['mime' => $media->mime, 'data' => $media->data];
    }

    /** @return array<string, mixed> */
    private function export(): array
    {
        $this->requireOwner();
        $tables = [];
        foreach ($this->database->getSchemaBuilder()->getTableListing() as $table) {
            if (str_starts_with($table, 'mkt_')) {
                $tables[$table] = $this->database->table($table)->get()->all();
            }
        }

        $this->audit('marketing.exported', 'all', ['tables' => count($tables)]);

        return [
            'format' => 'multi-company-marketing',
            'version' => 1,
            'exportedAt' => Carbon::now()->utc()->toISOString(),
            'tables' => $tables,
        ];
    }

    /** @return array<string, mixed> */
    private function audience(string $company): array
    {
        return $this->buildAudience($company);
    }

    /** @return array<string, mixed> */
    public function campaignPreview(string $id): array
    {
        $campaign = $this->database->table('mkt_campaigns')->where('id', $id)->first();
        if (! $campaign) {
            throw new MarketingAccessException('Campaign not found.', 404);
        }
        $this->requireCompanyWrite((string) $campaign->company);
        $audience = $this->buildAudience((string) $campaign->company, (string) $campaign->relationship);
        $canonical = [
            'campaign' => $campaign->id,
            'company' => $campaign->company,
            'template' => $campaign->template_id,
            'media' => $campaign->media_id,
            'body' => $campaign->body,
            'recipients' => $audience['recipients'],
            'rate' => $campaign->rate,
            'maxSpend' => $campaign->max_spend,
        ];
        $json = json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $estimatedCost = $campaign->rate === '' ? null : (float) $campaign->rate * count($audience['recipients']);

        return [
            'campaign' => $campaign,
            'audience' => $audience,
            'hash' => hash('sha256', $json),
            'estimatedCost' => $estimatedCost,
            'currency' => 'INR',
            'rateSource' => 'User-entered assumption; verify current Meta pricing',
            'productionEnabled' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function buildAudience(string $company, string $relationship = ''): array
    {
        $this->requireCompanyWrite($company);
        $contacts = $this->contacts();
        $suppressed = $this->database->table('mkt_suppressions')->where('company', $company)->pluck('phone')->all();
        $suppressed = array_fill_keys(array_map('strval', $suppressed), true);
        $recipients = [];
        $excluded = [];
        $seenPhones = [];
        foreach ($contacts as $contact) {
            $reason = '';
            if ($contact['status'] !== 'Active') {
                $reason = 'inactive';
            } elseif ($contact['classification'] === 'Needs Review') {
                $reason = 'identity_review';
            } elseif (! in_array($company, $contact['companies'], true)) {
                $reason = 'other_company';
            } elseif ($relationship !== '' && $contact['relationship'] !== $relationship) {
                $reason = 'other_relationship';
            } elseif (collect($contact['exclusions'])->contains(static fn (array $item): bool => $item['company'] === $company)) {
                $reason = 'company_exclusion';
            }

            if ($reason !== '') {
                $excluded[] = ['contactId' => $contact['id'], 'reason' => $reason];

                continue;
            }

            foreach ($contact['phones'] as $phone) {
                if (isset($suppressed[$phone])) {
                    $reason = 'opted_out';

                    continue;
                }

                $consent = collect($contact['consents'])->first(static fn (array $item): bool => $item['company'] === $company && $item['phone'] === $phone);
                if (! $consent || $consent['status'] !== 'granted' || trim((string) $consent['evidence']) === '' || empty($consent['opted_at'])) {
                    $reason = ($consent['status'] ?? null) === 'denied' ? 'opted_out' : 'missing_consent';

                    continue;
                }

                if (isset($seenPhones[$phone])) {
                    $reason = 'duplicate_phone';

                    continue;
                }

                $seenPhones[$phone] = true;
                $recipients[] = ['contactId' => $contact['id'], 'name' => $contact['name'], 'phone' => $phone];
                $reason = '';
                break;
            }

            if ($reason !== '' || $contact['phones'] === []) {
                $excluded[] = ['contactId' => $contact['id'], 'reason' => $reason ?: 'invalid_phone'];
            }
        }

        $reasons = [];
        foreach ($excluded as $item) {
            $reasons[$item['reason']] = ($reasons[$item['reason']] ?? 0) + 1;
        }

        return ['recipients' => $recipients, 'excluded' => $excluded, 'reasons' => $reasons];
    }

    /** @return array<string, mixed> */
    private function providerUnavailable(): array
    {
        return [
            'connected' => false,
            'state' => 'not_configured',
            'checkedAt' => Carbon::now()->utc()->toISOString(),
            'mode' => 'meta-test-only',
            'sendingEnabled' => false,
            'accountConnected' => false,
            'metrics' => ['contacts' => 0, 'suppressed' => 0, 'submitted' => 0, 'delivered' => 0, 'read' => 0, 'replies' => 0, 'failed' => 0],
            'message' => 'Meta reporting is not configured. No sending action was taken.',
        ];
    }

    /** @return array<string, mixed> */
    private function merge(string $fromId, string $toId): array
    {
        $this->requireOwner();
        if ($fromId === $toId) {
            throw new MarketingAccessException('Choose two different contacts.');
        }

        $mergeId = $this->id();
        $timestamp = $this->timestamp();
        $this->write(function () use ($fromId, $toId, $mergeId, $timestamp): void {
            $from = $this->database->table('mkt_contacts')->where('id', $fromId)->whereNull('merged_into')->first();
            $to = $this->database->table('mkt_contacts')->where('id', $toId)->whereNull('merged_into')->first();
            if (! $from || ! $to) {
                throw new MarketingAccessException('Both contacts must be canonical.', 404);
            }

            $sources = $this->database->table('mkt_source_contacts')->where('contact_id', $fromId)->get(['id'])->map(static fn (object $row): array => (array) $row)->all();
            $targetMemberships = $this->database->table('mkt_memberships')->where('contact_id', $toId)->get()->map(static fn (object $row): array => (array) $row)->all();
            $targetConsents = $this->database->table('mkt_consents')->where('contact_id', $toId)->get()->map(static fn (object $row): array => (array) $row)->all();
            $targetExclusions = $this->database->table('mkt_exclusions')->where('contact_id', $toId)->get()->map(static fn (object $row): array => (array) $row)->all();
            $snapshot = json_encode([
                'from' => (array) $from, 'to' => (array) $to, 'sources' => $sources,
                'targetMembers' => $targetMemberships, 'targetConsents' => $targetConsents,
                'targetExclusions' => $targetExclusions, 'stamp' => $timestamp,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $this->database->table('mkt_merges')->insert([
                'id' => $mergeId, 'from_id' => $fromId, 'to_id' => $toId, 'snapshot' => $snapshot,
                'status' => 'Merged', 'created' => $timestamp, 'actor' => $this->actorId,
            ]);
            $this->database->table('mkt_source_contacts')->where('contact_id', $fromId)->update(['contact_id' => $toId]);
            $this->database->table('mkt_contacts')->where('id', $fromId)->update(['merged_into' => $toId, 'status' => 'Archived', 'updated' => $timestamp]);
            $this->database->table('mkt_contacts')->where('id', $toId)->update(['updated' => $timestamp]);

            foreach ($this->database->table('mkt_memberships')->where('contact_id', $fromId)->get(['company']) as $membership) {
                $this->database->table('mkt_memberships')->insertOrIgnore(['contact_id' => $toId, 'company' => $membership->company]);
            }
            foreach ($this->database->table('mkt_consents')->where('contact_id', $fromId)->get() as $consent) {
                $row = (array) $consent;
                $row['contact_id'] = $toId;
                $this->database->table('mkt_consents')->insertOrIgnore($row);
            }
            foreach ($this->database->table('mkt_exclusions')->where('contact_id', $fromId)->get() as $exclusion) {
                $row = (array) $exclusion;
                $row['contact_id'] = $toId;
                $this->database->table('mkt_exclusions')->insertOrIgnore($row);
            }

            $this->audit('contacts.merged', $mergeId, ['fromId' => $fromId, 'toId' => $toId]);
            $this->bump();
        });

        return ['id' => $mergeId];
    }

    /** @return array<string, mixed> */
    private function undoMerge(string $id): array
    {
        $this->requireOwner();
        $timestamp = $this->timestamp();
        $this->write(function () use ($id, $timestamp): void {
            $merge = $this->database->table('mkt_merges')->where('id', $id)->where('status', 'Merged')->first();
            if (! $merge) {
                throw new MarketingAccessException('Merge not found.', 404);
            }
            $snapshot = json_decode((string) $merge->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $to = $this->database->table('mkt_contacts')->where('id', $merge->to_id)->first();
            if (! $to || (string) $to->updated !== (string) $snapshot['stamp']) {
                throw new MarketingAccessException('This identity has changed since merging. Review reconciliation before undoing.', 409);
            }

            foreach ($snapshot['sources'] as $source) {
                $this->database->table('mkt_source_contacts')->where('id', $source['id'])->where('contact_id', $merge->to_id)
                    ->update(['contact_id' => $merge->from_id]);
            }
            $this->database->table('mkt_contacts')->where('id', $merge->from_id)->update([
                'merged_into' => null, 'status' => $snapshot['from']['status'], 'updated' => $timestamp,
            ]);
            $this->database->table('mkt_contacts')->where('id', $merge->to_id)->update(['updated' => $timestamp]);
            foreach (['mkt_memberships', 'mkt_consents', 'mkt_exclusions'] as $table) {
                $this->database->table($table)->where('contact_id', $merge->to_id)->delete();
            }
            foreach ([
                'mkt_memberships' => 'targetMembers',
                'mkt_consents' => 'targetConsents',
                'mkt_exclusions' => 'targetExclusions',
            ] as $table => $key) {
                foreach ($snapshot[$key] as $row) {
                    $this->database->table($table)->insert($row);
                }
            }
            $this->database->table('mkt_merges')->where('id', $id)->update(['status' => 'Undone']);
            $this->audit('merge.undone', $id);
            $this->bump();
        });

        return ['undone' => true];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function saveCampaign(array $input): array
    {
        $company = (string) ($input['company'] ?? '');
        $this->requireCompanyWrite($company);
        $name = trim((string) ($input['name'] ?? ''));
        $body = (string) ($input['body'] ?? '');
        $relationship = (string) ($input['relationship'] ?? '');
        if ($name === '' || mb_strlen($body) > 4000) {
            throw new MarketingAccessException('Campaign name is required; keep message text within 4,000 characters.');
        }
        if ($relationship !== '' && ! in_array($relationship, ['Client', 'Supplier', 'Labor', 'Friend', 'Other'], true)) {
            throw new MarketingAccessException('Choose a valid relationship.');
        }

        $existingId = (string) ($input['id'] ?? '');
        $existing = $existingId === '' ? null : $this->database->table('mkt_campaigns')->where('id', $existingId)->first();
        if ($existing && $existing->company !== $company) {
            throw new MarketingAccessException('A saved campaign cannot change sending company.', 403);
        }
        if ($existing && ! in_array($existing->state, ['Draft', 'Failed', 'Cancelled'], true)) {
            throw new MarketingAccessException('Cancel the queued campaign before editing it.', 409);
        }

        $rate = $this->optionalNonnegativeNumber($input['rate'] ?? null);
        $maxSpend = $this->optionalNonnegativeNumber($input['maxSpend'] ?? null);
        $templateId = (string) ($input['templateId'] ?? '');
        if ($templateId !== '' && ! $this->database->table('mkt_templates')->where('id', $templateId)->where('company', $company)->exists()) {
            throw new MarketingAccessException('Choose a template for the sending company.');
        }
        $mediaId = (string) ($input['mediaId'] ?? '');
        if ($mediaId !== '' && ! $this->database->table('mkt_media')->where('id', $mediaId)->exists()) {
            throw new MarketingAccessException('Media not found.', 404);
        }

        $id = $existing?->id ?? $this->id();
        $timestamp = $this->timestamp();
        $this->write(function () use ($existing, $id, $company, $name, $relationship, $templateId, $mediaId, $body, $rate, $maxSpend, $timestamp): void {
            $values = [
                'company' => $company, 'name' => $name, 'relationship' => $relationship, 'template_id' => $templateId ?: null,
                'media_id' => $mediaId ?: null, 'body' => $body, 'state' => 'Draft', 'audience_hash' => '', 'approved_hash' => '',
                'approved_by' => null, 'approved_at' => null, 'test_passed_at' => null, 'rate' => $rate, 'max_spend' => $maxSpend,
                'updated' => $timestamp,
            ];
            if ($existing) {
                $this->database->table('mkt_campaigns')->where('id', $id)->update($values);
            } else {
                $this->database->table('mkt_campaigns')->insert($values + [
                    'id' => $id, 'created' => $timestamp, 'actor' => $this->actorId,
                ]);
            }
            $this->audit('campaign.saved', $id, ['company' => $company]);
            $this->bump();
        });

        return ['id' => $id];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function approveCampaign(array $input): array
    {
        $id = (string) ($input['id'] ?? '');
        $preview = $this->campaignPreview($id);
        $campaign = $preview['campaign'];
        $this->requireCompanyWrite((string) $campaign->company, true);
        if (! ($input['explicit'] ?? false) || ! hash_equals((string) $preview['hash'], (string) ($input['hash'] ?? ''))) {
            throw new MarketingAccessException('Approve the exact current audience and content preview.');
        }
        if ($preview['audience']['recipients'] === []) {
            throw new MarketingAccessException('There are no eligible recipients.');
        }
        if (! $campaign->test_passed_at) {
            throw new MarketingAccessException('A verified internal test message is required before campaign approval.');
        }
        if (! $campaign->template_id) {
            throw new MarketingAccessException('Choose a Meta-approved marketing template.');
        }
        if (! $this->database->table('mkt_templates')->where('id', $campaign->template_id)->where('status', 'APPROVED')->whereNotNull('synced_at')->exists()) {
            throw new MarketingAccessException('Template approval must be synchronized from Meta.');
        }
        if ($preview['estimatedCost'] === null || ! $campaign->max_spend || $preview['estimatedCost'] > (float) $campaign->max_spend) {
            throw new MarketingAccessException('Verify the current rate and an adequate explicit spend ceiling.');
        }

        $timestamp = $this->timestamp();
        $this->write(function () use ($id, $preview, $campaign, $timestamp): void {
            $this->database->table('mkt_campaigns')->where('id', $id)->update([
                'audience_hash' => $preview['hash'], 'approved_hash' => $preview['hash'], 'approved_by' => $this->actorId,
                'approved_at' => $timestamp, 'updated' => $timestamp,
            ]);
            $this->audit('campaign.approved', $id, [
                'hash' => $preview['hash'], 'count' => count($preview['audience']['recipients']), 'maxSpend' => $campaign->max_spend,
            ]);
            $this->bump();
        });

        return ['approved' => true];
    }

    /** @return array<string, mixed> */
    private function cancelCampaign(string $id): array
    {
        $campaign = $this->database->table('mkt_campaigns')->where('id', $id)->first();
        if (! $campaign) {
            throw new MarketingAccessException('Campaign not found.', 404);
        }
        $this->requireCompanyWrite((string) $campaign->company);
        $timestamp = $this->timestamp();
        $this->write(function () use ($id, $timestamp): void {
            $this->database->table('mkt_campaigns')->where('id', $id)->update(['state' => 'Cancelled', 'approved_hash' => '', 'updated' => $timestamp]);
            $this->database->table('mkt_recipients')->where('campaign_id', $id)->whereIn('status', ['Queued', 'Scheduled', 'Pending'])
                ->update(['status' => 'Cancelled', 'updated' => $timestamp]);
            $this->database->table('mkt_jobs')->where('kind', 'campaign')->where('entity', $id)->whereIn('status', ['Queued', 'Retry'])
                ->update(['status' => 'Cancelled', 'updated' => $timestamp]);
            $this->audit('campaign.cancelled', $id);
            $this->bump();
        });

        return ['cancelled' => true];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function saveMedia(array $input): array
    {
        $this->requireOwner();
        $data = (string) ($input['data'] ?? '');
        if (! preg_match('/^data:(image\/(?:jpeg|png|webp));base64,([A-Za-z0-9+\/=]+)$/', $data, $match) || strlen($match[2]) > 1_400_000) {
            throw new MarketingAccessException('Upload a JPEG, PNG or WebP image up to 1 MB.');
        }
        $bytes = base64_decode($match[2], true);
        if ($bytes === false) {
            throw new MarketingAccessException('Image data is not valid base64.');
        }
        $valid = match ($match[1]) {
            'image/jpeg' => strlen($bytes) >= 2 && substr($bytes, 0, 2) === "\xFF\xD8",
            'image/png' => strlen($bytes) >= 4 && substr($bytes, 0, 4) === "\x89PNG",
            'image/webp' => strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP',
            default => false,
        };
        if (! $valid) {
            throw new MarketingAccessException('Image signature does not match the declared file type.');
        }

        $id = $this->id();
        $timestamp = $this->timestamp();
        $this->write(function () use ($input, $match, $bytes, $id, $timestamp): void {
            $this->database->table('mkt_media')->insert([
                'id' => $id, 'name' => mb_substr((string) ($input['name'] ?? 'Campaign image'), 0, 160),
                'mime' => $match[1], 'data' => $match[2], 'hash' => hash('sha256', $match[2]),
                'created' => $timestamp, 'actor' => $this->actorId,
            ]);
            $this->audit('media.uploaded', $id, ['bytes' => strlen($bytes)]);
        });

        return ['id' => $id];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function draftTemplate(array $input): array
    {
        $company = (string) ($input['company'] ?? '');
        $this->requireCompanyWrite($company);
        $name = (string) ($input['name'] ?? '');
        $language = trim((string) ($input['language'] ?? ''));
        if (! preg_match('/^[a-z0-9_]{1,512}$/', $name) || $language === '') {
            throw new MarketingAccessException('Use a lowercase template name and language.');
        }

        $id = $this->id();
        $this->write(function () use ($input, $company, $name, $language, $id): void {
            $this->database->table('mkt_templates')->insert([
                'id' => $id, 'company' => $company, 'name' => $name, 'language' => $language, 'category' => 'MARKETING',
                'status' => 'DRAFT', 'components' => json_encode([['type' => 'BODY', 'text' => (string) ($input['body'] ?? '')]], JSON_THROW_ON_ERROR),
                'created' => $this->timestamp(),
            ]);
            $this->audit('template.drafted', $id, ['company' => $company]);
        });

        return ['id' => $id];
    }

    /** @param list<array<string, mixed>> $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private function groupByContact(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row['contact_id']][] = $row;
        }

        return $grouped;
    }

    /** @param array<string, mixed> $data */
    private function audit(string $action, string $entity, array $data = []): void
    {
        $this->database->table('mkt_audit')->insert([
            'id' => bin2hex(random_bytes(16)),
            'action' => $action,
            'entity' => $entity,
            'actor' => $this->actorId,
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'created' => Carbon::now()->utc()->toISOString(),
        ]);
    }

    /** @param callable(): mixed $callback */
    private function write(callable $callback): mixed
    {
        return $this->database->transaction(function () use ($callback): mixed {
            $lease = $this->database->table('mkt_state')->where('key', 'lease')->lockForUpdate()->value('value');
            if ($lease === null) {
                throw new MarketingAccessException('Marketing is not initialized.', 409);
            }

            preg_match('/^(\d+)/', (string) $lease, $matches);
            $leaseUntil = (int) ($matches[1] ?? 0);
            if ($leaseUntil > (int) floor(microtime(true) * 1000)) {
                throw new MarketingAccessException('Another Marketing update is in progress. Retry shortly.', 409);
            }

            $token = ((int) floor(microtime(true) * 1000) + 60_000).'-'.$this->id();
            $this->database->table('mkt_state')->where('key', 'lease')->update(['value' => $token, 'updated' => $this->timestamp()]);
            $result = $callback();
            $this->database->table('mkt_state')->where('key', 'lease')->where('value', $token)->update(['value' => '0', 'updated' => $this->timestamp()]);

            return $result;
        });
    }

    private function bump(): void
    {
        $revision = (int) $this->database->table('mkt_state')->where('key', 'revision')->value('value');
        $this->database->table('mkt_state')->where('key', 'revision')->update([
            'value' => (string) ($revision + 1), 'updated' => $this->timestamp(),
        ]);
    }

    private function timestamp(): string
    {
        return Carbon::now('UTC')->format('Y-m-d\TH:i:s.v\Z');
    }

    private function id(): string
    {
        return (string) Str::uuid();
    }

    public function normalizePhone(string $phone): ?string
    {
        $value = trim($phone);
        if ($value === '' || preg_match('/[a-z]/i', $value) || preg_match('/[eE][+-]?\d/', $value)) {
            return null;
        }

        $value = preg_replace('/[ ().-]/', '', $value) ?? '';
        if (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }
        if (preg_match('/^0[6-9]\d{9}$/', $value)) {
            $value = substr($value, 1);
        }
        if (preg_match('/^[6-9]\d{9}$/', $value)) {
            $value = '+91'.$value;
        } elseif (preg_match('/^91[6-9]\d{9}$/', $value)) {
            $value = '+'.$value;
        }

        if (! preg_match('/^\+[1-9]\d{7,14}$/', $value)
            || (str_starts_with($value, '+91') && ! preg_match('/^\+91[6-9]\d{9}$/', $value))) {
            return null;
        }

        return $value;
    }

    private function nameKey(string $value): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KD);
            if (is_string($normalized)) {
                $value = preg_replace('/\p{Mn}+/u', '', $normalized) ?? $normalized;
            }
        }

        $value = mb_strtolower($value);

        return trim(preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? $value);
    }

    private function optionalNonnegativeNumber(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            throw new MarketingAccessException('Enter non-negative cost assumptions.');
        }

        return (string) (float) $value;
    }

    private function revision(): int
    {
        return (int) $this->database->table('mkt_state')->where('key', 'revision')->value('value');
    }

    /** @param array<string, mixed> $value */
    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $payload */
    private function encodeImportPayload(array $payload): string
    {
        $encoded = gzencode($this->json($payload), 6);
        if ($encoded === false) {
            throw new MarketingAccessException('This import could not be compressed for review.', 500);
        }

        $base64 = base64_encode($encoded);
        if (strlen($base64) > 1_700_000) {
            throw new MarketingAccessException('This import is too large for one review. Use a smaller export batch.');
        }

        return $base64;
    }

    /** @return array{plan: list<array<string, mixed>>, missing: list<string>} */
    private function decodeImportPayload(string $payload): array
    {
        $compressed = base64_decode($payload, true);
        $json = $compressed === false ? false : gzdecode($compressed);
        if (! is_string($json)) {
            throw new MarketingAccessException('Saved import preview could not be decoded.', 500);
        }
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! is_array($decoded['plan'] ?? null) || ! is_array($decoded['missing'] ?? null)) {
            throw new MarketingAccessException('Saved import preview has an invalid structure.', 500);
        }

        return ['plan' => $decoded['plan'], 'missing' => $decoded['missing']];
    }

    /** @param list<array<string, mixed>> $plan
     * @return list<array<string, mixed>>
     */
    private function importPreviewRows(array $plan): array
    {
        return array_map(static fn (array $row): array => [
            'name' => $row['input']['name'] ?? '', 'phones' => $row['input']['phones'] ?? [],
            'action' => $row['action'] ?? '', 'candidates' => $row['candidates'] ?? [], 'reason' => $row['reason'] ?? '',
        ], array_slice($plan, 0, 200));
    }

    /** @return list<array<string, mixed>> */
    private function parseCsvContacts(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $headerLine = preg_split('/\r?\n/', $csv, 2)[0] ?? '';
        $delimiter = str_contains($headerLine, "\t") ? "\t" : (str_contains($headerLine, ',') ? ',' : ';');
        $stream = fopen('php://temp', 'r+');
        if (! is_resource($stream)) {
            throw new MarketingAccessException('The contact export could not be read.', 400);
        }
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($row !== [null] && array_filter($row, static fn (mixed $value): bool => trim((string) $value) !== []) !== []) {
                $rows[] = array_map(static fn (mixed $value): string => (string) ($value ?? ''), $row);
            }
        }
        fclose($stream);
        if ($rows === []) {
            throw new MarketingAccessException('The CSV contains no header row.');
        }

        $headers = array_map('trim', $rows[0]);
        if (count(array_unique($headers)) !== count($headers)) {
            throw new MarketingAccessException('Duplicate CSV column headers.');
        }
        $normalizeHeader = static fn (string $header): string => strtolower((string) preg_replace('/[^a-z0-9]/i', '', $header));
        $phoneColumns = [];
        $emailColumns = [];
        foreach ($headers as $index => $header) {
            $normalized = $normalizeHeader($header);
            if (preg_match('/^phone\d*(value|number)?$/', $normalized) || in_array($normalized, ['mobile', 'mobilenumber'], true)) {
                $phoneColumns[] = $index;
            }
            if (preg_match('/^(email|emailaddress)\d*(value)?$/', $normalized)) {
                $emailColumns[] = $index;
            }
        }
        if ($phoneColumns === [] && $emailColumns === []) {
            throw new MarketingAccessException('No standard Google Contacts phone or email columns found.');
        }
        if (count($rows) === 1) {
            return [];
        }

        $rowsOut = [];
        foreach (array_slice($rows, 1) as $index => $row) {
            if (count($row) > count($headers)) {
                throw new MarketingAccessException('Too many columns on CSV row '.($index + 2).'.');
            }
            $row = array_pad($row, count($headers), '');
            $raw = array_combine($headers, $row);
            if (! is_array($raw)) {
                throw new MarketingAccessException('A CSV row could not be read.');
            }
            $read = function (string ...$names) use ($headers, $raw, $normalizeHeader): string {
                foreach ($names as $name) {
                    $wanted = $normalizeHeader($name);
                    foreach ($headers as $header) {
                        if ($normalizeHeader($header) === $wanted && trim($raw[$header]) !== '') {
                            return trim($raw[$header]);
                        }
                    }
                }

                return '';
            };
            $given = $read('Given Name', 'First Name');
            $middle = $read('Additional Name', 'Middle Name');
            $family = $read('Family Name', 'Last Name');
            $name = $read('Name', 'Full Name');
            if ($name === '') {
                $name = implode(' ', array_values(array_filter([$given, $middle, $family], static fn (string $part): bool => $part !== '')));
            }
            if ($name === '') {
                $name = 'Unnamed contact';
            }

            $phoneRawValues = [];
            foreach ($phoneColumns as $column) {
                foreach ($this->splitContactValues($row[$column]) as $phone) {
                    $phoneRawValues[$phone] = $phone;
                }
            }
            $phones = [];
            foreach ($phoneRawValues as $phone) {
                $phones[] = ['raw' => $phone, 'value' => $this->normalizePhone($phone)];
            }
            $emailValues = [];
            foreach ($emailColumns as $column) {
                foreach ($this->splitContactValues($row[$column]) as $email) {
                    $email = strtolower($email);
                    $emailValues[$email] = $email;
                }
            }
            $rowsOut[] = [
                'externalId' => '', 'name' => $name, 'phones' => $phones, 'emails' => array_values($emailValues),
                'organization' => $read('Organization 1 - Name', 'Organization Name', 'Company'),
                'notes' => $read('Notes'), 'labels' => $this->splitContactValues($read('Group Membership', 'Labels')),
                'raw' => $raw,
            ];
        }

        return $rowsOut;
    }

    /** @return list<string> */
    private function splitContactValues(string $value): array
    {
        $parts = preg_split('/\s*:::|\s*;\s*/', $value) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }

    /** @param array<string, mixed> $input */
    private function sourceExternalId(array $input): string
    {
        $externalId = (string) ($input['externalId'] ?? '');
        if ($externalId !== '') {
            return $externalId;
        }
        $phones = array_map(static fn (array $phone): string => (string) ($phone['value'] ?: $phone['raw']), $input['phones']);
        sort($phones, SORT_STRING);
        $emails = $input['emails'];
        sort($emails, SORT_STRING);

        return 'csv:'.hash('sha256', $this->json([
            'name' => $this->nameKey((string) $input['name']), 'phones' => $phones, 'emails' => $emails,
            'organization' => $this->nameKey((string) $input['organization']),
        ]));
    }

    /** @param array<string, mixed> $input
     * @param  list<array<string, mixed>>  $contacts
     * @return array{kind: string, target?: string, candidates: list<string>, reason?: string}
     */
    private function findContactMatch(array $input, array $contacts): array
    {
        $phones = [];
        foreach ($input['phones'] as $phone) {
            if (is_string($phone['value'] ?? null) && $phone['value'] !== '') {
                $phones[$phone['value']] = true;
            }
        }
        $emails = array_fill_keys(array_filter($input['emails'], fn (string $email): bool => $this->validEmail($email)), true);
        $name = $this->nameKey((string) $input['name']);
        $phoneMatches = [];
        $emailMatches = [];
        foreach ($contacts as $contact) {
            if (array_intersect_key(array_fill_keys($contact['phones'], true), $phones) !== []) {
                $phoneMatches[] = $contact;
            }
            if (array_intersect_key(array_fill_keys($contact['emails'], true), $emails) !== []) {
                $emailMatches[] = $contact;
            }
        }
        $candidates = [];
        foreach ([...$phoneMatches, ...$emailMatches] as $contact) {
            $candidates[$contact['id']] = true;
        }
        $exact = array_values(array_filter($phoneMatches, fn (array $contact): bool => mb_strlen($name) >= 3
            && ! in_array($name, ['unnamed contact', 'unknown', 'contact'], true)
            && $this->nameKey((string) $contact['name']) === $name));
        $candidateIds = array_keys($candidates);
        if (count($candidateIds) === 1 && count($exact) === 1) {
            return ['kind' => 'match', 'target' => (string) $exact[0]['id'], 'candidates' => $candidateIds];
        }
        if ($candidateIds !== []) {
            return [
                'kind' => 'review', 'candidates' => $candidateIds,
                'reason' => $phoneMatches !== [] ? 'Shared phone with uncertain or conflicting identity' : 'Shared email requires identity review',
            ];
        }

        return ['kind' => 'new', 'candidates' => []];
    }

    private function validEmail(string $email): bool
    {
        return (bool) preg_match('/^[^ @]+@[^ @]+\.[^ @]+$/', $email);
    }

    /** @return array<string, mixed> */
    private function sourceBefore(object $source): array
    {
        return [
            'source' => (array) $source,
            'phones' => $this->database->table('mkt_phones')->where('source_id', $source->id)->get()->map(static fn (object $row): array => (array) $row)->all(),
            'emails' => $this->database->table('mkt_emails')->where('source_id', $source->id)->get()->map(static fn (object $row): array => (array) $row)->all(),
        ];
    }

    /** @param array<string, mixed> $before */
    private function recordImportChange(string $importId, string $sourceId, array $before, string $afterHash, string $timestamp): void
    {
        $this->database->table('mkt_import_changes')->insert([
            'id' => $this->id(), 'import_id' => $importId, 'source_id' => $sourceId,
            'before' => $this->json($before), 'after_hash' => $afterHash, 'created' => $timestamp,
        ]);
    }

    private function validCsvRow(array $row): bool
    {
        return count(array_filter($row, static fn (mixed $value): bool => trim((string) $value) !== '')) > 0;
    }
}
