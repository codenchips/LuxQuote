<?php

namespace App\Services;

use App\Enums\BusinessUnit;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;
use Throwable;

class SalesforceService
{
    private const API_VERSION = 'v65.0';

    /** @var array<int, string> */
    private const CALENDAR_EDITABLE_FIELDS = [
        'Subject',
        'Location',
        'Type',
        'StartDateTime',
        'EndDateTime',
        'IsAllDayEvent',
    ];

    /** @var array<int, string> */
    private const CALENDAR_CREATEABLE_FIELDS = [
        ...self::CALENDAR_EDITABLE_FIELDS,
        'OwnerId',
    ];

    private const AUTH_METHOD_CLIENT_CREDENTIALS = 'client_credentials';

    private const AUTH_METHOD_JWT_BEARER = 'jwt_bearer';

    private const JWT_BEARER_GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    private const AUTH_CACHE_TTL_BUFFER_SECONDS = 60;

    private const AUTH_CACHE_DEFAULT_SECONDS = 3600;

    private function request(bool $retryTransientFailures = true): PendingRequest
    {
        $request = Http::timeout(max(1, (int) app(SalesforceEnvironment::class)->get('timeout', 30)))
            ->connectTimeout(max(1, (int) app(SalesforceEnvironment::class)->get('connect_timeout', 5)));

        if (! $retryTransientFailures) {
            return $request;
        }

        return $request->retry(
            max(1, (int) app(SalesforceEnvironment::class)->get('retry_attempts', 3)),
            max(0, (int) app(SalesforceEnvironment::class)->get('retry_delay_ms', 250)),
            static fn (Throwable $exception): bool => $exception instanceof ConnectionException
                || ($exception instanceof RequestException && in_array($exception->response->status(), [408, 429], true))
                || ($exception instanceof RequestException && $exception->response->serverError()),
            throw: false,
        );
    }

    /**
     * Authenticate and return the token + instance URL.
     *
     * @return array{token: string, instanceUrl: string}|null
     */
    private function authenticate(): ?array
    {
        return match ((string) app(SalesforceEnvironment::class)->get('auth_method', self::AUTH_METHOD_CLIENT_CREDENTIALS)) {
            self::AUTH_METHOD_JWT_BEARER, 'jwt' => $this->authenticateWithJwtBearer(),
            default => $this->authenticateWithClientCredentials(),
        };
    }

