<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoHubDriver\Auth;

use Anibalealvarezs\ApiDriverCore\Auth\BaseAuthProvider;
use Anibalealvarezs\ApiDriverCore\Interfaces\MultiAccountAuthProviderInterface;
use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use Exception;

class KlaviyoAuthProvider extends BaseAuthProvider implements MultiAccountAuthProviderInterface
{
    private string $activeAccountId = '';

    public function __construct(array|string $configOrPath = '')
    {
        if (is_array($configOrPath)) {
            $configOrPath = $configOrPath['token_path']
                ?? $_ENV['KLAVIYO_TOKEN_PATH']
                ?? getenv('KLAVIYO_TOKEN_PATH')
                ?: (getcwd() . '/storage/tokens/klaviyo_tokens.json');
        } elseif ($configOrPath === '') {
            $configOrPath = $_ENV['KLAVIYO_TOKEN_PATH']
                ?? getenv('KLAVIYO_TOKEN_PATH')
                ?: (getcwd() . '/storage/tokens/klaviyo_tokens.json');
        }

        parent::__construct($configOrPath);
    }

    public function setActiveAccountId(string $accountId): self
    {
        $this->activeAccountId = $accountId;
        return $this;
    }

    public function getActiveAccountId(): string
    {
        if ($this->activeAccountId !== '') {
            return $this->activeAccountId;
        }

        $accounts = $this->getAccounts();
        foreach ($accounts as $id => $acc) {
            if (!empty($acc['is_valid'])) {
                return (string) $id;
            }
        }

        if ($accounts !== []) {
            return (string) array_key_first($accounts);
        }

        return '';
    }

    /**
     * @return array<string, array{account_id: string, name: ?string, is_valid: bool}>
     */
    public function getAccounts(): array
    {
        $this->normalizeAccounts();

        $accounts = is_array($this->data['accounts'] ?? null) ? $this->data['accounts'] : [];
        $result = [];

        foreach ($accounts as $id => $acc) {
            if (!is_array($acc)) {
                continue;
            }
            if ($id === 'default' && empty($acc['api_key']) && empty($acc['access_token'])) {
                continue;
            }

            $result[(string) $id] = [
                'account_id' => (string) $id,
                'name' => $acc['account_name'] ?? ($acc['name'] ?? null),
                'is_valid' => !empty($acc['api_key']) || !empty($acc['access_token']),
            ];
        }

        return $result;
    }

    /**
     * Unwraps any malformed/legacy nested accounts (e.g. accounts.default.accounts.* or legacy klaviyo_api_key)
     * into top-level accounts and purges empty default entries.
     */
    public function normalizeAccounts(): void
    {
        $modified = false;

        // Migrate legacy single-key shape into accounts.default
        $legacyKey = $this->data['klaviyo_auth']['access_token'] ?? $this->data['klaviyo_api_key'] ?? null;
        if (is_string($legacyKey) && trim($legacyKey) !== '' && empty($this->data['accounts'])) {
            $this->data['accounts'] = [
                'default' => [
                    'api_key' => trim($legacyKey),
                    'account_name' => 'Default Klaviyo Account',
                ],
            ];
            $modified = true;
        }

        if (!isset($this->data['accounts']) || !is_array($this->data['accounts'])) {
            if ($modified) {
                $this->save();
            }
            return;
        }

        if (isset($this->data['accounts']['default']['accounts']) && is_array($this->data['accounts']['default']['accounts'])) {
            foreach ($this->data['accounts']['default']['accounts'] as $subId => $subAcc) {
                if (is_array($subAcc)) {
                    $this->data['accounts'][(string) $subId] = $subAcc;
                    $modified = true;
                }
            }
            unset($this->data['accounts']['default']);
            $modified = true;
        }

        if (isset($this->data['accounts']['default']) && is_array($this->data['accounts']['default'])) {
            $def = $this->data['accounts']['default'];
            if (empty($def['api_key']) && empty($def['access_token']) && count($this->data['accounts']) > 1) {
                unset($this->data['accounts']['default']);
                $modified = true;
            }
        }

        if ($modified) {
            $this->save();
        }
    }

