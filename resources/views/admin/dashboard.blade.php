<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="text-xl font-semibold text-gray-800">Control Plane</h2>
            <span class="text-sm text-gray-500">Administración global</span>
        </div>
    </x-slot>

    <div class="mx-auto max-w-7xl space-y-8 px-4 py-8 sm:px-6 lg:px-8">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([['Empresas', $tenantCount], ['Activas', $activeTenantCount], ['Usuarios', $userCount], ['Bases activas', $databaseCount]] as [$label, $value])
                <section class="border-l-4 border-emerald-700 bg-white p-5 shadow-sm">
                    <p class="text-sm text-gray-500">{{ $label }}</p>
                    <p class="mt-2 text-3xl font-semibold text-gray-900">{{ $value }}</p>
                </section>
            @endforeach
        </div>

        <section class="bg-white shadow-sm sm:rounded-lg">
            <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
                <h3 class="font-semibold text-gray-900">Empresas recientes</h3>
                <a class="text-sm font-medium text-emerald-800 underline" href="{{ route('admin.tenants.index') }}">Ver empresas</a>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500">
                        <tr><th class="px-6 py-3">Empresa</th><th class="px-6 py-3">Dominio</th><th class="px-6 py-3">Estado</th><th class="px-6 py-3">Alta</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($recentTenants as $tenant)
                            <tr>
                                <td class="px-6 py-4 font-medium text-gray-900">{{ $tenant->name }}</td>
                                <td class="px-6 py-4 text-gray-600">{{ $tenant->primary_domain ?: 'Sin dominio' }}</td>
                                <td class="px-6 py-4">{{ ucfirst($tenant->status) }}</td>
                                <td class="px-6 py-4 text-gray-600">{{ $tenant->created_at }}</td>
                            </tr>
                        @empty
                            <tr><td class="px-6 py-8 text-center text-gray-500" colspan="4">No hay empresas registradas.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-app-layout>