<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold text-gray-800">Usuarios de la empresa</h2></x-slot>
    <div class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))<p class="text-sm text-emerald-800">{{ session('status') }}</p>@endif
        @if ($errors->any())<div class="border-l-4 border-red-700 bg-red-50 p-4 text-sm text-red-800"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

        <form method="POST" action="{{ route('tenant.users.store') }}" class="space-y-4 bg-white p-6 shadow-sm sm:rounded-lg">
            @csrf
            <h3 class="font-semibold text-gray-900">Crear usuario</h3>
            <p class="text-sm text-gray-600">Solo se pueden registrar correos que aún no tengan una cuenta.</p>
            <div class="grid gap-4 md:grid-cols-2">
                <label class="block text-sm">Nombre<input name="name" value="{{ old('name') }}" required class="mt-1 block w-full rounded border-gray-300"></label>
                <label class="block text-sm">Correo<input type="email" name="email" value="{{ old('email') }}" required class="mt-1 block w-full rounded border-gray-300"></label>
                <label class="block text-sm">Contraseña inicial<input type="password" name="password" minlength="12" required autocomplete="new-password" class="mt-1 block w-full rounded border-gray-300"></label>
                <label class="block text-sm">Confirmar contraseña<input type="password" name="password_confirmation" minlength="12" required autocomplete="new-password" class="mt-1 block w-full rounded border-gray-300"></label>
                <label class="block text-sm">Rol
                    <select name="role" class="mt-1 block w-full rounded border-gray-300">
                        @foreach (['employee' => 'Empleado', 'manager' => 'Gerente', 'tenant_admin' => 'Administrador'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('role') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <button class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white">Crear usuario</button>
        </form>

        <section class="space-y-4 bg-white p-6 shadow-sm sm:rounded-lg">
            <h3 class="font-semibold text-gray-900">Accesos actuales</h3>
            @foreach ($users as $user)
                <div class="flex flex-wrap items-center justify-between gap-4 border-t border-gray-200 py-4">
                    <div><p>{{ $user->name }}</p><p class="text-sm text-gray-600">{{ $user->email }}{{ $user->is_active ? '' : ' (inactivo)' }}</p></div>
                    <form method="POST" action="{{ route('tenant.users.update', $user->id) }}" class="flex items-center gap-2">
                        @csrf @method('PATCH')
                        <label class="sr-only" for="role-{{ $user->id }}">Rol de {{ $user->name }}</label>
                        <select id="role-{{ $user->id }}" name="role" class="rounded border-gray-300 text-sm">
                            @foreach (['employee' => 'Empleado', 'manager' => 'Gerente', 'tenant_admin' => 'Administrador'] as $value => $label)
                                <option value="{{ $value }}" @selected($user->role === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <button class="rounded border border-gray-300 px-3 py-2 text-sm">Guardar rol</button>
                    </form>
                    <form method="POST" action="{{ route('tenant.users.destroy', $user->id) }}">
                        @csrf @method('DELETE')
                        <button class="rounded border border-red-700 px-3 py-2 text-sm text-red-700">Retirar acceso</button>
                    </form>
                </div>
            @endforeach
            {{ $users->links() }}
            <a href="{{ route('tenant.dashboard') }}" class="text-sm text-gray-600 underline">Volver</a>
        </section>
    </div>
</x-app-layout>