    public function getCredentialsForAccount(string $accountId): ?array
    {
        $this->normalizeAccounts();

        $creds = $this->data['accounts'][$accountId] ?? null;

        return is_array($creds) ? $creds : null;
    }

    public function storeAccountCredentials(string $accountId, array $credentials): void
    {
        if (!isset($this->data['accounts']) || !is_array($this->data['accounts'])) {
            $this->data['accounts'] = [];
        }

        $this->data['accounts'][$accountId] = array_merge(
            is_array($this->data['accounts'][$accountId] ?? null) ? $this->data['accounts'][$accountId] : [],
            $credentials,
            ['updated_at' => date('Y-m-d H:i:s')]
        );

        $this->save();
    }

    public function removeAccountCredentials(string $accountId): void
    {
        if (isset($this->data['accounts'][$accountId])) {
            unset($this->data['accounts'][$accountId]);
            $this->save();
        }
    }

    public function getAccessToken(): string
    {
        $acc = $this->getCredentialsForAccount($this->getActiveAccountId());

        return (string) ($acc['api_key'] ?? ($acc['access_token'] ?? ''));
    }

    public function setAccessToken(string $token): void
    {
        $activeId = $this->getActiveAccountId() ?: 'default';
        $this->storeAccountCredentials($activeId, ['api_key' => $token]);
    }

    public function getUserId(): string
    {
        return $this->getActiveAccountId();
    }

    public function isValid(): bool
    {
        return $this->getAccessToken() !== '';
    }

    public function hasCredentials(): bool
    {
        return $this->getAccounts() !== [];
    }

    public function isExpired(): bool
    {
        return false;
    }

    public function refresh(): bool
    {
        return true;
    }

    public function getScopes(): array
    {
        return [];
    }

    public function updateCredentials(array $credentials): void
    {
        $accountId = (string) ($credentials['account_id'] ?? $this->getActiveAccountId() ?: 'default');
        $this->storeAccountCredentials($accountId, $credentials);
    }

    /**
     * Validates live connectivity for all configured accounts via GET /api/accounts.
     *
     * @param callable|null $apiFactory Optional fn(string $apiKey): KlaviyoApi for testing
     * @return array<string, array{valid: bool, status: string, account_id?: ?string, name?: ?string, detail?: string}>
     */
    public function validateAuthentication(?callable $apiFactory = null): array
    {
        $statusReport = [];
        foreach ($this->getAccounts() as $accountId => $accountDescriptor) {
            $credentials = $this->getCredentialsForAccount($accountId);
            $apiKey = (string) ($credentials['api_key'] ?? ($credentials['access_token'] ?? ''));

            if ($apiKey === '') {
                $statusReport[$accountId] = [
                    'valid' => false,
                    'status' => 'missing_credentials',
                ];
                continue;
            }

            try {
                $client = $apiFactory !== null ? $apiFactory($apiKey) : new KlaviyoApi($apiKey);
                $response = $client->getAccounts();
                $firstAccount = $response['data'][0] ?? null;
                $isValid = is_array($firstAccount) && !empty($firstAccount['id']);
                $statusReport[$accountId] = [
                    'valid' => $isValid,
                    'status' => $isValid ? 'connected' : 'unhealthy',
                    'account_id' => $isValid ? (string) $firstAccount['id'] : null,
                    'name' => $isValid
                        ? (string) ($firstAccount['attributes']['contact_information']['organization_name'] ?? $firstAccount['id'])
                        : null,
                ];
            } catch (Exception $e) {
                $statusReport[$accountId] = [
                    'valid' => false,
                    'status' => 'error',
                    'detail' => $e->getMessage(),
                ];
            }
        }

        return $statusReport;
    }
}
