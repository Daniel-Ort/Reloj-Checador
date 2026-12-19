<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-gray-800">Empleados</h2>
            <a href="{{ route('tenant.employees.create') }}" class="inline-flex min-h-11 items-center rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900 focus:outline-none focus:ring-4 focus:ring-emerald-300">
                Agregar empleado
            </a>
        </div>
    </x-slot>

    <div class="mx-auto max-w-7xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))
            <p class="rounded-md bg-emerald-50 p-4 text-sm font-medium text-emerald-800" role="status">{{ session('status') }}</p>
        @endif
        @error('is_active')
            <p class="rounded-md bg-red-50 p-4 text-sm text-red-700">{{ $message }}</p>
        @enderror

        <form method="GET" action="{{ route('tenant.employees.index') }}" class="grid gap-4 rounded-lg bg-white p-5 shadow-sm sm:grid-cols-[minmax(12rem,1fr)_minmax(16rem,2fr)_auto] sm:items-end">
            <div>
                <label for="branch_id" class="block text-sm font-medium text-gray-700">Sucursal</label>
                <select id="branch_id" name="branch_id" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    <option value="">Todas las sucursales</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected((string) $filters['branch_id'] === (string) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="q" class="block text-sm font-medium text-gray-700">Número de empleado o nombre</label>
                <input id="q" name="q" value="{{ $filters['q'] }}" maxlength="100" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
            </div>
            <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded border border-gray-300 px-5 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Filtrar</button>
        </form>

        @error('branch_id')
            <p class="rounded-md bg-red-50 p-4 text-sm text-red-700">{{ $message }}</p>
        @enderror

        <section class="overflow-hidden rounded-lg bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-600">
                        <tr>
                            <th class="px-5 py-3">Número</th>
                            <th class="px-5 py-3">Nombre</th>
                            <th class="px-5 py-3">Sucursal</th>
                            <th class="px-5 py-3">Estado</th>
                            <th class="px-5 py-3"><span class="sr-only">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-sm text-gray-800">
                        @forelse ($employees as $employee)
                            <tr>
                                <td class="whitespace-nowrap px-5 py-4 font-medium">{{ $employee->employee_code }}</td>
                                <td class="px-5 py-4">{{ $employee->name }}</td>
                                <td class="px-5 py-4">{{ $employee->branch?->name }}</td>
                                <td class="px-5 py-4">{{ $employee->is_active ? 'Activo' : 'Inactivo' }}</td>
                                <td class="whitespace-nowrap px-5 py-4">
                                    <div class="flex items-center gap-3">
                                        <a href="{{ route('tenant.employees.edit', $employee->id) }}" class="font-semibold text-emerald-800 underline">Editar</a>
                                        <form method="POST" action="{{ route('tenant.employees.state', $employee->id) }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="is_active" value="{{ $employee->is_active ? '0' : '1' }}">
                                            <button type="submit" class="font-semibold text-gray-700 underline">
                                                {{ $employee->is_active ? 'Desactivar' : 'Activar' }}
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-5 py-8 text-center text-gray-600">No hay empleados que coincidan con el filtro.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-5">{{ $employees->links() }}</div>
        </section>
    </div>
</x-app-layout>
