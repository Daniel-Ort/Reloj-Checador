<?php

namespace App\Http\Controllers;

use App\Http\Requests\GuardarEmpleadoRequest;
use App\Models\Branch;
use App\Models\Employee;
use App\Services\PlanLimitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class TenantEmployeeController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:tenant.branches,id'],
            'q' => ['nullable', 'string', 'max:100'],
        ], [
            'branch_id.exists' => 'La sucursal seleccionada no pertenece a esta empresa.',
            'q.max' => 'La búsqueda no puede exceder 100 caracteres.',
        ]);
        $search = trim((string) ($validated['q'] ?? ''));
        $employees = Employee::query()
            ->with('branch:id,name')
            ->when($validated['branch_id'] ?? null, fn ($query, $branchId) => $query->where('branch_id', $branchId))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($employeeQuery) use ($search): void {
                    $employeeQuery->where('employee_code', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        return view('tenant.employees.index', [
            'employees' => $employees,
            'branches' => Branch::query()->orderBy('name')->get(['id', 'name']),
            'filters' => [
                'branch_id' => $validated['branch_id'] ?? '',
                'q' => $search,
            ],
        ]);
    }

    public function create(): View
    {
        return view('tenant.employees.form', $this->formData(new Employee(['is_active' => true]), true));
    }

    public function store(GuardarEmpleadoRequest $request, PlanLimitService $planLimits): RedirectResponse
    {
        $validated = $request->validated();
        $pin = $validated['pin'];
        unset($validated['pin']);
        $tenantId = (int) $request->attributes->get('tenant')->id;

        $employee = DB::connection()->transaction(function () use ($planLimits, $tenantId, $validated, $pin): Employee {
            $planLimits->assertCanAddTenantResource($tenantId, 'employees', fn (): int => Employee::query()->count());

            return DB::connection('tenant')->transaction(function () use ($validated, $pin): Employee {
                $employee = new Employee;
                $employee->fill($validated);
                $employee->pin_hash = Hash::make($pin);
                $employee->save();

                return $employee;
            });
        });

        return redirect()->route('tenant.employees.edit', $employee->id)
            ->with('status', 'Empleado creado. El PIN se guardó de forma segura y no se volverá a mostrar.');
    }

    public function edit(int $employee): View
    {
        $employeeRecord = Employee::query()->findOrFail($employee);

        return view('tenant.employees.form', $this->formData($employeeRecord, false));
    }

    public function update(GuardarEmpleadoRequest $request, int $employee): RedirectResponse
    {
        $employeeRecord = Employee::query()->findOrFail($employee);
        $validated = $request->validated();
        $pin = $validated['pin'] ?? null;
        unset($validated['pin']);

        DB::connection('tenant')->transaction(function () use ($employeeRecord, $validated, $pin): void {
            $employeeRecord->fill($validated);

            if ($pin !== null) {
                $employeeRecord->pin_hash = Hash::make($pin);
            }

            $employeeRecord->save();
        });

        return redirect()->route('tenant.employees.edit', $employeeRecord->id)
            ->with('status', $pin === null
                ? 'Empleado actualizado correctamente.'
                : 'Empleado actualizado y PIN rotado. El nuevo PIN no se volverá a mostrar.');
    }

    public function setActive(Request $request, int $employee): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ], [
            'is_active.required' => 'Indica si el empleado debe estar activo.',
            'is_active.boolean' => 'El estado del empleado no es válido.',
        ]);

        $employeeRecord = Employee::query()->findOrFail($employee);
        $employeeRecord->is_active = (bool) $validated['is_active'];
        $employeeRecord->save();

        return redirect()->route('tenant.employees.index')
            ->with('status', $employeeRecord->is_active
                ? 'Empleado activado correctamente.'
                : 'Empleado desactivado correctamente.');
    }

    private function formData(Employee $employee, bool $isCreating): array
    {
        $branches = Branch::query()
            ->when($isCreating, fn ($query) => $query->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);
        $tenant = DB::connection('tenant');

        return [
            'employee' => $employee,
            'branches' => $branches,
            'shifts' => $tenant->getSchemaBuilder()->hasTable('shifts')
                ? $tenant->table('shifts')->orderBy('name')->get(['id', 'name'])
                : collect(),
            'policies' => $tenant->getSchemaBuilder()->hasTable('labor_law_policies')
                ? $tenant->table('labor_law_policies')->orderBy('name')->get(['id', 'name'])
                : collect(),
        ];
    }
}
