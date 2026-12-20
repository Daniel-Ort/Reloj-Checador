<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold text-gray-800">{{ $tenant->exists ? 'Editar empresa' : 'Nueva empresa' }}</h2></x-slot>

    <div class="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        @if (session('status'))<p class="text-sm text-emerald-800">{{ session('status') }}</p>@endif
        @if (session('error'))<p role="alert" class="rounded border border-red-300 bg-red-50 p-4 text-sm text-red-800">{{ session('error') }}</p>@endif
        @if ($errors->any())<div class="border-l-4 border-red-700 bg-red-50 p-4 text-sm text-red-800"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

        @if ($tenant->exists && $tenant->database)
            @php($databaseProvisioned = $physicalDatabaseExists === true && filled($tenant->database->schema_version))
            <section class="rounded-lg bg-white p-6 shadow-sm sm:rounded-lg">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h3 class="font-semibold text-gray-900">Base de datos del tenant</h3>
                        <dl class="mt-3 space-y-1 text-sm text-gray-700">
                            <div><dt class="inline font-medium">Aprovisionamiento:</dt> <dd class="inline">{{ $databaseProvisioned ? 'Aprovisionada' : 'Pendiente' }}</dd></div>
                            <div><dt class="inline font-medium">Base física:</dt> <dd class="inline">{{ $physicalDatabaseExists === null ? 'No verificable' : ($physicalDatabaseExists ? 'Existe en PostgreSQL' : 'No existe en PostgreSQL') }}</dd></div>
                            <div><dt class="inline font-medium">Versión de esquema:</dt> <dd class="inline">{{ $tenant->database->schema_version ?: 'Pendiente' }}</dd></div>
                        </dl>
                        @if ($databaseStatusError)<p role="alert" class="mt-3 text-sm text-red-800">{{ $databaseStatusError }}</p>@endif
                    </div>
                    <form method="POST" action="{{ route('admin.tenants.provision', $tenant) }}">
                        @csrf
                        <button class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">
                            Aprovisionar / Actualizar BD
                        </button>
                    </form>
                </div>
            </section>
        @endif

        @if ($temporaryPassword)
            <section role="status" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                <h3 class="font-semibold">Contraseña temporal del administrador</h3>
                <p class="mt-1">Cópiala ahora y compártela de forma segura. No volverá a mostrarse.</p>
                <code class="mt-2 inline-block rounded bg-white px-2 py-1">{{ $temporaryPassword }}</code>
            </section>
        @endif

        @if ($tenant->exists && $tenant->primaryAdministrator)
            @php($primaryAdministrator = $tenant->primaryAdministrator)
            <section class="rounded-lg bg-white p-6 shadow-sm sm:rounded-lg">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h3 class="font-semibold text-gray-900">Administrador principal</h3>
                        <dl class="mt-3 space-y-1 text-sm text-gray-700">
                            <div><dt class="inline font-medium">Nombre:</dt> <dd class="inline">{{ $primaryAdministrator->user->name }}</dd></div>
                            <div><dt class="inline font-medium">Correo:</dt> <dd class="inline">{{ $primaryAdministrator->user->email }}</dd></div>
                            <div><dt class="inline font-medium">Rol:</dt> <dd class="inline">{{ $primaryAdministrator->role }}</dd></div>
                            <div><dt class="inline font-medium">Estado:</dt> <dd class="inline">{{ $primaryAdministrator->user->is_active ? 'Activo' : 'Inactivo' }}</dd></div>
                        </dl>
                    </div>
                    <form method="POST" action="{{ route('admin.tenants.admin-password-reset', $tenant) }}">
                        @csrf
                        <button class="rounded border border-emerald-800 px-4 py-2 text-sm font-semibold text-emerald-900 hover:bg-emerald-50">
                            Enviar enlace para restablecer contraseña
                        </button>
                    </form>
                </div>
            </section>
        @endif

        @if ($tenant->exists)
            <section class="rounded-lg bg-white p-6 shadow-sm sm:rounded-lg">
                <h3 class="font-semibold text-gray-900">Permiso para reabrir jornadas cerradas</h3>
                <form method="POST" action="{{ route('admin.tenants.attendance-reopen-permissions.store', $tenant) }}" class="mt-4 grid gap-4">
                    @csrf
                    <label class="block text-sm font-medium text-gray-700">Usuario
                        <select name="target_user_id" required class="mt-1 block w-full rounded border-gray-300 shadow-sm">
                            <option value="">Selecciona un usuario</option>
                            @foreach ($tenant->memberships as $membership)
                                <option value="{{ $membership->user_id }}">{{ $membership->user->name }} ({{ $membership->user->email }}){{ $membership->can_reopen_locked_days ? ' — permiso concedido' : '' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-medium text-gray-700">Motivo
                        <input name="reason" maxlength="500" required class="mt-1 block w-full rounded border-gray-300 shadow-sm">
                    </label>
                    <label class="block text-sm font-medium text-gray-700">Confirma tu contraseña
                        <input type="password" name="current_password" autocomplete="current-password" required class="mt-1 block w-full rounded border-gray-300 shadow-sm">
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="confirmation" value="1" required>
                        Confirmo que deseo conceder este permiso.
                    </label>
                    <div><button class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">Conceder permiso</button></div>
                </form>
            </section>
        @endif

        <form method="POST" action="{{ $tenant->exists ? route('admin.tenants.update', $tenant) : route('admin.tenants.store') }}" class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg">
            @csrf
            @if ($tenant->exists) @method('PUT') @endif

            <div class="grid gap-5 md:grid-cols-2">
                <label class="block text-sm font-medium text-gray-700">Nombre
                    <input name="name" value="{{ old('name', $tenant->name) }}" required class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </label>
                <label class="block text-sm font-medium text-gray-700">Plan
                    <select name="plan_id" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        <option value="">Sin plan</option>
                        @foreach ($plans as $plan)<option value="{{ $plan->id }}" @selected((string) old('plan_id', $tenant->plan_id) === (string) $plan->id)>{{ $plan->name }} ({{ $plan->code }})</option>@endforeach
                    </select>
                </label>
                <label class="block text-sm font-medium text-gray-700">Estado
                    <select name="status" required class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        @foreach (['provisioning' => 'En preparación', 'active' => 'Activa', 'suspended' => 'Suspendida', 'cancelled' => 'Cancelada'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('status', $tenant->status ?: 'provisioning') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm font-medium text-gray-700">Zona horaria
                    <input name="timezone" value="{{ old('timezone', $tenant->timezone ?: 'America/Mexico_City') }}" required class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </label>
                @unless ($tenant->exists)
                    <label class="block text-sm font-medium text-gray-700">Nombre del administrador inicial
                        <input name="admin_name" value="{{ old('admin_name') }}" required autocomplete="name" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    </label>
                    <label class="block text-sm font-medium text-gray-700">Correo del administrador inicial
                        <input type="email" name="admin_email" value="{{ old('admin_email') }}" required autocomplete="email" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                    </label>
                @endunless
            </div>

            <details class="rounded border border-gray-200 p-4">
                <summary class="cursor-pointer font-semibold text-gray-900">Configuración avanzada de BD (autogenerada)</summary>
                <div class="mt-4 space-y-5">
                    <p class="text-sm text-gray-500">El identificador y la base de datos se generan automáticamente si los dejas vacíos. Guarda solo la referencia del secreto; nunca escribas aquí una contraseña.</p>
                    <div class="grid gap-5 md:grid-cols-2">
                        <label class="block text-sm font-medium text-gray-700">Identificador
                            <input name="slug" value="{{ old('slug', $tenant->slug) }}" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Dominio principal
                            <input name="primary_domain" value="{{ old('primary_domain', $tenant->primary_domain) }}" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Nombre de base
                            <input name="database[database_name]" value="{{ old('database.database_name', $tenant->database?->database_name) }}" placeholder="Generado al guardar" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Host
                            <input name="database[host]" value="{{ old('database.host', $tenant->database?->host ?? $databaseDefaults['host']) }}" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Puerto
                            <input type="number" min="1" max="65535" name="database[port]" value="{{ old('database.port', $tenant->database?->port ?? $databaseDefaults['port']) }}" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Usuario de BD
                            <input name="database[username]" value="{{ old('database.username', $tenant->database?->username ?? $databaseDefaults['username']) }}" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Referencia de secreto
                            <input name="database[credential_secret_ref]" value="{{ old('database.credential_secret_ref', $tenant->database?->credential_secret_ref ?? $databaseDefaults['credential_secret_ref']) }}" placeholder="secret:tenant-acme-db" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        </label>
                        <label class="block text-sm font-medium text-gray-700">Modo SSL
                            <select name="database[sslmode]" class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                                @foreach (['prefer', 'require', 'verify-ca', 'verify-full', 'disable'] as $mode)<option value="{{ $mode }}" @selected(old('database.sslmode', $tenant->database?->sslmode ?? $databaseDefaults['sslmode']) === $mode)>{{ $mode }}</option>@endforeach
                            </select>
                        </label>
                        <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
                            <input type="hidden" name="database[is_active]" value="0">
                            <input type="checkbox" name="database[is_active]" value="1" @checked(old('database.is_active', $tenant->database?->is_active ?? true)) class="rounded border-gray-300 text-emerald-800 focus:ring-emerald-700">
                            Conexión activa
                        </label>
                    </div>
                    @if ($tenant->database?->last_migrated_at)<p class="text-sm text-gray-500">Última migración: {{ $tenant->database->last_migrated_at }}</p>@endif
                </div>
            </details>

            <div class="flex items-center justify-between border-t border-gray-200 pt-5">
                <a href="{{ route('admin.tenants.index') }}" class="text-sm text-gray-600 underline">Volver</a>
                <button class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">Guardar empresa</button>
            </div>
        </form>
    </div>
</x-app-layout>