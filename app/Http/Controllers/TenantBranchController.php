<?php

namespace App\Http\Controllers;

use App\Http\Requests\GuardarSucursalRequest;
use App\Models\Branch;
use App\Services\PlanLimitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TenantBranchController extends Controller
{
    public function index(): View
    {
        return view('tenant.branches.index', [
            'branches' => Branch::query()
                ->withCount('employees')
                ->orderBy('name')
                ->paginate(15),
        ]);
    }

    public function create(): View
    {
        return view('tenant.branches.form', [
            'branch' => new Branch(['is_active' => true]),
        ]);
    }

    public function store(GuardarSucursalRequest $request, PlanLimitService $planLimits): RedirectResponse
    {
        $validated = $request->validated();
        $tenantId = (int) $request->attributes->get('tenant')->id;

        $branch = DB::connection()->transaction(function () use ($planLimits, $tenantId, $validated): Branch {
            $planLimits->assertCanAddTenantResource($tenantId, 'branches', fn (): int => Branch::query()->count());

            return DB::connection('tenant')->transaction(
                fn (): Branch => Branch::query()->create($validated),
            );
        });

        return redirect()->route('tenant.branches.edit', $branch->id)
            ->with('status', 'Sucursal creada correctamente.');
    }

    public function edit(int $branch): View
    {
        return view('tenant.branches.form', [
            'branch' => Branch::query()->findOrFail($branch),
        ]);
    }

    public function update(GuardarSucursalRequest $request, int $branch): RedirectResponse
    {
        $branchRecord = Branch::query()->findOrFail($branch);
        $branchRecord->fill($request->validated());
        $branchRecord->save();

        return redirect()->route('tenant.branches.edit', $branchRecord->id)
            ->with('status', 'Sucursal actualizada correctamente.');
    }

    public function setActive(Request $request, int $branch): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ], [
            'is_active.required' => 'Indica si la sucursal debe estar activa.',
            'is_active.boolean' => 'El estado de la sucursal no es válido.',
        ]);

        $branchRecord = Branch::query()->findOrFail($branch);
        $branchRecord->is_active = (bool) $validated['is_active'];
        $branchRecord->save();

        return redirect()->route('tenant.branches.index')
            ->with('status', $branchRecord->is_active
                ? 'Sucursal activada correctamente.'
                : 'Sucursal desactivada correctamente.');
    }
}