    /**
     * Authenticate via OAuth2 Client Credentials and return the token + instance URL.
     *
     * @return array{token: string, instanceUrl: string}|null
     */
    private function authenticateWithClientCredentials(): ?array
    {
        $baseUrl = rtrim((string) app(SalesforceEnvironment::class)->get('url', ''), '/');
        $tokenUrl = $this->tokenUrl($baseUrl);
        $cacheKey = $this->authCacheKey($tokenUrl, [
            self::AUTH_METHOD_CLIENT_CREDENTIALS,
            (string) app(SalesforceEnvironment::class)->get('client_id'),
        ]);

        $cached = Cache::get($cacheKey);

        if (is_array($cached) && isset($cached['token'], $cached['instanceUrl'])) {
            return [
                'token' => (string) $cached['token'],
                'instanceUrl' => (string) $cached['instanceUrl'],
            ];
        }

        try {
            $response = $this->request()->asForm()->post($tokenUrl, [
                'grant_type' => 'client_credentials',
                'client_id' => app(SalesforceEnvironment::class)->get('client_id'),
                'client_secret' => app(SalesforceEnvironment::class)->get('client_secret'),
            ]);
        } catch (Throwable $exception) {
            Log::error('Salesforce authentication request failed', [
                'exception' => $exception,
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::error('Salesforce authentication failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $auth = [
            'token' => trim((string) $response->json('access_token')),
            'instanceUrl' => rtrim((string) $response->json('instance_url'), '/'),
        ];

        if (blank($auth['token']) || blank($auth['instanceUrl'])) {
            Log::error('Salesforce authentication returned an incomplete response.');

            return null;
        }

        Cache::put($cacheKey, $auth, $this->authCacheSeconds((int) $response->json('expires_in', self::AUTH_CACHE_DEFAULT_SECONDS)));

        return $auth;
    }

    /**
     * Authenticate via OAuth2 JWT Bearer flow and return the token + instance URL.
     *
     * @return array{token: string, instanceUrl: string}|null
     */
    private function authenticateWithJwtBearer(): ?array
    {
        $clientId = (string) app(SalesforceEnvironment::class)->get('client_id');
        $subject = (string) app(SalesforceEnvironment::class)->get('jwt_subject');
        $audience = $this->jwtAudience();
        $privateKey = $this->jwtPrivateKey();

        if (blank($clientId) || blank($subject) || blank($audience) || blank($privateKey)) {
            Log::error('Salesforce JWT authentication is not configured.');

            return null;
        }

        $tokenUrl = $this->tokenUrl($audience);
        $cacheKey = $this->authCacheKey($tokenUrl, [
            self::AUTH_METHOD_JWT_BEARER,
            $clientId,
            $subject,
            $audience,
        ]);

        $cached = Cache::get($cacheKey);

        if (is_array($cached) && isset($cached['token'], $cached['instanceUrl'])) {
            return [
                'token' => (string) $cached['token'],
                'instanceUrl' => (string) $cached['instanceUrl'],
            ];
        }

        $assertion = $this->jwtAssertion($clientId, $subject, $audience, $privateKey);

        if ($assertion === null) {
            return null;
        }

        try {
            $response = $this->request()->asForm()->post($tokenUrl, [
                'grant_type' => self::JWT_BEARER_GRANT_TYPE,
                'assertion' => $assertion,
            ]);
        } catch (Throwable $exception) {
            Log::error('Salesforce JWT authentication request failed', [
                'exception' => $exception,
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::error('Salesforce JWT authentication failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $auth = [
            'token' => trim((string) $response->json('access_token')),
            'instanceUrl' => rtrim((string) $response->json('instance_url'), '/'),
        ];

        if (blank($auth['token']) || blank($auth['instanceUrl'])) {
            Log::error('Salesforce JWT authentication returned an incomplete response.');

            return null;
        }

        Cache::put($cacheKey, $auth, $this->authCacheSeconds((int) $response->json('expires_in', self::AUTH_CACHE_DEFAULT_SECONDS)));

        return $auth;
    }

    /**
     * @param  string[]  $parts
     */
    private function authCacheKey(string $tokenUrl, array $parts): string
    {
        return 'salesforce.auth.'.hash('sha256', implode('|', [$tokenUrl, ...$parts]));
    }

    private function authCacheSeconds(int $expiresIn): int
    {
        return max(60, $expiresIn - self::AUTH_CACHE_TTL_BUFFER_SECONDS);
    }

    private function tokenUrl(string $baseUrl): string
    {
        return $this->normaliseSalesforceBaseUrl($baseUrl).'/services/oauth2/token';
    }

    private function jwtAudience(): string
    {
        $audience = (string) app(SalesforceEnvironment::class)->get('jwt_audience', '');

        if (blank($audience)) {
            $audience = (string) app(SalesforceEnvironment::class)->get('url', '');
        }

        return $this->normaliseSalesforceBaseUrl($audience);
    }

    private function normaliseSalesforceBaseUrl(string $url): string
    {
        $url = rtrim($url, '/');

        if (str_contains($url, '/services/oauth2/token')) {
            $url = explode('/services/oauth2/token', $url)[0];
        }

        if (str_contains($url, '/services/data/')) {
            $url = explode('/services/data/', $url)[0];
        }

        $parsed = parse_url($url);

        return sprintf(
            '%s://%s',
            $parsed['scheme'] ?? 'https',
            $parsed['host'] ?? '',
        );
    }

    private function jwtPrivateKey(): ?string
    {
        $path = (string) app(SalesforceEnvironment::class)->get('jwt_private_key_path', '');

        if (filled($path)) {
            $resolvedPath = str_starts_with($path, '/') ? $path : base_path($path);
            $contents = @file_get_contents($resolvedPath);

            if ($contents === false) {
                Log::error('Salesforce JWT private key file could not be read.', [
                    'path' => $resolvedPath,
                ]);

                return null;
            }

            return $contents;
        }

        $privateKey = (string) app(SalesforceEnvironment::class)->get('jwt_private_key', '');

        if (blank($privateKey)) {
            return null;
        }

        $normalised = str_replace('\\n', "\n", $privateKey);

        if (str_contains($normalised, '-----BEGIN')) {
            return $normalised;
        }

        $decoded = base64_decode($privateKey, true);

        if (is_string($decoded) && str_contains($decoded, '-----BEGIN')) {
            return $decoded;
        }

        return $normalised;
    }

    private function jwtAssertion(string $clientId, string $subject, string $audience, string $privateKey): ?string
    {
        try {
            $encodedHeader = $this->base64UrlEncode(json_encode([
                'alg' => 'RS256',
                'typ' => 'JWT',
            ], JSON_THROW_ON_ERROR));
            $encodedPayload = $this->base64UrlEncode(json_encode([
                'iss' => $clientId,
                'sub' => $subject,
                'aud' => $audience,
                'exp' => now()->addMinutes(5)->timestamp,
            ], JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            Log::error('Salesforce JWT assertion could not be encoded.', [
                'exception' => $exception,
            ]);

            return null;
        }

        $signingInput = "{$encodedHeader}.{$encodedPayload}";
        $key = openssl_pkey_get_private($privateKey);

        if ($key === false) {
            Log::error('Salesforce JWT private key could not be loaded.');

            return null;
        }

        $signature = '';

        if (! openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256)) {
            Log::error('Salesforce JWT assertion could not be signed.');

            return null;
        }

        return $signingInput.'.'.$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Run a SOQL query and return the decoded JSON response.
     *
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<string, mixed>|null
     */
    private function soqlQuery(array $auth, string $soql, bool $logFailure = true): ?array
    {
        try {
            $response = $this->request()
                ->withToken($auth['token'])
                ->acceptJson()
                ->get("{$auth['instanceUrl']}/services/data/".self::API_VERSION.'/query/', [
                    'q' => $soql,
                ]);
        } catch (Throwable $exception) {
            if ($logFailure) {
                Log::error('Salesforce SOQL query request failed', [
                    'soql' => $soql,
                    'exception' => $exception,
                ]);
            }

            return null;
        }

        if ($response->failed()) {
            if (! $logFailure) {
                return null;
            }

            Log::error('Salesforce SOQL query failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'soql' => $soql,
            ]);

            return null;
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            if ($logFailure) {
                Log::error('Salesforce SOQL query returned an unexpected response.', [
                    'soql' => $soql,
                ]);
            }

            return null;
        }

        return $payload;
    }

    /**
     * Escape a value for safe inclusion in a SOQL LIKE clause.
     */
    private function soqlEscape(string $value): string
    {
        return str_replace(['\\', "'", '%', '_'], ['\\\\', "\\'", '\\%', '\\_'], $value);
    }

    /**
     * Paginated, searchable, sortable list of Opportunity records.
     *
     * @param  string[]  $fields  SOQL field names to SELECT
     */
    public function getOpportunities(
        int $page = 1,
        int $perPage = 25,
        ?string $search = null,
        ?string $sortColumn = null,
        ?string $sortDirection = null,
        array $fields = ['Id', 'Name', 'StageName', 'CloseDate', 'Amount'],
        array $stages = [],
    ): LengthAwarePaginator {
        $auth = $this->authenticate();

        if ($auth === null) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $conditions = array_filter([
            $this->soqlSelectionCondition('StageName', $stages),
            filled($search) ? "Name LIKE '%".$this->soqlEscape($search)."%'" : null,
        ]);
        $where = $this->openOpportunityWhereClause(implode(' AND ', $conditions));

        // Allowlisted sort columns to prevent SOQL injection
        $allowedColumns = ['Name', 'StageName', 'CreatedDate', 'Amount', 'Project_Reference_Number__c', 'Owner.Name'];
        $orderBy = in_array($sortColumn, $allowedColumns, true)
            ? " ORDER BY {$sortColumn} ".(strtoupper($sortDirection ?? '') === 'DESC' ? 'DESC' : 'ASC')
            : ' ORDER BY CreatedDate DESC';

        $totalResult = $this->soqlQuery($auth, "SELECT COUNT() FROM Opportunity{$where}");
        $total = $totalResult['totalSize'] ?? 0;

        $offset = ($page - 1) * $perPage;
        $selectFields = implode(', ', $fields);
        $records = [];

        if ($total > 0) {
            $data = $this->soqlQuery(
                $auth,
                "SELECT {$selectFields} FROM Opportunity{$where}{$orderBy} LIMIT {$perPage} OFFSET {$offset}",
            );
            $records = $data['records'] ?? [];
        }

        return new LengthAwarePaginator(collect($records)->keyBy('Id'), $total, $perPage, $page);
    }

    /** @param array<mixed> $values */
    private function soqlSelectionCondition(string $field, array $values): ?string
    {
        $values = collect($values)->filter(fn (mixed $value): bool => is_string($value) && filled($value))
            ->unique()->take(100)
            ->map(fn (string $value): string => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], mb_substr($value, 0, 255))."'")
            ->implode(', ');

        return $values === '' ? null : "{$field} IN ({$values})";
    }

    /** @return array<string, string> */
    public function getOpportunityStageOptions(): array
    {
        $auth = $this->authenticate();
        if ($auth === null) {
            return [];
        }

        return Cache::remember('salesforce.open-stages.'.hash('sha256', $auth['instanceUrl'].'|'.$auth['token']), now()->addMinutes(5), function () use ($auth): array {
            $result = $this->soqlQuery($auth, 'SELECT StageName FROM Opportunity'.$this->openOpportunityWhereClause().' GROUP BY StageName ORDER BY StageName');

            return collect($result['records'] ?? [])->pluck('StageName')->filter()->mapWithKeys(fn (string $stage): array => [$stage => $stage])->all();
        });
    }

    /** @return array<string, string> */
    public function getAccountTypeOptions(): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [];
        }

        return Cache::remember('salesforce.account-types.'.hash('sha256', $auth['instanceUrl'].'|'.$auth['token']), now()->addHour(), function () use ($auth): array {
            $field = collect($this->describeObjectUsingAuth($auth, 'Account')['fields'] ?? [])->firstWhere('name', 'Type');

            return collect($field['picklistValues'] ?? [])
                ->filter(fn (array $option): bool => ($option['active'] ?? false) && filled($option['value'] ?? null))
                ->mapWithKeys(fn (array $option): array => [$option['value'] => $option['label'] ?? $option['value']])->all();
        });
    }

    /** @return array<string, mixed>|null */
    public function getAccountDetails(string $id): ?array
    {
        $basicFields = ['Id', 'Name', 'Type', 'Phone', 'Website', 'BillingCity', 'BillingPostalCode', 'BillingCountry', 'CreatedDate'];

        return $this->recordDetailsById('Account', $id, [
            ...$basicFields, 'Industry', 'Description', 'BillingStreet', 'BillingState',
            'ShippingStreet', 'ShippingCity', 'ShippingState', 'ShippingPostalCode', 'ShippingCountry',
            'OwnerId', 'Owner.Name', 'Owner.Email',
        ], $basicFields);
    }

    /** @return array<string, mixed>|null */
    public function getOpportunityDetails(string $id, bool $includePrices = false): ?array
    {
        $basicFields = ['Id', 'Name', 'Project_Reference_Number__c', 'StageName', 'CreatedDate', 'Owner.Name', 'Owner.Email'];

        if ($includePrices) {
            $basicFields[] = 'Amount';
        }

        return $this->recordDetailsById('Opportunity', $id, [
            ...$basicFields, 'AccountId', 'Account.Name', 'Miscellaneous_Customer_Name__c',
            'OwnerId', 'CloseDate', 'Description',
            'CEF_Branch__r.Name',
        ], $basicFields);
    }

    /**
     * @param  array<int, string>  $fields
     * @param  array<int, string>  $fallbackFields
     * @return array<string, mixed>|null
     */
    private function recordDetailsById(string $object, string $id, array $fields, array $fallbackFields): ?array
    {
        $prefix = $object === 'Account' ? '001' : '006';

        if (! in_array($object, ['Account', 'Opportunity'], true)
            || ! preg_match('/^'.$prefix.'[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/', $id)) {
            return null;
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            return null;
        }

        $result = $this->soqlQuery($auth, 'SELECT '.implode(', ', $fields)." FROM {$object} WHERE Id = '{$id}' LIMIT 1");

        if ($result === null) {
            $result = $this->soqlQuery($auth, 'SELECT '.implode(', ', $fallbackFields)." FROM {$object} WHERE Id = '{$id}' LIMIT 1");
        }

        $record = ($result['records'] ?? [])[0] ?? null;

        $recordId = (string) ($record['Id'] ?? '');

        return $recordId === $id || (strlen($id) === 15 && substr($recordId, 0, 15) === $id) ? $record : null;
    }

    /** @return array<string, string> */
    public function getAccountOwnerOptions(): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [];
        }

        return Cache::remember('salesforce.account-owners.v2.'.hash('sha256', $auth['instanceUrl'].'|'.$auth['token']), now()->addMinutes(5), function () use ($auth): array {
            $result = $this->soqlQuery($auth, 'SELECT OwnerId, Owner.Name FROM Account GROUP BY OwnerId, Owner.Name ORDER BY Owner.Name');

            $records = collect($result['records'] ?? [])->filter(fn (array $record): bool => filled($record['OwnerId'] ?? null));
            $options = $records->mapWithKeys(fn (array $record): array => [(string) $record['OwnerId'] => (string) (data_get($record, 'Owner.Name') ?: ($record['Name'] ?? ''))]);
            $missingIds = $options->filter(fn (string $name): bool => blank($name))->keys()->all();

            foreach (array_chunk($missingIds, 100) as $ids) {
                $condition = $this->soqlSelectionCondition('Id', $ids);
                $users = $this->soqlQuery($auth, 'SELECT Id, Name FROM User WHERE '.$condition);
                foreach ($users['records'] ?? [] as $user) {
                    if (in_array($user['Id'] ?? null, $ids, true) && filled($user['Name'] ?? null)) {
                        $options[$user['Id']] = $user['Name'];
                    }
                }
            }

            return $options->filter(fn (string $name): bool => filled($name))->sort(SORT_NATURAL | SORT_FLAG_CASE)->all();
        });
    }

    /** @return array<string, string> */
    public function getAccountNameOptions(?string $search = null, array $ids = []): array
    {
        $auth = $this->authenticate();
        if ($auth === null) {
            return [];
        }

        $conditions = array_filter([
            $this->soqlSelectionCondition('Id', $ids),
            filled($search) ? "Name LIKE '%".$this->soqlEscape(mb_substr(trim($search), 0, 200))."%'" : null,
        ]);
        $where = $conditions === [] ? '' : ' WHERE '.implode(' AND ', $conditions);
        $result = $this->soqlQuery($auth, 'SELECT Id, Name FROM Account'.$where.' ORDER BY Name ASC, Id ASC LIMIT 100');

        return collect($result['records'] ?? [])->filter(fn (array $record): bool => filled($record['Id'] ?? null) && filled($record['Name'] ?? null))
            ->mapWithKeys(fn (array $record): array => [$record['Id'] => $record['Name']])->all();
    }

    /** @return array<string, int> */
    public function getCustomerProjectCounts(array $accountIds): array
    {
        $accountIds = collect($accountIds)->filter(fn (mixed $id): bool => is_string($id) && (bool) preg_match('/^001[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/', $id))->unique()->sort()->take(100)->values()->all();
        if ($accountIds === []) {
            return [];
        }
        $auth = $this->authenticate();
        if ($auth === null) {
            throw new RuntimeException('Salesforce project counts could not be read.');
        }
        $condition = $this->soqlSelectionCondition('AccountId', $accountIds);
        $query = 'SELECT AccountId, COUNT(Id) projectCount FROM Opportunity WHERE '.$condition.' GROUP BY AccountId';

        return Cache::remember('salesforce.project-counts.'.hash('sha256', $auth['instanceUrl'].'|'.$auth['token'].'|'.$query), 60, function () use ($auth, $query, $accountIds): array {
            $result = $this->soqlQuery($auth, $query) ?? throw new RuntimeException('Salesforce project counts could not be read.');
            $counts = array_fill_keys($accountIds, 0);
            foreach ($result['records'] ?? [] as $record) {
                if (array_key_exists($record['AccountId'] ?? '', $counts)) {
                    $counts[$record['AccountId']] = (int) ($record['projectCount'] ?? $record['expr0'] ?? 0);
                }
            }

            return $counts;
        });
    }

    public function getAccounts(
        int $page = 1,
        int $perPage = 25,
        ?string $search = null,
        ?string $sortColumn = null,
        ?string $sortDirection = null,
        array $types = [],
        array $owners = [],
        array $customers = [],
    ): LengthAwarePaginator {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $auth = $this->authenticate();

        if ($auth === null) {
            throw new RuntimeException('Salesforce Account authentication failed.');
        }

        $conditions = array_filter([$this->soqlSelectionCondition('Type', $types), $this->soqlSelectionCondition('OwnerId', $owners), $this->soqlSelectionCondition('Id', $customers)]);

        if (filled($search)) {
            $escaped = $this->soqlEscape(mb_substr(trim($search), 0, 200));
            $conditions[] = "(Name LIKE '%{$escaped}%' OR BillingCity LIKE '%{$escaped}%' OR BillingPostalCode LIKE '%{$escaped}%' OR Phone LIKE '%{$escaped}%')";
        }

        $where = $conditions === [] ? '' : ' WHERE '.implode(' AND ', $conditions);

        $allowedColumns = ['Name', 'Type', 'BillingCity', 'BillingPostalCode', 'BillingCountry', 'CreatedDate', 'Owner.Name'];
        $sortColumn = in_array($sortColumn, $allowedColumns, true) ? $sortColumn : 'Name';
        $direction = strtoupper($sortDirection ?? '') === 'DESC' ? 'DESC' : 'ASC';
        $soql = 'SELECT Id, Name, Type, Phone, BillingCity, BillingPostalCode, BillingCountry, Website, CreatedDate, OwnerId, Owner.Name'
            ." FROM Account{$where} ORDER BY {$sortColumn} {$direction}, Id ASC";

        $accounts = $this->paginateSoqlRecords($auth, $soql, $page, $perPage);
        try {
            $counts = $this->getCustomerProjectCounts($accounts->getCollection()->pluck('Id')->all());
        } catch (Throwable $exception) {
            report($exception);
            $counts = [];
        }
        $accounts->setCollection($accounts->getCollection()->map(fn (array $account): array => [...$account, 'PastProjectsCount' => $counts[$account['Id']] ?? null]));

        return $accounts;
    }

    public function getCustomerProjects(string $accountId, int $page = 1): LengthAwarePaginator
    {
        if (! preg_match('/^001[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/', $accountId)) {
            throw new RuntimeException('The Salesforce customer ID is invalid.');
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            throw new RuntimeException('Salesforce authentication failed.');
        }

        $soql = 'SELECT Id, Name, Project_Reference_Number__c, StageName, CreatedDate, CloseDate'
            ." FROM Opportunity WHERE AccountId = '{$accountId}' ORDER BY CreatedDate DESC, Id DESC";

        return $this->paginateSoqlRecords($auth, $soql, max(1, $page), 5);
    }

    /** @param array{token: string, instanceUrl: string} $auth */
    private function paginateSoqlRecords(array $auth, string $soql, int $page, int $perPage): LengthAwarePaginator
    {
        $cacheKey = 'salesforce:records:'.hash('sha256', $auth['instanceUrl'].'|'.$auth['token'].'|'.$soql);
        $batch = Cache::remember($cacheKey, 60, fn (): array => $this->soqlQuery($auth, $soql)
            ?? throw new RuntimeException('Salesforce records could not be read.'));
        $total = (int) ($batch['totalSize'] ?? 0);
        $offset = ($page - 1) * $perPage;
        if ($offset >= $total) {
            return new LengthAwarePaginator([], $total, $perPage, $page);
        }

        $batchStart = 0;
        $records = collect();
        $visited = [];

        while (true) {
            $batchRecords = collect($batch['records'] ?? []);
            $records = $records->concat($batchRecords->slice(max(0, $offset - $batchStart), $perPage - $records->count()));
            $nextUrl = $batch['nextRecordsUrl'] ?? null;

            if ($records->count() >= $perPage || blank($nextUrl)) {
                break;
            }

            if (isset($visited[$nextUrl]) || ! preg_match('#^/services/data/v[0-9]+\.[0-9]+/query/[A-Za-z0-9_-]+$#', $nextUrl)) {
                throw new RuntimeException('Salesforce returned an invalid pagination cursor.');
            }

            $visited[$nextUrl] = true;
            $batchStart += $batchRecords->count();
            $batch = Cache::remember($cacheKey.':'.hash('sha256', $nextUrl), 60, function () use ($auth, $nextUrl): array {
                $response = $this->request()->withToken($auth['token'])->acceptJson()
                    ->get($auth['instanceUrl'].$nextUrl);
                $response->throw();

                return $response->json();
            });
        }

        return new LengthAwarePaginator($records->keyBy('Id'), $total, $perPage, $page);
    }

    /**
     * Search Opportunities by name for typeahead Select.
     *
     * @return array<string, string> Keyed by Opportunity ID, value is display label.
     */
    public function searchOpportunities(string $query, int $limit = 10): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [];
        }

