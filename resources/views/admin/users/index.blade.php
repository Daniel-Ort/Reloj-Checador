<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-gray-800">Usuarios</h2>
            <a href="{{ route('admin.users.create') }}" class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">Nuevo usuario</a>
        </div>
    </x-slot>

    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))<p class="mb-4 text-sm text-emerald-800">{{ session('status') }}</p>@endif
        <div class="overflow-x-auto bg-white shadow-sm sm:rounded-lg">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500"><tr><th class="px-5 py-3">Usuario</th><th class="px-5 py-3">Empresas y roles</th><th class="px-5 py-3">Estado</th><th class="px-5 py-3"><span class="sr-only">Acciones</span></th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($users as $user)
                        <tr>
                            <td class="px-5 py-4"><div class="font-medium text-gray-900">{{ $user->name }}</div><div class="text-gray-500">{{ $user->email }}</div></td>
                            <td class="px-5 py-4">@forelse ($user->memberships as $membership)<div>{{ $membership->tenant?->name }} <span class="text-gray-500">· {{ str_replace('_', ' ', $membership->role) }}</span></div>@empty<span class="text-gray-500">Sin empresas</span>@endforelse</td>
                            <td class="px-5 py-4">{{ $user->is_active ? 'Activo' : 'Desactivado' }}</td>
                            <td class="px-5 py-4 text-right"><a class="font-medium text-emerald-800 underline" href="{{ route('admin.users.edit', $user) }}">Administrar</a></td>
                        </tr>
                    @empty
                        <tr><td class="px-5 py-8 text-center text-gray-500" colspan="4">No hay usuarios registrados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $users->links() }}</div>
    </div>
</x-app-layout>