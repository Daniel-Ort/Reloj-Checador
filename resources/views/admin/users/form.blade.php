<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold text-gray-800">{{ $user->exists ? 'Editar usuario' : 'Nuevo usuario' }}</h2></x-slot>

    <div class="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))<p class="text-sm text-emerald-800">{{ session('status') }}</p>@endif
        @if ($errors->any())<div class="border-l-4 border-red-700 bg-red-50 p-4 text-sm text-red-800"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

        <form method="POST" action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}" class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg">
            @csrf
            @if ($user->exists) @method('PUT') @endif
            <div class="grid gap-5 md:grid-cols-2">
                <label class="block text-sm font-medium text-gray-700">Nombre<input name="name" value="{{ old('name', $user->name) }}" required class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700"></label>
                <label class="block text-sm font-medium text-gray-700">Correo<input type="email" name="email" value="{{ old('email', $user->email) }}" required class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700"></label>
                @unless ($user->exists)
                    <label class="block text-sm font-medium text-gray-700">Contraseña inicial<input type="password" name="password" required autocomplete="new-password" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700"><span class="text-xs text-gray-500">Mínimo 12 caracteres.</span></label>
                    <label class="block text-sm font-medium text-gray-700">Confirmar contraseña<input type="password" name="password_confirmation" required autocomplete="new-password" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700"></label>
                @endunless
            </div>

            <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $user->is_active ?? true)) class="rounded border-gray-300 text-emerald-800 focus:ring-emerald-700">
                Cuenta activa
            </label>

            <section class="border-t border-gray-200 pt-5">
                <h3 class="font-semibold text-gray-900">Empresas y roles</h3>
                <p class="mt-1 text-sm text-gray-500">Cada empresa recibe un rol independiente. Los límites de usuarios del plan se validan al guardar.</p>
                <div class="mt-4 divide-y divide-gray-100">
                    @foreach ($tenants as $tenant)
                        @php($membership = $memberships[$tenant->id] ?? null)
                        <div class="grid gap-3 py-3 sm:grid-cols-[1fr_auto_14rem] sm:items-center">
                            <label class="flex items-center gap-3 text-sm text-gray-900">
                                <input type="checkbox" name="memberships[{{ $tenant->id }}][enabled]" value="1" @checked((bool) old("memberships.{$tenant->id}.enabled", (bool) $membership)) class="rounded border-gray-300 text-emerald-800 focus:ring-emerald-700">
                                <span>{{ $tenant->name }} <span class="text-gray-500">({{ $tenant->slug }})</span></span>
                            </label>
                            <span class="text-xs text-gray-500">{{ ucfirst($tenant->status) }}</span>
                            <select name="memberships[{{ $tenant->id }}][role]" class="rounded border-gray-300 text-sm shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                                @foreach (['super_admin', 'tenant_admin', 'manager', 'employee'] as $role)
                                    <option value="{{ $role }}" @selected(old("memberships.{$tenant->id}.role", $membership?->role ?? 'employee') === $role)>{{ str_replace('_', ' ', ucfirst($role)) }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                </div>
            </section>

            <div class="flex items-center justify-between border-t border-gray-200 pt-5">
                <a href="{{ route('admin.users.index') }}" class="text-sm text-gray-600 underline">Volver</a>
                <button class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">Guardar usuario</button>
            </div>
        </form>

        @if ($user->exists)
            <form method="POST" action="{{ route('admin.users.password', $user) }}" class="space-y-4 bg-white p-6 shadow-sm sm:rounded-lg">
                @csrf @method('PUT')
                <h3 class="font-semibold text-gray-900">Restablecer contraseña</h3>
                <div class="grid gap-4 md:grid-cols-2">
                    <label class="block text-sm font-medium text-gray-700">Nueva contraseña<input type="password" name="password" required autocomplete="new-password" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700"></label>
                    <label class="block text-sm font-medium text-gray-700">Confirmar contraseña<input type="password" name="password_confirmation" required autocomplete="new-password" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700"></label>
                </div>
                <button class="rounded border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Restablecer</button>
            </form>
        @endif
    </div>
</x-app-layout>