        $escaped = $this->soqlEscape($query);
        $where = $this->openOpportunityWhereClause("Name LIKE '%{$escaped}%'");
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, Project_Reference_Number__c FROM Opportunity{$where} ORDER BY Name ASC LIMIT {$limit}",
        );

        $options = [];

        foreach ($result['records'] ?? [] as $record) {
            $label = $record['Name'];

            if (! empty($record['Project_Reference_Number__c'])) {
                $label .= ' ('.$record['Project_Reference_Number__c'].')';
            }

            $options[$record['Id']] = $label;
        }

        return $options;
    }

    /**
     * Search Opportunities by project reference for typeahead Select.
     *
     * @return array<string, string> Keyed by Opportunity ID, value is display label.
     */
    public function searchOpportunitiesByReference(string $query, int $limit = 10): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [];
        }

        $escaped = $this->soqlEscape($query);
        $where = $this->openOpportunityWhereClause("Project_Reference_Number__c LIKE '%{$escaped}%'");
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, Project_Reference_Number__c FROM Opportunity{$where} ORDER BY Project_Reference_Number__c ASC LIMIT {$limit}",
        );

        $options = [];

        foreach ($result['records'] ?? [] as $record) {
            $reference = $record['Project_Reference_Number__c'] ?? '';
            $name = $record['Name'] ?? '';
            $options[$record['Id']] = filled($reference)
                ? "{$reference} — {$name}"
                : $name;
        }

        return $options;
    }

    /**
     * Search Account records for project tender selection.
     *
     * @return array<int, array{id: string, name: string, billing_street: string|null, billing_city: string|null, billing_state: string|null, billing_postal_code: string|null, phone: string|null, cef_region: string|null}>
     */
    public function searchAccounts(string $query = '', int $limit = 25, int $offset = 0): array
    {
        return $this->searchAccountsResult($query, $limit, $offset)['records'] ?? [];
    }

    /**
     * Search Account records and keep Salesforce permission failures explainable.
     *
     * @return array{success: bool, records: array<int, array{id: string, name: string, billing_street: string|null, billing_city: string|null, billing_state: string|null, billing_postal_code: string|null, phone: string|null, cef_region: string|null}>, message?: string}
     */
    public function searchAccountsResult(string $query = '', int $limit = 25, int $offset = 0): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [
                'success' => false,
                'records' => [],
                'message' => 'Salesforce authentication failed.',
            ];
        }

        $limit = max(1, min(50, $limit));
        $offset = max(0, $offset);
        $filters = ["Type = 'Contractor'"];

        if (filled($query)) {
            $filters[] = "Name LIKE '%".$this->soqlEscape($query)."%'";
        }

        $where = ' WHERE '.implode(' AND ', $filters);

        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, BillingStreet, BillingCity, BillingState, BillingPostalCode, Phone, CEF_Region__c FROM Account{$where} ORDER BY Name ASC LIMIT {$limit} OFFSET {$offset}",
        );

        if ($result === null) {
            $result = $this->soqlQuery(
                $auth,
                "SELECT Id, Name, BillingStreet, BillingCity, BillingState, BillingPostalCode, Phone FROM Account{$where} ORDER BY Name ASC LIMIT {$limit} OFFSET {$offset}",
            );
        }

        if ($result === null) {
            return [
                'success' => false,
                'records' => [],
                'message' => 'Salesforce Account search failed. Check the integration user can read Account, Account.Type, and the tender picker fields.',
            ];
        }

        $records = collect($result['records'] ?? [])
            ->map(fn (array $record): array => [
                'id' => (string) ($record['Id'] ?? ''),
                'name' => (string) ($record['Name'] ?? ''),
                'billing_street' => filled($record['BillingStreet'] ?? null) ? (string) $record['BillingStreet'] : null,
                'billing_city' => filled($record['BillingCity'] ?? null) ? (string) $record['BillingCity'] : null,
                'billing_state' => filled($record['BillingState'] ?? null) ? (string) $record['BillingState'] : null,
                'billing_postal_code' => filled($record['BillingPostalCode'] ?? null) ? (string) $record['BillingPostalCode'] : null,
                'phone' => filled($record['Phone'] ?? null) ? (string) $record['Phone'] : null,
                'cef_region' => filled($record['CEF_Region__c'] ?? null) ? (string) $record['CEF_Region__c'] : null,
            ])
            ->filter(fn (array $record): bool => filled($record['id']) && filled($record['name']))
            ->values()
            ->all();

        return [
            'success' => true,
            'records' => $records,
        ];
    }

    /**
     * Fetch a single Opportunity by Salesforce ID.
     *
     * @return array<string, mixed>|null
     */
    public function getOpportunityById(string $id): ?array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return null;
        }

        $escaped = $this->soqlEscape($id);
        $where = $this->openOpportunityWhereClause("Id = '{$escaped}'");
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, Project_Reference_Number__c, Miscellaneous_Customer_Name__c, CEF_Cover__c, Amount, OwnerId FROM Opportunity{$where} LIMIT 1",
        );

        $record = ($result['records'] ?? [])[0] ?? $this->getOpportunitySummaryByIdUsingAuth($auth, $id);

        if ($record === null) {
            return null;
        }

        $businessUnitResult = $this->soqlQuery($auth, "SELECT Id, Business_Unit__c FROM Opportunity WHERE Id = '{$escaped}' LIMIT 1", false);
        $businessUnit = $businessUnitResult['records'][0]['Business_Unit__c'] ?? null;
        if (is_string($businessUnit) && BusinessUnit::tryFrom($businessUnit) !== null) {
            $record['Business_Unit__c'] = $businessUnit;
        }

        $record = array_replace_recursive($record, $this->getOpportunityRelationshipFieldsByIdUsingAuth($auth, $id) ?? []);
        $branch = $this->getOpportunityBranchByIdUsingAuth($auth, $id);

        if ($branch !== null) {
            $record['CEF_Branch__r']['Name'] = $branch;
        }

        return $record;
    }

    /**
     * Fetch only the fields required to unblock project creation.
     *
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<string, mixed>|null
     */
    private function getOpportunitySummaryByIdUsingAuth(array $auth, string $id): ?array
    {
        $escaped = $this->soqlEscape($id);
        $where = $this->openOpportunityWhereClause("Id = '{$escaped}'");
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, Project_Reference_Number__c FROM Opportunity{$where} LIMIT 1",
        );

        return ($result['records'] ?? [])[0] ?? null;
    }

    /**
     * Relationship fields are useful, but Salesforce permissions can make them
     * unavailable even when the Opportunity itself is readable.
     *
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<string, mixed>|null
     */
    private function getOpportunityRelationshipFieldsByIdUsingAuth(array $auth, string $id): ?array
    {
        $escaped = $this->soqlEscape($id);
        $where = $this->openOpportunityWhereClause("Id = '{$escaped}'");
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, AccountId, Owner.Name, Owner.Email, Account.Name FROM Opportunity{$where} LIMIT 1",
        );

        return ($result['records'] ?? [])[0] ?? null;
    }

    public function getOpportunityBranch(string $opportunityId): ?string
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return null;
        }

        return $this->getOpportunityBranchByIdUsingAuth($auth, $opportunityId);
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     */
    private function getOpportunityBranchByIdUsingAuth(array $auth, string $id): ?string
    {
        $escaped = $this->soqlEscape($id);
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, CEF_Branch__c, CEF_Branch__r.Name FROM Opportunity WHERE Id = '{$escaped}' LIMIT 1",
        );
        $branch = ($result['records'] ?? [])[0]['CEF_Branch__r']['Name'] ?? null;

        return filled($branch) ? (string) $branch : null;
    }

    public function updateOpportunityAmount(Project $project, float $amount): array
    {
        if (app(SalesforcePushControl::class)->disabled()) {
            return ['success' => false, 'message' => 'Salesforce pushes are currently paused.'];
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'message' => 'Salesforce authentication failed.'];
        }

        $opportunityId = $this->findOpportunityIdForProjectUsingAuth($project, $auth);

        if (blank($opportunityId)) {
            return ['success' => false, 'message' => 'No matching Salesforce Opportunity was found for this project.'];
        }

        try {
            $response = $this->request(retryTransientFailures: false)
                ->withToken($auth['token'])
                ->acceptJson()
                ->patch("{$auth['instanceUrl']}/services/data/".self::API_VERSION."/sobjects/Opportunity/{$opportunityId}", [
                    'Amount' => round($amount, 2),
                ]);
        } catch (Throwable $exception) {
            Log::error('Salesforce Opportunity amount update request failed', [
                'project_id' => $project->id,
                'opportunity_id' => $opportunityId,
                'exception' => $exception,
            ]);

            return ['success' => false, 'message' => 'Salesforce could not be reached. The Opportunity was not updated.'];
        }

        if ($response->failed()) {
            Log::error('Salesforce Opportunity amount update failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'project_id' => $project->id,
                'opportunity_id' => $opportunityId,
                'amount' => $amount,
            ]);

            return ['success' => false, 'message' => $this->salesforceErrorMessage($response->json(), 'Salesforce Opportunity amount update failed')];
        }

        return [
            'success' => true,
            'opportunityId' => $opportunityId,
            'amount' => round($amount, 2),
        ];
    }

    public function findOpportunityIdForProject(Project $project): ?string
    {
        if (filled($project->salesforce_id)) {
            return $project->salesforce_id;
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            return null;
        }

        return $this->findOpportunityIdForProjectUsingAuth($project, $auth);
    }

    /**
     * Upload a PDF as a Salesforce file version attached to the project's Opportunity.
     *
     * @return array{success: bool, url?: string, contentVersionId?: string, contentDocumentId?: string, message?: string}
     */
    public function uploadPdf(Project $project, string $pdfContent, string $filename): array
    {
        if (app(SalesforcePushControl::class)->disabled()) {
            return ['success' => false, 'message' => 'Salesforce pushes are currently paused.'];
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'message' => 'Salesforce authentication failed.'];
        }

        $opportunityId = $this->findOpportunityIdForProjectUsingAuth($project, $auth);

        if (blank($opportunityId)) {
            return ['success' => false, 'message' => 'No matching Salesforce Opportunity was found for this project.'];
        }

        $title = pathinfo($filename, PATHINFO_FILENAME);
        $contentDocumentId = $this->findLinkedContentDocumentId($auth, $opportunityId, $title);
        $metadata = [
            'Title' => $title,
            'PathOnClient' => $filename,
        ];

        if ($contentDocumentId) {
            $metadata['ContentDocumentId'] = $contentDocumentId;
        } else {
            $metadata['FirstPublishLocationId'] = $opportunityId;
        }

        $metadataJson = json_encode($metadata, JSON_THROW_ON_ERROR);

        try {
            $response = $this->request(retryTransientFailures: false)
                ->withToken($auth['token'])
                ->acceptJson()
                ->asMultipart()
                ->post("{$auth['instanceUrl']}/services/data/".self::API_VERSION.'/sobjects/ContentVersion', [
                    [
                        'name' => 'entity_content',
                        'contents' => $metadataJson,
                        'headers' => ['Content-Type' => 'application/json'],
                    ],
                    [
                        'name' => 'VersionData',
                        'contents' => $pdfContent,
                        'filename' => $filename,
                        'headers' => ['Content-Type' => 'application/pdf'],
                    ],
                ]);
        } catch (Throwable $exception) {
            Log::error('Salesforce file upload request failed', [
                'project_id' => $project->id,
                'opportunity_id' => $opportunityId,
                'exception' => $exception,
            ]);

            return ['success' => false, 'message' => 'Salesforce could not be reached. The PDF was not uploaded.'];
        }

        if ($response->failed()) {
            Log::error('Salesforce file upload failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'project_id' => $project->id,
                'opportunity_id' => $opportunityId,
            ]);

            return ['success' => false, 'message' => $this->salesforceErrorMessage($response->json(), 'Salesforce file upload failed')];
        }

        $contentVersionId = (string) $response->json('id');
        $contentDocumentId ??= $this->findContentDocumentIdForVersion($auth, $contentVersionId);

        return [
            'success' => true,
            'url' => $contentDocumentId
                ? "{$auth['instanceUrl']}/lightning/r/ContentDocument/{$contentDocumentId}/view"
                : "{$auth['instanceUrl']}/lightning/r/Opportunity/{$opportunityId}/view",
            'contentVersionId' => $contentVersionId,
            'contentDocumentId' => $contentDocumentId,
        ];
    }

    /**
     * @return array{success: bool, url?: string, contentVersionId?: string, contentDocumentId?: string, message?: string}
     */
    public function uploadSchedulePdf(Project $project, string $pdfContent, string $filename): array
    {
        return $this->uploadPdf($project, $pdfContent, $filename);
    }

    private function salesforceErrorMessage(mixed $errors, string $fallback): string
    {
        if (is_array($errors) && isset($errors[0]['message'])) {
            return $fallback.': '.$errors[0]['message'];
        }

        return $fallback.'.';
    }

    /**
     * @param  array<int, string>  $opportunityIds
     * @return array<string, array{id: string, won: bool, closed: bool, stage: string}>|null
     */
    public function getOpportunityStatuses(array $opportunityIds): ?array
    {
        $ids = array_values(array_unique($opportunityIds));
        if ($ids === [] || count($ids) > 100) {
            return $ids === [] ? [] : null;
        }

        foreach ($ids as $id) {
            if (! is_string($id) || ! preg_match('/^006[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/', $id)) {
                return null;
            }
        }

        $auth = $this->authenticate();
        if ($auth === null) {
            return null;
        }

        $quotedIds = implode(',', array_map(fn (string $id): string => "'{$id}'", $ids));
        $result = $this->soqlQuery($auth, "SELECT Id, IsWon, IsClosed, StageName FROM Opportunity WHERE Id IN ({$quotedIds})");
        if (! is_array($result) || ($result['done'] ?? false) !== true || ! is_array($result['records'] ?? null)) {
            return null;
        }

        $statuses = [];
        foreach ($result['records'] as $record) {
            if (! is_array($record) || ! in_array($record['Id'] ?? null, $ids, true)
                || ! is_bool($record['IsWon'] ?? null) || ! is_bool($record['IsClosed'] ?? null)
                || ! is_string($record['StageName'] ?? null)) {
                return null;
            }
            $statuses[$record['Id']] = ['id' => $record['Id'], 'won' => $record['IsWon'], 'closed' => $record['IsClosed'], 'stage' => $record['StageName']];
        }

        return $statuses;
    }

    private function openOpportunityWhereClause(?string $extraCondition = null): string
    {
        $conditions = [
            'IsClosed = false',
            'IsWon = false',
        ];

        if (filled($extraCondition)) {
            $conditions[] = $extraCondition;
        }

        return ' WHERE '.implode(' AND ', $conditions);
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     */
    private function findOpportunityIdForProjectUsingAuth(Project $project, array $auth): ?string
    {
        if (filled($project->salesforce_id)) {
            return $project->salesforce_id;
        }

        if (blank($project->reference_number)) {
            return null;
        }

        $reference = $this->soqlEscape((string) $project->reference_number);
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id FROM Opportunity WHERE Project_Reference_Number__c = '{$reference}' LIMIT 1",
        );

        return ($result['records'] ?? [])[0]['Id'] ?? null;
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     */
    private function findLinkedContentDocumentId(array $auth, string $opportunityId, string $title): ?string
    {
        $escapedOpportunityId = $this->soqlEscape($opportunityId);
        $escapedTitle = $this->soqlEscape($title);
        $result = $this->soqlQuery(
            $auth,
            "SELECT ContentDocumentId FROM ContentDocumentLink WHERE LinkedEntityId = '{$escapedOpportunityId}' AND ContentDocument.Title = '{$escapedTitle}' ORDER BY SystemModstamp DESC LIMIT 1",
        );

        return ($result['records'] ?? [])[0]['ContentDocumentId'] ?? null;
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     */
    private function findContentDocumentIdForVersion(array $auth, string $contentVersionId): ?string
    {
        $escapedContentVersionId = $this->soqlEscape($contentVersionId);
        $result = $this->soqlQuery(
            $auth,
            "SELECT ContentDocumentId FROM ContentVersion WHERE Id = '{$escapedContentVersionId}' LIMIT 1",
        );

        return ($result['records'] ?? [])[0]['ContentDocumentId'] ?? null;
    }

    /**
     * Fetch Opportunity records for the Artisan interrogator command.
     *
     * @return array{success: bool, records?: array<int, mixed>, status?: int, errors?: mixed}
     */
    public function fetchProjects(): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'status' => 0, 'errors' => ['Authentication failed']];
        }

        $result = $this->soqlQuery(
            $auth,
            'SELECT Id, Name, StageName, CloseDate FROM Opportunity LIMIT 25',
        );

        if ($result === null) {
            return ['success' => false, 'status' => 0, 'errors' => ['Query failed']];
        }

        return ['success' => true, 'records' => $result['records'] ?? []];
    }

    /**
     * Describe the Opportunity object and fetch all fields dynamically.
     *
     * @return array{success: bool, records?: array<int, mixed>, status?: int, errors?: mixed}
     */
    public function fetchAllOpportunityFields(int $limit = 25): array
    {
        return $this->fetchObjectSampleFields('Opportunity', $limit);
    }

    /**
     * Describe a Salesforce object and fetch sample records with every readable field.
     *
     * @return array{success: bool, object: string, records?: array<int, array<string, mixed>>, skipped_fields?: array<int, string>, status?: int, errors?: mixed}
     */
    public function fetchObjectSampleFields(string $object, int $limit = 1): array
    {
        $object = trim($object);

        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]*(__c)?$/', $object)) {
            return [
                'success' => false,
                'object' => $object,
                'status' => 0,
                'errors' => ['Invalid Salesforce object API name'],
            ];
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'object' => $object, 'status' => 0, 'errors' => ['Authentication failed']];
        }

        $fieldNames = $this->describeFieldNames($auth, $object);

        if ($fieldNames === null) {
            return ['success' => false, 'object' => $object, 'status' => 0, 'errors' => ['Describe failed']];
        }

        if ($fieldNames === []) {
            return ['success' => false, 'object' => $object, 'status' => 0, 'errors' => ['No fields returned from describe']];
        }

        $recordIds = $this->fetchSampleRecordIds($auth, $object, max(1, min(25, $limit)));

        if ($recordIds === []) {
            return ['success' => true, 'object' => $object, 'records' => [], 'skipped_fields' => []];
        }

        $recordsById = collect($recordIds)
            ->mapWithKeys(fn (string $recordId): array => [$recordId => ['Id' => $recordId]])
            ->all();
        $skippedFields = [];

        foreach (array_chunk($fieldNames, 75) as $fieldChunk) {
            $this->fetchObjectFieldChunk($auth, $object, $recordIds, $fieldChunk, $recordsById, $skippedFields);
        }

        return [
            'success' => true,
            'object' => $object,
            'records' => array_values($recordsById),
            'skipped_fields' => array_values(array_unique($skippedFields)),
        ];
    }

    /**
     * @return array{success: bool, records: array<int, array<string, mixed>>, errors?: array<int, string>}
     */
    public function fetchPublicCalendars(int $limit = 100): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'records' => [], 'errors' => ['Authentication failed']];
        }

        $limit = max(1, min(200, $limit));
        $result = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, Type FROM Calendar WHERE Type = 'Public' ORDER BY Name ASC LIMIT {$limit}",
        );

        if ($result === null) {
            return ['success' => false, 'records' => [], 'errors' => ['Calendar query failed']];
        }

        return ['success' => true, 'records' => $result['records'] ?? []];
    }

    /**
     * @return array{success: bool, records: array<int, array<string, mixed>>, errors?: array<int, string>}
     */
    public function fetchCalendarBookings(
        string $calendarId,
        string $from,
        ?string $to = null,
        int $limit = 100,
    ): array {
        if (! preg_match('/^[A-Za-z0-9]{15,18}$/', $calendarId)) {
            return ['success' => false, 'records' => [], 'errors' => ['Invalid Salesforce Calendar ID']];
        }

        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'records' => [], 'errors' => ['Authentication failed']];
        }

        $limit = max(1, min(200, $limit));
        $filters = [
            "OwnerId = '".$this->soqlEscape($calendarId)."'",
            "EndDateTime >= {$from}",
        ];

        if (filled($to)) {
            $filters[] = "StartDateTime < {$to}";
        }

        $fieldSets = [
            ['Id', 'Subject', 'Type', 'StartDateTime', 'EndDateTime', 'IsAllDayEvent', 'Location', 'OwnerId', 'Owner.Name', 'CreatedBy.Name'],
            ['Id', 'Subject', 'Type', 'StartDateTime', 'EndDateTime', 'IsAllDayEvent', 'Location', 'OwnerId'],
            ['Id', 'Subject', 'StartDateTime', 'EndDateTime', 'IsAllDayEvent', 'Location', 'OwnerId'],
            ['Id', 'Subject', 'StartDateTime', 'EndDateTime', 'IsAllDayEvent', 'OwnerId'],
        ];
        $result = null;
        $fallbackLevel = null;

        foreach ($fieldSets as $index => $fields) {
            $result = $this->soqlQuery(
                $auth,
                'SELECT '.implode(', ', $fields).' FROM Event WHERE '.implode(' AND ', $filters)." ORDER BY StartDateTime ASC LIMIT {$limit}",
                logFailure: $index === array_key_last($fieldSets),
            );

            if ($result !== null) {
                $fallbackLevel = $index;

                break;
            }
        }

        if ($result === null) {
            return ['success' => false, 'records' => [], 'errors' => ['Calendar booking query failed']];
        }

        if ($fallbackLevel > 0) {
            Log::warning('Salesforce calendar bookings loaded without some optional fields.', [
                'fallback_level' => $fallbackLevel,
                'calendar_id' => $calendarId,
            ]);
        }

        return ['success' => true, 'records' => $result['records'] ?? []];
    }

    /**
     * @return array{success: bool, options: array<string, string>, updateable: array<string, bool>, createable: array<string, bool>, errors?: array<int, string>}
     */
    public function fetchEventTypeOptions(): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'options' => [], 'updateable' => [], 'createable' => [], 'errors' => ['Authentication failed']];
        }

        $describe = $this->eventDescribeUsingAuth($auth);

        if ($describe === null) {
            return ['success' => false, 'options' => [], 'updateable' => [], 'createable' => [], 'errors' => ['Could not load Salesforce event field permissions']];
        }

        $fields = collect($describe['fields'] ?? []);
        $typeField = $fields
            ->first(fn (mixed $field): bool => is_array($field) && ($field['name'] ?? null) === 'Type');

        $options = collect(is_array($typeField) ? ($typeField['picklistValues'] ?? []) : [])
            ->filter(fn (mixed $option): bool => is_array($option) && ($option['active'] ?? false) && filled($option['value'] ?? null))
            ->mapWithKeys(fn (array $option): array => [
                (string) $option['value'] => filled($option['label'] ?? null)
                    ? (string) $option['label']
                    : (string) $option['value'],
            ])
            ->all();
        $updateable = $fields
            ->filter(fn (mixed $field): bool => is_array($field) && in_array($field['name'] ?? null, self::CALENDAR_EDITABLE_FIELDS, true))
            ->mapWithKeys(fn (array $field): array => [(string) $field['name'] => (bool) ($field['updateable'] ?? false)])
            ->all();
        $createable = $fields
            ->filter(fn (mixed $field): bool => is_array($field) && in_array($field['name'] ?? null, self::CALENDAR_CREATEABLE_FIELDS, true))
            ->mapWithKeys(fn (array $field): array => [(string) $field['name'] => (bool) ($field['createable'] ?? false)])
            ->all();

        return ['success' => true, 'options' => $options, 'updateable' => $updateable, 'createable' => $createable];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{success: bool, eventId?: string, message?: string}
     */
    public function createCalendarBooking(string $calendarId, array $attributes): array
    {
        if (app(SalesforcePushControl::class)->disabled()) {
            return ['success' => false, 'message' => 'Salesforce pushes are currently paused. The event has not been created.'];
        }

        if (! preg_match('/^[A-Za-z0-9]{15,18}$/', $calendarId)) {
            return ['success' => false, 'message' => 'The configured Salesforce calendar is invalid.'];
        }

        $payload = array_intersect_key($attributes, array_flip(self::CALENDAR_EDITABLE_FIELDS));
        $requiredFields = ['Subject', 'StartDateTime', 'EndDateTime', 'IsAllDayEvent'];

        if (blank($payload['Subject'] ?? null) || collect($requiredFields)->contains(fn (string $field): bool => ! array_key_exists($field, $payload))) {
            return ['success' => false, 'message' => 'The event subject, dates, and times are required.'];
        }

        $payload['OwnerId'] = $calendarId;

        try {
            $auth = $this->authenticate();

            if ($auth === null) {
                return ['success' => false, 'message' => 'Salesforce authentication failed. The event has not been created.'];
            }

            $escapedCalendarId = $this->soqlEscape($calendarId);
            $calendar = $this->soqlQuery(
                $auth,
                "SELECT Id FROM Calendar WHERE Id = '{$escapedCalendarId}' AND Type = 'Public' LIMIT 1",
            );

            if ($calendar === null || empty($calendar['records'])) {
                return [
                    'success' => false,
                    'message' => 'The configured Salesforce public calendar could not be found or accessed. The event has not been created.',
                ];
            }

            $describe = $this->eventDescribeUsingAuth($auth);

            if ($describe !== null) {
                $createable = collect($describe['fields'] ?? [])
                    ->filter(fn (mixed $field): bool => is_array($field) && array_key_exists((string) ($field['name'] ?? ''), $payload))
                    ->mapWithKeys(fn (array $field): array => [(string) $field['name'] => (bool) ($field['createable'] ?? false)])
                    ->all();
                $blockedFields = collect(array_keys($payload))
                    ->reject(fn (string $field): bool => $createable[$field] ?? false)
                    ->values()
                    ->all();

                if ($blockedFields !== []) {
                    $blockedLabels = array_map($this->calendarEventFieldLabel(...), $blockedFields);

                    return [
                        'success' => false,
                        'message' => 'Salesforce does not permit event creation with: '.implode(', ', $blockedLabels).'.',
                    ];
                }
            }

            $response = $this->request(retryTransientFailures: false)
                ->withToken($auth['token'])
                ->acceptJson()
                ->post("{$auth['instanceUrl']}/services/data/".self::API_VERSION.'/sobjects/Event', $payload);

            if ($response->failed()) {
                Log::error('Salesforce calendar event creation failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'calendar_id' => $calendarId,
                ]);

                return ['success' => false, 'message' => $this->calendarEventCreationErrorMessage($response->json())];
            }

            return ['success' => true, 'eventId' => (string) $response->json('id')];
        } catch (Throwable $exception) {
            Log::error('Salesforce calendar event creation request failed', [
                'calendar_id' => $calendarId,
                'exception' => $exception,
            ]);

            return ['success' => false, 'message' => 'Salesforce could not be reached. The event has not been created.'];
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{success: bool, eventId?: string, message?: string}
     */
    public function updateCalendarBooking(string $calendarId, string $eventId, array $attributes): array
    {
        if (app(SalesforcePushControl::class)->disabled()) {
            return ['success' => false, 'message' => 'Salesforce pushes are currently paused.'];
        }

        if (! preg_match('/^[A-Za-z0-9]{15,18}$/', $calendarId) || ! preg_match('/^[A-Za-z0-9]{15,18}$/', $eventId)) {
            return ['success' => false, 'message' => 'Invalid Salesforce calendar or event ID.'];
        }

        try {
            return $this->performCalendarBookingUpdate($calendarId, $eventId, $attributes);
        } catch (Throwable $exception) {
            Log::error('Salesforce calendar event update request failed', [
                'calendar_id' => $calendarId,
                'event_id' => $eventId,
                'exception' => $exception,
            ]);

            return ['success' => false, 'message' => 'Salesforce could not be reached. The event has not been updated.'];
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{success: bool, eventId?: string, message?: string}
     */
    private function performCalendarBookingUpdate(string $calendarId, string $eventId, array $attributes): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return ['success' => false, 'message' => 'Salesforce authentication failed.'];
        }

        $escapedCalendarId = $this->soqlEscape($calendarId);
        $escapedEventId = $this->soqlEscape($eventId);
        $event = $this->soqlQuery(
            $auth,
            "SELECT Id FROM Event WHERE Id = '{$escapedEventId}' AND OwnerId = '{$escapedCalendarId}' LIMIT 1",
        );

        if ($event === null || empty($event['records'])) {
            return ['success' => false, 'message' => 'The event was not found on the configured Salesforce calendar.'];
        }

        $payload = array_intersect_key($attributes, array_flip(self::CALENDAR_EDITABLE_FIELDS));

        if ($payload === []) {
            return ['success' => false, 'message' => 'No supported event changes were supplied.'];
        }

        $describe = $this->eventDescribeUsingAuth($auth);

        if ($describe !== null) {
            $updateable = collect($describe['fields'] ?? [])
                ->filter(fn (mixed $field): bool => is_array($field) && array_key_exists((string) ($field['name'] ?? ''), $payload))
                ->mapWithKeys(fn (array $field): array => [(string) $field['name'] => (bool) ($field['updateable'] ?? false)])
                ->all();
            $blockedFields = collect(array_keys($payload))
                ->reject(fn (string $field): bool => $updateable[$field] ?? false)
                ->values()
                ->all();

            if ($blockedFields !== []) {
                $blockedLabels = array_map($this->calendarEventFieldLabel(...), $blockedFields);

                return [
                    'success' => false,
                    'message' => 'Salesforce does not permit updates to: '.implode(', ', $blockedLabels).'.',
                ];
            }
        }

        $response = $this->request(retryTransientFailures: false)
            ->withToken($auth['token'])
            ->acceptJson()
            ->patch("{$auth['instanceUrl']}/services/data/".self::API_VERSION."/sobjects/Event/{$eventId}", $payload);

        if ($response->failed()) {
            Log::error('Salesforce calendar event update failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'calendar_id' => $calendarId,
                'event_id' => $eventId,
            ]);

            return ['success' => false, 'message' => $this->calendarEventUpdateErrorMessage($response->json())];
        }

        return ['success' => true, 'eventId' => $eventId];
    }

    /**
     * @return array{success: bool, eventId?: string, message?: string}
     */
    public function deleteCalendarBooking(string $calendarId, string $eventId): array
    {
        if (app(SalesforcePushControl::class)->disabled()) {
            return ['success' => false, 'message' => 'Salesforce pushes are currently paused. The event has not been removed.'];
        }

        if (! preg_match('/^[A-Za-z0-9]{15,18}$/', $calendarId) || ! preg_match('/^[A-Za-z0-9]{15,18}$/', $eventId)) {
            return ['success' => false, 'message' => 'The selected Salesforce calendar event is invalid.'];
        }

        try {
            $auth = $this->authenticate();

            if ($auth === null) {
                return ['success' => false, 'message' => 'Salesforce authentication failed. The event has not been removed.'];
            }

            $escapedCalendarId = $this->soqlEscape($calendarId);
            $escapedEventId = $this->soqlEscape($eventId);
            $event = $this->soqlQuery(
                $auth,
                "SELECT Id FROM Event WHERE Id = '{$escapedEventId}' AND OwnerId = '{$escapedCalendarId}' LIMIT 1",
            );

            if ($event === null || empty($event['records'])) {
                return [
                    'success' => false,
                    'message' => 'The event was not found on the configured Salesforce calendar, or Salesforce did not allow it to be read. It has not been removed.',
                ];
            }

            $response = $this->request(retryTransientFailures: false)
                ->withToken($auth['token'])
                ->acceptJson()
                ->delete("{$auth['instanceUrl']}/services/data/".self::API_VERSION."/sobjects/Event/{$eventId}");

            if ($response->successful()) {
                return ['success' => true, 'eventId' => $eventId];
            }

            $errors = $response->json();

            if ($this->salesforceErrorCode($errors) === 'ENTITY_IS_DELETED') {
                return ['success' => true, 'eventId' => $eventId];
            }

            Log::error('Salesforce calendar event deletion failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'calendar_id' => $calendarId,
                'event_id' => $eventId,
            ]);

            return ['success' => false, 'message' => $this->calendarEventDeletionErrorMessage($errors)];
        } catch (Throwable $exception) {
            Log::error('Salesforce calendar event deletion request failed', [
                'calendar_id' => $calendarId,
                'event_id' => $eventId,
                'exception' => $exception,
            ]);

            return ['success' => false, 'message' => 'Salesforce could not be reached. The event has not been removed.'];
        }
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<string, mixed>|null
     */
    private function eventDescribeUsingAuth(array $auth): ?array
    {
        $cacheKey = 'salesforce.event-describe.'.hash('sha256', implode('|', [
            $auth['instanceUrl'],
            (string) app(SalesforceEnvironment::class)->get('client_id'),
            (string) app(SalesforceEnvironment::class)->get('jwt_subject'),
        ]));
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->request()
                ->withToken($auth['token'])
                ->acceptJson()
                ->get("{$auth['instanceUrl']}/services/data/".self::API_VERSION.'/sobjects/Event/describe');
        } catch (Throwable $exception) {
            Log::warning('Salesforce Event describe request failed; calendar will use conservative fallbacks.', [
                'exception' => $exception,
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('Salesforce Event describe failed; calendar will use conservative fallbacks.', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $describe = $response->json();

        if (! is_array($describe)) {
            return null;
        }

        Cache::put($cacheKey, $describe, now()->addMinutes(10));

        return $describe;
    }

    private function calendarEventUpdateErrorMessage(mixed $errors): string
    {
        $error = is_array($errors) && is_array($errors[0] ?? null) ? $errors[0] : [];
        $errorCode = (string) ($error['errorCode'] ?? '');

        return match ($errorCode) {
            'INSUFFICIENT_ACCESS_OR_READONLY',
            'INVALID_CROSS_REFERENCE_KEY' => 'Salesforce does not permit the integration user to update this event.',
            'INVALID_FIELD',
            'INVALID_FIELD_FOR_INSERT_UPDATE' => 'Salesforce does not permit one or more of the changed event fields to be updated.',
            'FIELD_INTEGRITY_EXCEPTION' => 'Salesforce rejected the event dates or times. Check that the end is after the start.',
            'ENTITY_IS_DELETED' => 'This Salesforce event no longer exists.',
            default => $this->salesforceErrorMessage($errors, 'Salesforce calendar event update failed'),
        };
    }

    private function calendarEventCreationErrorMessage(mixed $errors): string
    {
        return match ($this->salesforceErrorCode($errors)) {
            'INSUFFICIENT_ACCESS_OR_READONLY',
            'INVALID_CROSS_REFERENCE_KEY' => 'Salesforce does not permit the integration user to create events on this calendar.',
            'INVALID_FIELD',
            'INVALID_FIELD_FOR_INSERT_UPDATE' => 'Salesforce does not permit one or more event fields to be set during creation.',
            'FIELD_INTEGRITY_EXCEPTION',
            'REQUIRED_FIELD_MISSING' => 'Salesforce rejected the event details. Check the subject, dates, and times.',
            default => 'Salesforce could not create this event. The event has not been created.',
        };
    }

    private function calendarEventDeletionErrorMessage(mixed $errors): string
    {
        return match ($this->salesforceErrorCode($errors)) {
            'INSUFFICIENT_ACCESS_OR_READONLY',
            'INVALID_CROSS_REFERENCE_KEY',
            'DELETE_FAILED' => 'Salesforce does not permit the integration user to remove this event. The event has not been removed.',
            default => 'Salesforce could not remove this event. The event has not been removed.',
        };
    }

    private function salesforceErrorCode(mixed $errors): string
    {
        return is_array($errors) && is_array($errors[0] ?? null)
            ? (string) ($errors[0]['errorCode'] ?? '')
            : '';
    }

    private function calendarEventFieldLabel(string $field): string
    {
        return match ($field) {
            'Subject' => 'Subject',
            'Location' => 'Location',
            'Type' => 'Type',
            'StartDateTime' => 'Start date/time',
            'EndDateTime' => 'End date/time',
            'IsAllDayEvent' => 'All-day event',
            'OwnerId' => 'Calendar owner',
            default => $field,
        };
    }

    /**
     * Fetch the Account linked to an Opportunity.
     *
     * @return array<string, mixed>|null
     */
    public function getAccountForOpportunityId(string $opportunityId): ?array
    {
        $result = $this->fetchAccountForOpportunity($opportunityId);

        return $result['record'] ?? null;
    }

    /**
     * Fetch the Account linked to an Opportunity for CLI diagnostics.
     *
     * @return array{success: bool, opportunityId: string, accountId?: string, record?: array<string, mixed>, status?: int, errors?: mixed}
     */
    public function fetchAccountForOpportunity(string $opportunityId): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'status' => 0,
                'errors' => ['Authentication failed'],
            ];
        }

        $accountId = $this->findAccountIdForOpportunityUsingAuth($auth, $opportunityId);

        if (blank($accountId)) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'status' => 0,
                'errors' => ['No Account lookup was found on the Opportunity'],
            ];
        }

        $account = $this->fetchAllAccountFieldsUsingAuth($auth, $accountId);

        if ($account === null) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'accountId' => $accountId,
                'status' => 0,
                'errors' => ['Account query failed'],
            ];
        }

        return [
            'success' => true,
            'opportunityId' => $opportunityId,
            'accountId' => $accountId,
            'record' => $account,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchAccountById(string $accountId): ?array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return null;
        }

        return $this->fetchAllAccountFieldsUsingAuth($auth, $accountId);
    }

    /**
     * Fetch all available fields for the Owner and Created By users linked to an Opportunity.
     *
     * @return array{success: bool, opportunityId: string, records?: array<int, array<string, mixed>>, status?: int, errors?: mixed}
     */
    public function fetchUsersForOpportunity(string $opportunityId): array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'status' => 0,
                'errors' => ['Authentication failed'],
            ];
        }

        $escapedOpportunityId = $this->soqlEscape($opportunityId);
        $opportunityResult = $this->soqlQuery(
            $auth,
            "SELECT Id, OwnerId, CreatedById FROM Opportunity WHERE Id = '{$escapedOpportunityId}' LIMIT 1",
        );
        $opportunity = ($opportunityResult['records'] ?? [])[0] ?? null;

        if ($opportunity === null) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'status' => 0,
                'errors' => ['Opportunity was not found or its User links could not be read'],
            ];
        }

        $relationshipsByUserId = collect([
            'Owner' => $opportunity['OwnerId'] ?? null,
            'CreatedBy' => $opportunity['CreatedById'] ?? null,
        ])
            ->filter(fn (mixed $userId): bool => filled($userId))
            ->groupBy(fn (mixed $userId): string => (string) $userId, preserveKeys: true)
            ->map(fn ($relationships): array => $relationships->keys()->all());

        if ($relationshipsByUserId->isEmpty()) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'status' => 0,
                'errors' => ['No OwnerId or CreatedById was found on the Opportunity'],
            ];
        }

        $records = $this->fetchAllUserFieldsUsingAuth($auth, $relationshipsByUserId->keys()->all());

        if ($records === null) {
            return [
                'success' => false,
                'opportunityId' => $opportunityId,
                'status' => 0,
                'errors' => ['User describe or query failed'],
            ];
        }

        return [
            'success' => true,
            'opportunityId' => $opportunityId,
            'records' => collect($records)
                ->map(function (array $record) use ($relationshipsByUserId): array {
                    $record['_OpportunityRelationships'] = $relationshipsByUserId->get((string) ($record['Id'] ?? ''), []);

                    return $record;
                })
                ->all(),
        ];
    }

    /**
     * Fetch the details of the User referenced by Opportunity.OwnerId.
     *
     * @return array{id: string, name: string|null, first_name: string|null, last_name: string|null, email: string|null, title: string|null, mobile_phone: string|null}|null
     */
    public function getOpportunityOwner(string $opportunityId): ?array
    {
        $auth = $this->authenticate();

        if ($auth === null) {
            return null;
        }

        $escapedOpportunityId = $this->soqlEscape($opportunityId);
        $opportunityResult = $this->soqlQuery(
            $auth,
            "SELECT Id, OwnerId FROM Opportunity WHERE Id = '{$escapedOpportunityId}' LIMIT 1",
        );
        $ownerId = ($opportunityResult['records'] ?? [])[0]['OwnerId'] ?? null;

        if (blank($ownerId)) {
            return null;
        }

        $escapedOwnerId = $this->soqlEscape((string) $ownerId);
        $userResult = $this->soqlQuery(
            $auth,
            "SELECT Id, Name, FirstName, LastName, Email, Title, MobilePhone FROM User WHERE Id = '{$escapedOwnerId}' LIMIT 1",
        );

        if ($userResult === null) {
            $userResult = $this->soqlQuery(
                $auth,
                "SELECT Id, Name, Email FROM User WHERE Id = '{$escapedOwnerId}' LIMIT 1",
            );
        }

        $user = ($userResult['records'] ?? [])[0] ?? null;

        if ($user === null) {
            return null;
        }

        return [
            'id' => (string) ($user['Id'] ?? $ownerId),
            'name' => filled($user['Name'] ?? null) ? (string) $user['Name'] : null,
            'first_name' => filled($user['FirstName'] ?? null) ? (string) $user['FirstName'] : null,
            'last_name' => filled($user['LastName'] ?? null) ? (string) $user['LastName'] : null,
            'email' => filled($user['Email'] ?? null)
                ? str_replace('.invalid', '', (string) $user['Email'])
                : null,
            'title' => filled($user['Title'] ?? null) ? (string) $user['Title'] : null,
            'mobile_phone' => filled($user['MobilePhone'] ?? null) ? (string) $user['MobilePhone'] : null,
        ];
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     */
    private function findAccountIdForOpportunityUsingAuth(array $auth, string $opportunityId): ?string
    {
        $escapedOpportunityId = $this->soqlEscape($opportunityId);

        foreach ([
            ['AccountId', 'End_Client_ID__c'],
            ['AccountId'],
            ['End_Client_ID__c'],
        ] as $fields) {
            $result = $this->soqlQuery(
                $auth,
                'SELECT Id, '.implode(', ', $fields)." FROM Opportunity WHERE Id = '{$escapedOpportunityId}' LIMIT 1",
            );

            $record = ($result['records'] ?? [])[0] ?? null;

            if ($record === null) {
                continue;
            }

            foreach (['AccountId', 'End_Client_ID__c'] as $field) {
                if (filled($record[$field] ?? null)) {
                    return (string) $record[$field];
                }
            }
        }

        return null;
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<string, mixed>|null
     */
    private function fetchAllAccountFieldsUsingAuth(array $auth, string $accountId): ?array
    {
        $fieldNames = array_column($this->describeObjectUsingAuth($auth, 'Account')['fields'] ?? [], 'name');

        if (empty($fieldNames)) {
            return null;
        }

        $escapedAccountId = $this->soqlEscape($accountId);
        $result = $this->soqlQuery(
            $auth,
            'SELECT '.implode(', ', $fieldNames)." FROM Account WHERE Id = '{$escapedAccountId}' LIMIT 1",
        );

        return ($result['records'] ?? [])[0] ?? null;
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @param  array<int, string>  $userIds
     * @return array<int, array<string, mixed>>|null
     */
    private function fetchAllUserFieldsUsingAuth(array $auth, array $userIds): ?array
    {
        $fieldNames = array_column($this->describeObjectUsingAuth($auth, 'User')['fields'] ?? [], 'name');

        if (empty($fieldNames)) {
            return null;
        }

        $escapedUserIds = collect($userIds)
            ->map(fn (string $userId): string => "'{$this->soqlEscape($userId)}'")
            ->implode(', ');
        $result = $this->soqlQuery(
            $auth,
            'SELECT '.implode(', ', $fieldNames)." FROM User WHERE Id IN ({$escapedUserIds})",
        );

        return $result['records'] ?? null;
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<int, string>|null
     */
    private function describeFieldNames(array $auth, string $object): ?array
    {
        $describe = $this->describeObjectUsingAuth($auth, $object);

        if ($describe === null) {
            return null;
        }

        return collect($describe['fields'] ?? [])
            ->pluck('name')
            ->filter(fn (mixed $field): bool => is_string($field) && filled($field))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<string, mixed>|null
     */
    private function describeObjectUsingAuth(array $auth, string $object): ?array
    {
        try {
            $response = $this->request()
                ->withToken($auth['token'])
                ->acceptJson()
                ->get("{$auth['instanceUrl']}/services/data/".self::API_VERSION."/sobjects/{$object}/describe");
        } catch (Throwable $exception) {
            Log::error('Salesforce object describe request failed', [
                'object' => $object,
                'exception' => $exception,
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::error('Salesforce object describe failed', [
                'object' => $object,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : null;
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @return array<int, string>
     */
    private function fetchSampleRecordIds(array $auth, string $object, int $limit): array
    {
        $result = $this->soqlQuery($auth, "SELECT Id FROM {$object} ORDER BY CreatedDate DESC LIMIT {$limit}")
            ?? $this->soqlQuery($auth, "SELECT Id FROM {$object} LIMIT {$limit}");

        return collect($result['records'] ?? [])
            ->pluck('Id')
            ->filter(fn (mixed $id): bool => is_string($id) && filled($id))
            ->values()
            ->all();
    }

    /**
     * @param  array{token: string, instanceUrl: string}  $auth
     * @param  array<int, string>  $recordIds
     * @param  array<int, string>  $fieldNames
     * @param  array<string, array<string, mixed>>  $recordsById
     * @param  array<int, string>  $skippedFields
     */
    private function fetchObjectFieldChunk(
        array $auth,
        string $object,
        array $recordIds,
        array $fieldNames,
        array &$recordsById,
        array &$skippedFields,
    ): void {
        if ($fieldNames === []) {
            return;
        }

        $idList = collect($recordIds)
            ->map(fn (string $id): string => "'{$this->soqlEscape($id)}'")
            ->implode(', ');

        $selectedFields = collect(['Id', ...$fieldNames])->unique()->values()->all();
        $result = $this->soqlQuery(
            $auth,
            'SELECT '.implode(', ', $selectedFields)." FROM {$object} WHERE Id IN ({$idList})",
        );

        if ($result !== null) {
            foreach ($result['records'] ?? [] as $record) {
                $recordId = (string) ($record['Id'] ?? '');

                if (filled($recordId)) {
                    $recordsById[$recordId] = array_replace($recordsById[$recordId] ?? ['Id' => $recordId], $record);
                }
            }

            return;
        }

        if (count($fieldNames) === 1) {
            $skippedFields[] = $fieldNames[0];

            return;
        }

        foreach (array_chunk($fieldNames, max(1, intdiv(count($fieldNames), 2))) as $smallerChunk) {
            $this->fetchObjectFieldChunk($auth, $object, $recordIds, $smallerChunk, $recordsById, $skippedFields);
        }
    }
}
