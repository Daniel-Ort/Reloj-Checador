<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold text-gray-800">{{ $tenant->name }}</h2></x-slot>
    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        <section class="bg-white p-6 shadow-sm sm:rounded-lg">
            <p class="text-sm text-gray-600">Panel de la empresa</p>
            <p class="mt-2 text-gray-900">El espacio de administración del reloj está asociado únicamente a esta empresa.</p>
            <div class="mt-6 grid gap-4 sm:grid-cols-2">
                <a href="{{ route('tenant.branches.index') }}" class="flex min-h-28 flex-col justify-center rounded-lg border border-gray-200 p-5 hover:border-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-300">
                    <span class="text-lg font-semibold text-gray-900">Administrar sucursales</span>
                    <span class="mt-1 text-sm text-gray-600">Direcciones, zonas horarias y estado</span>
                </a>
                <a href="{{ route('tenant.employees.index') }}" class="flex min-h-28 flex-col justify-center rounded-lg border border-gray-200 p-5 hover:border-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-300">
                    <span class="text-lg font-semibold text-gray-900">Administrar empleados</span>
                    <span class="mt-1 text-sm text-gray-600">Asignación de sucursal y PIN del reloj</span>
                </a>
                @can('users.manage', (int) $tenant->id)
                    <a href="{{ route('tenant.users.index') }}" class="flex min-h-28 flex-col justify-center rounded-lg border border-gray-200 p-5 hover:border-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-300">
                        <span class="text-lg font-semibold text-gray-900">Administrar usuarios</span>
                        <span class="mt-1 text-sm text-gray-600">Accesos y roles de esta empresa</span>
                    </a>
                @endcan
                <a href="{{ route('tenant.reports.attendance') }}" class="flex min-h-28 flex-col justify-center rounded-lg border border-gray-200 p-5 hover:border-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-300 sm:col-span-2">
                    <span class="text-lg font-semibold text-gray-900">Reporte de asistencia</span>
                    <span class="mt-1 text-sm text-gray-600">Jornadas, incidencias, minutos regulares y extras</span>
                </a>
                <a href="{{ route('tenant.clock') }}" class="flex min-h-28 flex-col justify-center rounded-lg bg-emerald-800 p-5 text-white hover:bg-emerald-900 focus:outline-none focus:ring-4 focus:ring-emerald-300 sm:col-span-2">
                    <span class="text-lg font-semibold">Abrir reloj checador por PIN</span>
                    <span class="mt-1 text-sm text-emerald-100">Registrar entradas y salidas</span>
                </a>
            </div>
        </section>
    </div>
</x-app-layout>