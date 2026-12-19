<?php

namespace Database\Seeders;

use App\Services\Tenancy\TenantPolicyConfigurationException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use JsonException;

class LaborLawPolicySeeder extends Seeder
{
    private const POLICY_FIELDS = [
        'max_weekly_hours',
        'max_daily_diurnal_hours',
        'max_daily_nocturnal_hours',
        'max_daily_mixed_hours',
        'mandatory_rest_days_per_week',
        'max_overtime_hours_per_day',
        'max_overtime_days_per_week',
        'max_overtime_double_hours_per_week',
    ];

    public function run(): void
    {
        $policies = [
            [
                'code' => 'LFT_MX_2026',
                'name' => 'LFT Mexico 2026 (base de ejemplo)',
                'effective_from' => '2026-01-01',
                'effective_to' => '2026-12-31',
                'config_key' => 'tenancy.labor_policies.2026',
                'environment_key' => 'LFT_MX_2026_POLICY_JSON',
                'notes' => 'Valores de ejemplo parametrizables. Validar con asesor laboral antes de usar en nomina.',
            ],
            [
                'code' => 'LFT_MX_2027',
                'name' => 'LFT Mexico 2027 (valores parametrizables)',
                'effective_from' => '2027-01-01',
                'effective_to' => null,
                'config_key' => 'tenancy.labor_policies.2027',
                'environment_key' => 'LFT_MX_2027_POLICY_JSON',
                'notes' => 'Valores ilustrativos parametrizables; ajustar con el decreto final y validacion del cliente/contador.',
            ],
        ];

        $configuredPolicies = array_filter(
            $policies,
            fn (array $policy): bool => is_string(config($policy['config_key']))
                && trim(config($policy['config_key'])) !== '',
        );

        if ($configuredPolicies === []) {
            $this->command?->warn('Se omite la siembra LFT; se configurará cuando la política laboral esté aprobada.');

            return;
        }

        $preparedPolicies = [];

        foreach ($policies as $policy) {
            $values = $this->policyValues($policy['config_key'], $policy['environment_key']);
            unset($policy['config_key'], $policy['environment_key']);

            $preparedPolicies[] = [$policy, $values];
        }

        foreach ($preparedPolicies as [$policy, $values]) {
            DB::table('labor_law_policies')->insertOrIgnore([
                ...$policy,
                ...$values,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @return array<string, int|float>
     */
    private function policyValues(string $configKey, string $environmentKey): array
    {
        $json = config($configKey);

        if (! is_string($json) || trim($json) === '') {
            throw new TenantPolicyConfigurationException("Falta configurar {$environmentKey} con todos los límites laborales aprobados antes de sembrar.");
        }

        try {
            $values = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new TenantPolicyConfigurationException("{$environmentKey} debe contener JSON válido.", previous: $exception);
        }

        if (! is_array($values)) {
            throw new TenantPolicyConfigurationException("{$environmentKey} debe contener un objeto JSON.");
        }

        $missingFields = array_diff(self::POLICY_FIELDS, array_keys($values));
        $unknownFields = array_diff(array_keys($values), self::POLICY_FIELDS);

        if ($missingFields !== [] || $unknownFields !== []) {
            throw new TenantPolicyConfigurationException("{$environmentKey} debe contener exactamente: ".implode(', ', self::POLICY_FIELDS).'.');
        }

        foreach (self::POLICY_FIELDS as $field) {
            if (! is_int($values[$field]) && ! is_float($values[$field])) {
                throw new TenantPolicyConfigurationException("{$environmentKey}.{$field} debe ser un número no negativo.");
            }

            if ($values[$field] < 0) {
                throw new TenantPolicyConfigurationException("{$environmentKey}.{$field} debe ser un número no negativo.");
            }
        }

        foreach (['mandatory_rest_days_per_week', 'max_overtime_days_per_week'] as $field) {
            if (! is_int($values[$field])) {
                throw new TenantPolicyConfigurationException("{$environmentKey}.{$field} debe ser un entero.");
            }
        }

        return $values;
    }
}
