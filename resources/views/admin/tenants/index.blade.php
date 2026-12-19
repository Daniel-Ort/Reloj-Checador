<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-gray-800">Empresas</h2>
            <a href="{{ route('admin.tenants.create') }}" class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">Nueva empresa</a>
        </div>
    </x-slot>

    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))<p class="mb-4 text-sm text-emerald-800">{{ session('status') }}</p>@endif
        <div class="overflow-x-auto bg-white shadow-sm sm:rounded-lg">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500">
                    <tr><th class="px-5 py-3">Empresa</th><th class="px-5 py-3">Plan</th><th class="px-5 py-3">Usuarios</th><th class="px-5 py-3">Base de datos</th><th class="px-5 py-3">Estado</th><th class="px-5 py-3"><span class="sr-only">Acciones</span></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($tenants as $tenant)
                        <tr>
                            <td class="px-5 py-4"><div class="font-medium text-gray-900">{{ $tenant->name }}</div><div class="text-gray-500">{{ $tenant->slug }}</div></td>
                            <td class="px-5 py-4">{{ $tenant->plan?->name ?? 'Sin plan' }}</td>
                            <td class="px-5 py-4">{{ $tenant->memberships_count }}</td>
                            <td class="px-5 py-4"><div>{{ $tenant->database?->database_name ?? 'No registrada' }}</div><div class="text-xs text-gray-500">{{ $tenant->database?->is_active ? 'Activa' : ($tenant->database ? 'Inactiva' : '') }}</div>@if ($tenant->database)<div class="mt-1 text-xs text-gray-500">Referencia: {{ $tenant->database->credential_secret_ref }}</div>@endif</td>
                            <td class="px-5 py-4">{{ ucfirst($tenant->status) }}</td>
                            <td class="px-5 py-4 text-right"><a class="font-medium text-emerald-800 underline" href="{{ route('admin.tenants.edit', $tenant) }}">Administrar</a></td>
                        </tr>
                    @empty
                        <tr><td class="px-5 py-8 text-center text-gray-500" colspan="6">No hay empresas registradas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $tenants->links() }}</div>
    </div>
</x-app-layout>