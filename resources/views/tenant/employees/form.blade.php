<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-800">{{ $employee->exists ? 'Editar empleado' : 'Agregar empleado' }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))
            <p class="rounded-md bg-emerald-50 p-4 text-sm font-medium text-emerald-800" role="status">{{ session('status') }}</p>
        @endif
        @error('employees')
            <p class="rounded-md bg-red-50 p-4 text-sm text-red-700">{{ $message }}</p>
        @enderror

        @if ($branches->isEmpty())
            <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-900">
                Primero registra una sucursal activa.
                <a href="{{ route('tenant.branches.create') }}" class="font-semibold underline">Agregar sucursal</a>
            </p>
        @endif

        <form method="POST" action="{{ $employee->exists ? route('tenant.employees.update', $employee->id) : route('tenant.employees.store') }}" class="space-y-6 rounded-lg bg-white p-6 shadow-sm">
            @csrf
            @if ($employee->exists)
                @method('PUT')
            @endif

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="branch_id" class="block text-sm font-medium text-gray-700">Sucursal</label>
                    <select id="branch_id" name="branch_id" required class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        <option value="">Selecciona una sucursal</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @selected((string) old('branch_id', $employee->branch_id) === (string) $branch->id)>
                                {{ $branch->name }}{{ $branch->is_active ? '' : ' (inactiva)' }}
                            </option>
                        @endforeach
                    </select>
                    @error('branch_id')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="employee_code" class="block text-sm font-medium text-gray-700">Número de empleado</label>
                    <input id="employee_code" name="employee_code" value="{{ old('employee_code', $employee->employee_code) }}" required maxlength="64" autocomplete="off" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('employee_code')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="name" class="block text-sm font-medium text-gray-700">Nombre completo</label>
                    <input id="name" name="name" value="{{ old('name', $employee->name) }}" required maxlength="255" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('name')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="email" class="block text-sm font-medium text-gray-700">Correo electrónico (opcional)</label>
                    <input id="email" name="email" type="email" value="{{ old('email', $employee->email) }}" maxlength="255" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('email')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="phone" class="block text-sm font-medium text-gray-700">Teléfono (opcional)</label>
                    <input id="phone" name="phone" type="tel" value="{{ old('phone', $employee->phone) }}" maxlength="32" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('phone')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="pin" class="block text-sm font-medium text-gray-700">{{ $employee->exists ? 'Nuevo PIN (opcional)' : 'PIN del reloj' }}</label>
                    <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="new-password" minlength="4" maxlength="8" pattern="[0-9]{4,8}" @required(! $employee->exists) class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    <p class="mt-1 text-sm text-gray-600">
                        @if ($employee->exists)
                            Déjalo vacío para conservarlo. Si defines uno nuevo, solo se confirma al guardar y no se vuelve a mostrar.
                        @else
                            Define de 4 a 8 dígitos. El sistema guarda únicamente un hash; el PIN no se mostrará después de guardar.
                        @endif
                    </p>
                    @error('pin')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="hired_at" class="block text-sm font-medium text-gray-700">Fecha de contratación (opcional)</label>
                    <input id="hired_at" name="hired_at" type="date" value="{{ old('hired_at', $employee->hired_at?->format('Y-m-d')) }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('hired_at')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                @if ($shifts->isNotEmpty())
                    <div>
                        <label for="default_shift_id" class="block text-sm font-medium text-gray-700">Turno predeterminado (opcional)</label>
                        <select id="default_shift_id" name="default_shift_id" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                            <option value="">Sin turno predeterminado</option>
                            @foreach ($shifts as $shift)
                                <option value="{{ $shift->id }}" @selected((string) old('default_shift_id', $employee->default_shift_id) === (string) $shift->id)>{{ $shift->name }}</option>
                            @endforeach
                        </select>
                        @error('default_shift_id')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                @endif
                @if ($policies->isNotEmpty())
                    <div>
                        <label for="policy_id" class="block text-sm font-medium text-gray-700">Política de asistencia (opcional)</label>
                        <select id="policy_id" name="policy_id" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                            <option value="">Sin política predeterminada</option>
                            @foreach ($policies as $policy)
                                <option value="{{ $policy->id }}" @selected((string) old('policy_id', $employee->policy_id) === (string) $policy->id)>{{ $policy->name }}</option>
                            @endforeach
                        </select>
                        @error('policy_id')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                @endif
                <label class="flex items-center gap-3 text-sm font-medium text-gray-700 sm:col-span-2">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $employee->is_active)) class="rounded border-gray-300 text-emerald-800 focus:ring-emerald-700">
                    Empleado activo
                </label>
                @error('is_active')<p class="text-sm text-red-700 sm:col-span-2">{{ $message }}</p>@enderror
            </div>

            <div class="flex flex-wrap gap-3">
                <button type="submit" @disabled($branches->isEmpty()) class="inline-flex min-h-11 items-center rounded bg-emerald-800 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-900 focus:outline-none focus:ring-4 focus:ring-emerald-300 disabled:cursor-not-allowed disabled:opacity-50">
                    Guardar empleado
                </button>
                <a href="{{ route('tenant.employees.index') }}" class="inline-flex min-h-11 items-center rounded border border-gray-300 px-5 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Volver</a>
            </div>
        </form>
    </div>
</x-app-layout>
