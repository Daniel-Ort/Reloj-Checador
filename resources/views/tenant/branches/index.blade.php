<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-gray-800">Sucursales</h2>
            <a href="{{ route('tenant.branches.create') }}" class="inline-flex min-h-11 items-center rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900 focus:outline-none focus:ring-4 focus:ring-emerald-300">
                Agregar sucursal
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

        <section class="overflow-hidden rounded-lg bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-600">
                        <tr>
                            <th class="px-5 py-3">Código</th>
                            <th class="px-5 py-3">Sucursal</th>
                            <th class="px-5 py-3">Zona horaria</th>
                            <th class="px-5 py-3">Empleados</th>
                            <th class="px-5 py-3">Estado</th>
                            <th class="px-5 py-3"><span class="sr-only">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-sm text-gray-800">
                        @forelse ($branches as $branch)
                            <tr>
                                <td class="whitespace-nowrap px-5 py-4 font-medium">{{ $branch->code }}</td>
                                <td class="px-5 py-4">{{ $branch->name }}</td>
                                <td class="px-5 py-4">{{ $branch->timezone ?: 'Zona horaria de la empresa' }}</td>
                                <td class="px-5 py-4">{{ $branch->employees_count }}</td>
                                <td class="px-5 py-4">{{ $branch->is_active ? 'Activa' : 'Inactiva' }}</td>
                                <td class="whitespace-nowrap px-5 py-4">
                                    <div class="flex items-center gap-3">
                                        <a href="{{ route('tenant.branches.edit', $branch->id) }}" class="font-semibold text-emerald-800 underline">Editar</a>
                                        <form method="POST" action="{{ route('tenant.branches.state', $branch->id) }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="is_active" value="{{ $branch->is_active ? '0' : '1' }}">
                                            <button type="submit" class="font-semibold text-gray-700 underline">
                                                {{ $branch->is_active ? 'Desactivar' : 'Activar' }}
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-8 text-center text-gray-600">Aún no hay sucursales registradas.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-5">{{ $branches->links() }}</div>
        </section>
    </div>
</x-app-layout>
