<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SalesforceEnvironment
{
    private const SettingKey = 'salesforce_environment';

    private ?string $mode = null;

    public function current(): string
    {
        if ($this->mode !== null) {
            return $this->mode;
        }

        if (! Schema::hasTable('app_settings')) {
            return $this->mode = 'live';
        }

        $mode = AppSetting::query()->where('key', self::SettingKey)->first()?->value['mode'] ?? 'live';
        if (! in_array($mode, ['live', 'sandbox'], true)) {
            throw new InvalidArgumentException('Invalid Salesforce environment.');
        }

        return $this->mode = $mode;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if ($this->current() === 'sandbox' && ! in_array($key, ['timeout', 'connect_timeout', 'retry_attempts', 'retry_delay_ms'], true)) {
            return config('services.salesforce.sandbox.'.$key, $default);
        }

        return config('services.salesforce.'.$key, $default);
    }

    public function sandboxConfigured(): bool
    {
        $settings = config('services.salesforce.sandbox', []);
        $method = $settings['auth_method'] ?? 'client_credentials';

        if (blank($settings['url'] ?? null) || blank($settings['client_id'] ?? null)) {
            return false;
        }

        if (in_array($method, ['jwt', 'jwt_bearer'], true)) {
            return filled($settings['jwt_subject'] ?? null)
                && (filled($settings['jwt_private_key'] ?? null) || filled($settings['jwt_private_key_path'] ?? null));
        }

        return $method === 'client_credentials' && filled($settings['client_secret'] ?? null);
    }

    public function set(string $mode): void
    {
        if (! in_array($mode, ['live', 'sandbox'], true) || ($mode === 'sandbox' && ! $this->sandboxConfigured())) {
            throw new InvalidArgumentException('Salesforce Sandbox is not configured.');
        }

        AppSetting::query()->updateOrCreate(['key' => self::SettingKey], ['value' => ['mode' => $mode]]);
        $this->mode = $mode;
    }
}
