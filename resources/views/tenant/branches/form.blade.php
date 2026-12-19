<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-800">{{ $branch->exists ? 'Editar sucursal' : 'Agregar sucursal' }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))
            <p class="rounded-md bg-emerald-50 p-4 text-sm font-medium text-emerald-800" role="status">{{ session('status') }}</p>
        @endif
        @error('branches')
            <p class="rounded-md bg-red-50 p-4 text-sm text-red-700">{{ $message }}</p>
        @enderror

        <form method="POST" action="{{ $branch->exists ? route('tenant.branches.update', $branch->id) : route('tenant.branches.store') }}" class="space-y-6 rounded-lg bg-white p-6 shadow-sm">
            @csrf
            @if ($branch->exists)
                @method('PUT')
            @endif

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="code" class="block text-sm font-medium text-gray-700">Código</label>
                    <input id="code" name="code" value="{{ old('code', $branch->code) }}" required maxlength="64" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('code')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="name" class="block text-sm font-medium text-gray-700">Nombre de la sucursal</label>
                    <input id="name" name="name" value="{{ old('name', $branch->name) }}" required maxlength="255" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    @error('name')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="timezone" class="block text-sm font-medium text-gray-700">Zona horaria</label>
                    <input id="timezone" name="timezone" value="{{ old('timezone', $branch->timezone) }}" maxlength="64" placeholder="America/Mexico_City" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    <p class="mt-1 text-sm text-gray-600">Déjala vacía para usar la zona horaria configurada en la empresa.</p>
                    @error('timezone')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="address" class="block text-sm font-medium text-gray-700">Dirección (opcional)</label>
                    <textarea id="address" name="address" rows="3" maxlength="2000" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">{{ old('address', $branch->address) }}</textarea>
                    @error('address')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <label class="flex items-center gap-3 text-sm font-medium text-gray-700 sm:col-span-2">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $branch->is_active)) class="rounded border-gray-300 text-emerald-800 focus:ring-emerald-700">
                    Sucursal activa
                </label>
                @error('is_active')<p class="text-sm text-red-700 sm:col-span-2">{{ $message }}</p>@enderror
            </div>

            <div class="flex flex-wrap gap-3">
                <button type="submit" class="inline-flex min-h-11 items-center rounded bg-emerald-800 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-900 focus:outline-none focus:ring-4 focus:ring-emerald-300">
                    Guardar sucursal
                </button>
                <a href="{{ route('tenant.branches.index') }}" class="inline-flex min-h-11 items-center rounded border border-gray-300 px-5 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Volver</a>
            </div>
        </form>
    </div>
</x-app-layout>
