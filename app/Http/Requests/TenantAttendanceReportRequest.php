<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TenantAttendanceReportRequest
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $validated = null;

    public function __construct(private readonly Request $request) {}

    /**
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        if ($this->validated !== null) {
            return $this->validated;
        }

        $this->prepareForValidation();
        $validator = Validator::make($this->request->all(), $this->rules(), $this->messages());
        $validator->after(function ($validator): void {
            if ($validator->errors()->has('period')) {
                return;
            }

            $period = $this->request->input('period');
            $hasDateRange = $this->request->filled('date_from') && $this->request->filled('date_to');
            $hasIsoRestriction = $this->request->filled('iso_year');
            $hasFortnightRestriction = $this->request->filled('fortnight_year')
                && $this->request->filled('fortnight_month')
                && $this->request->filled('fortnight_half');

            if (
                ($period === 'range' && ! $hasDateRange)
                || ($period === 'iso_week' && ! $hasDateRange && ! $hasIsoRestriction)
                || ($period === 'fortnight' && ! $hasFortnightRestriction)
            ) {
                $validator->errors()->add('period', 'Selecciona una restricción temporal válida para el tipo de periodo.');
            }

            if (
                $this->request->input('iso_year') === null
                || $this->request->input('iso_week') === null
                || $validator->errors()->hasAny(['iso_year', 'iso_week'])
            ) {
                return;
            }

            $year = (int) $this->request->input('iso_year');
            $week = (int) $this->request->input('iso_week');
            $lastIsoWeek = CarbonImmutable::create($year, 12, 28)->isoWeeksInYear();

            if ($week > $lastIsoWeek) {
                $validator->errors()->add('iso_week', "El año ISO {$year} solo tiene {$lastIsoWeek} semanas.");
            }
        });

        return $this->validated = $validator->validate();
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'period' => ['required', Rule::in(['range', 'iso_week', 'fortnight'])],
            'date_from' => ['nullable', 'date_format:Y-m-d', 'required_with:date_to'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'required_with:date_from', 'after_or_equal:date_from'],
            'iso_year' => ['nullable', 'integer', 'between:2000,9999', 'required_with:iso_week'],
            'iso_week' => ['nullable', 'integer', 'between:1,53'],
            'fortnight_year' => ['nullable', 'integer', 'between:2000,9999', 'required_with:fortnight_month,fortnight_half', 'required_if:period,fortnight'],
            'fortnight_month' => ['nullable', 'integer', 'between:1,12', 'required_with:fortnight_year,fortnight_half', 'required_if:period,fortnight'],
            'fortnight_half' => ['nullable', 'integer', Rule::in([1, 2]), 'required_with:fortnight_year,fortnight_month', 'required_if:period,fortnight'],
            'weekdays' => ['nullable', 'array', 'max:7'],
            'weekdays.*' => ['integer', 'distinct', 'between:1,7'],
            'combine_temporal' => ['nullable', 'boolean'],
            'employee_id' => ['nullable', 'integer', 'exists:tenant.employees,id'],
            'branch_id' => ['nullable', 'integer', 'exists:tenant.branches,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'date_to.after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
            'iso_year.required_with' => 'Indica el año ISO para usar una semana específica.',
            'employee_id.exists' => 'El empleado seleccionado no pertenece a esta empresa.',
            'branch_id.exists' => 'La sucursal seleccionada no pertenece a esta empresa.',
        ];
    }

    private function prepareForValidation(): void
    {
        $periodProvided = $this->request->exists('period');
        $period = $this->request->input('period');

        if (! $periodProvided) {
            $period = $this->anyFilled(['fortnight_year', 'fortnight_month', 'fortnight_half'])
                ? 'fortnight'
                : ($this->anyFilled(['iso_year', 'iso_week']) ? 'iso_week' : 'range');
        }

        $defaults = ['period' => $period];
        $hasDateConstraint = $this->anyFilled(['date_from', 'date_to']);
        $hasCalendarConstraint = $this->anyFilled([
            'iso_year',
            'iso_week',
            'fortnight_year',
            'fortnight_month',
            'fortnight_half',
        ]);

        if (! $periodProvided && ! $hasDateConstraint && ! $hasCalendarConstraint) {
            $today = CarbonImmutable::now('America/Mexico_City')->toDateString();
            $defaults['date_from'] = $today;
            $defaults['date_to'] = $today;
        }

        $this->request->merge($defaults);
    }

    /**
     * @param  list<string>  $keys
     */
    private function anyFilled(array $keys): bool
    {
        foreach ($keys as $key) {
            if ($this->request->filled($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    public function dateIntervals(): array
    {
        $filters = $this->validated();
        $intervals = [];

        if (isset($filters['date_from'], $filters['date_to'])) {
            $intervals[] = [
                'start' => CarbonImmutable::parse($filters['date_from'])->startOfDay(),
                'end' => CarbonImmutable::parse($filters['date_to'])->endOfDay(),
            ];
        }

        if (isset($filters['iso_year'], $filters['iso_week'])) {
            $intervals[] = [
                'start' => CarbonImmutable::now('America/Mexico_City')
                    ->setISODate((int) $filters['iso_year'], (int) $filters['iso_week'], 1)
                    ->startOfDay(),
                'end' => CarbonImmutable::now('America/Mexico_City')
                    ->setISODate((int) $filters['iso_year'], (int) $filters['iso_week'], 7)
                    ->endOfDay(),
            ];
        } elseif (isset($filters['iso_year'])) {
            $year = (int) $filters['iso_year'];
            $intervals[] = [
                'start' => CarbonImmutable::now('America/Mexico_City')->setISODate($year, 1, 1)->startOfDay(),
                'end' => CarbonImmutable::now('America/Mexico_City')->setISODate($year + 1, 1, 1)->startOfDay()->subSecond(),
            ];
        }

        if (isset($filters['fortnight_year'], $filters['fortnight_month'], $filters['fortnight_half'])) {
            $intervals[] = $this->fortnightInterval(
                (int) $filters['fortnight_year'],
                (int) $filters['fortnight_month'],
                (int) $filters['fortnight_half'],
            );
        }

        return $intervals;
    }

    public function periodLabel(): string
    {
        $filters = $this->validated();
        $parts = [];

        if (isset($filters['date_from'], $filters['date_to'])) {
            $parts[] = $filters['date_from'].' al '.$filters['date_to'];
        }

        if (isset($filters['iso_year'])) {
            $parts[] = isset($filters['iso_week'])
                ? sprintf('%d-W%02d', $filters['iso_year'], $filters['iso_week'])
                : sprintf('año ISO %d', $filters['iso_year']);
        }

        if (isset($filters['fortnight_year'], $filters['fortnight_month'], $filters['fortnight_half'])) {
            $parts[] = sprintf(
                '%04d-%02d-Q%d',
                $filters['fortnight_year'],
                $filters['fortnight_month'],
                $filters['fortnight_half'],
            );
        }

        return $parts === [] ? 'Todos los periodos' : implode(' · ', $parts);
    }

    public function periodKey(): string
    {
        $filters = $this->validated();

        return sprintf(
            '%04d-%02d-Q%d',
            $filters['fortnight_year'],
            $filters['fortnight_month'],
            $filters['fortnight_half'],
        );
    }

    /**
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    private function fortnightInterval(int $year, int $month, int $half): array
    {
        $monthStart = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'America/Mexico_City');

        return $half === 1
            ? ['start' => $monthStart->startOfDay(), 'end' => $monthStart->day(15)->endOfDay()]
            : ['start' => $monthStart->day(16)->startOfDay(), 'end' => $monthStart->endOfMonth()->endOfDay()];
    }
}
