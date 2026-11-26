<?php

namespace App\Services;

use App\Models\OrganizationSetting;

class TimeExceptionPolicy
{
    public const SETTING_KEY = 'time_exception_policy';

    public static function defaults(): array
    {
        return [
            'advance_notice' => '120',
            'custom_notice_hours' => 4,
            'emergency_skip_notice' => true,
            'monthly_limit' => '4',
            'custom_monthly_limit' => 4,
            'emergency_exempt_limit' => true,
            'request_types' => [
                ['name' => 'Medical emergency', 'emergency' => true],
                ['name' => 'Bereavement', 'emergency' => true],
                ['name' => 'Personal errand', 'emergency' => false],
            ],
            'emergency_filing_hours' => 24,
            'emergency_proof_days' => 3,
        ];
    }

    public static function get(int $organizationId): array
    {
        $setting = OrganizationSetting::where('organization_id', $organizationId)
            ->where('key', self::SETTING_KEY)
            ->first();

        $stored = $setting?->value;
        if (!is_array($stored)) {
            $stored = is_string($stored) ? (json_decode($stored, true) ?? []) : [];
        }

        return array_replace(self::defaults(), $stored);
    }

    public static function save(int $organizationId, array $policy): void
    {
        OrganizationSetting::updateOrCreate(
            ['organization_id' => $organizationId, 'key' => self::SETTING_KEY],
            ['type' => 'json', 'value' => $policy]
        );
    }
}
