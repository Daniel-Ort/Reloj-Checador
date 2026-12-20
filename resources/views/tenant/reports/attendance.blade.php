<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-800">Reporte de asistencia</h2>
    </x-slot>

    <div class="mx-auto max-w-7xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        @if ($pendingCount > 0)
            <p role="status" class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900">
                Hay {{ $pendingCount }} cálculo(s) pendientes o fallidos. Los datos de los empleados afectados podrían estar desactualizados.
            </p>
        @endif
        <form method="GET" action="{{ route('tenant.reports.attendance') }}" class="space-y-5 rounded-lg bg-white p-5 shadow-sm">
            <fieldset>
                <legend class="text-sm font-semibold text-gray-900">Tipo de periodo</legend>
                <div class="mt-3 flex flex-wrap gap-x-6 gap-y-3">
                    @foreach (['range' => 'Rango de fechas', 'iso_week' => 'Semana ISO', 'fortnight' => 'Quincena'] as $value => $label)
                        <label class="inline-flex items-center gap-2 text-sm text-gray-700">
                            <input type="radio" name="period" value="{{ $value }}" @checked($filters['period'] === $value) class="period-mode text-emerald-800 focus:ring-emerald-700">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <label class="inline-flex items-center gap-2 text-sm text-gray-700">
                <input id="combine_temporal" name="combine_temporal" type="checkbox" value="1" @checked(! empty($filters['combine_temporal'])) class="text-emerald-800 focus:ring-emerald-700">
                Mantener combinaciones temporales explícitas al cambiar de modalidad
            </label>

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div data-period-group="range">
                    <label for="date_from" class="block text-sm font-medium text-gray-700">Desde (inclusive)</label>
                    <input id="date_from" name="date_from" type="date" value="{{ $filters['date_from'] ?? '' }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </div>
                <div data-period-group="range">
                    <label for="date_to" class="block text-sm font-medium text-gray-700">Hasta (inclusive)</label>
                    <input id="date_to" name="date_to" type="date" value="{{ $filters['date_to'] ?? '' }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </div>
                <div data-period-group="iso_week">
                    <label for="iso_year" class="block text-sm font-medium text-gray-700">Año ISO</label>
                    <input id="iso_year" name="iso_year" type="number" min="2000" max="9999" value="{{ $filters['iso_year'] ?? '' }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </div>
                <div data-period-group="iso_week">
                    <label for="iso_week" class="block text-sm font-medium text-gray-700">Semana ISO</label>
                    <input id="iso_week" name="iso_week" type="number" min="1" max="53" value="{{ $filters['iso_week'] ?? '' }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </div>
                <div data-period-group="fortnight">
                    <label for="fortnight_year" class="block text-sm font-medium text-gray-700">Año de quincena</label>
                    <input id="fortnight_year" name="fortnight_year" type="number" min="2000" max="9999" value="{{ $filters['fortnight_year'] ?? '' }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </div>
                <div data-period-group="fortnight">
                    <label for="fortnight_month" class="block text-sm font-medium text-gray-700">Mes de quincena</label>
                    <input id="fortnight_month" name="fortnight_month" type="number" min="1" max="12" value="{{ $filters['fortnight_month'] ?? '' }}" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                </div>
                <div data-period-group="fortnight">
                    <label for="fortnight_half" class="block text-sm font-medium text-gray-700">Quincena</label>
                    <select id="fortnight_half" name="fortnight_half" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        <option value="">Selecciona</option>
                        <option value="1" @selected((string) ($filters['fortnight_half'] ?? '') === '1')>1 (días 1 a 15)</option>
                        <option value="2" @selected((string) ($filters['fortnight_half'] ?? '') === '2')>2 (día 16 al cierre)</option>
                    </select>
                </div>
                <div>
                    <label for="employee_id" class="block text-sm font-medium text-gray-700">Empleado</label>
                    <select id="employee_id" name="employee_id" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        <option value="">Todos los empleados</option>
                        @foreach ($employees as $employee)
                            <option value="{{ $employee->id }}" @selected((string) ($filters['employee_id'] ?? '') === (string) $employee->id)>{{ $employee->employee_code }} — {{ $employee->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="branch_id" class="block text-sm font-medium text-gray-700">Sucursal histórica de la jornada</label>
                    <select id="branch_id" name="branch_id" class="mt-1 block min-h-11 w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-700 focus:ring-emerald-700">
                        <option value="">Todas las sucursales</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @selected((string) ($filters['branch_id'] ?? '') === (string) $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <fieldset>
                <legend class="text-sm font-semibold text-gray-700">Días de la semana (ISO)</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach ([1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'] as $value => $label)
                        <label class="inline-flex items-center gap-2 rounded border border-gray-200 px-3 py-2 text-sm text-gray-700">
                            <input type="checkbox" name="weekdays[]" value="{{ $value }}" @checked(in_array($value, $filters['weekdays'] ?? [], false)) class="text-emerald-800 focus:ring-emerald-700">
                            {{ $value }} · {{ $label }}
                        </label>
                    @endforeach
                </div>
            </fieldset>

            @if ($errors->any())
                <div class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
                    <p class="font-semibold">Revisa los filtros.</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded bg-emerald-800 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-900 focus:outline-none focus:ring-4 focus:ring-emerald-300">Aplicar filtros</button>
            <script>
                (() => {
                    const form = document.currentScript.closest('form');
                    const preserve = form.querySelector('#combine_temporal');
                    const groups = form.querySelectorAll('[data-period-group]');
                    const modes = form.querySelectorAll('.period-mode');

                    const clearInactiveGroups = () => {
                        if (preserve.checked) {
                            return;
                        }

                        const selected = form.querySelector('.period-mode:checked')?.value;

                        groups.forEach((field) => {
                            if (field.dataset.periodGroup !== selected) {
                                field.querySelectorAll('input, select').forEach((input) => {
                                    if (input instanceof HTMLSelectElement) {
                                        input.selectedIndex = 0;
                                    } else {
                                        input.value = '';
                                    }
                                });
                            }
                        });
                    };

                    modes.forEach((mode) => mode.addEventListener('change', clearInactiveGroups));
                    form.addEventListener('submit', clearInactiveGroups);
                })();
            </script>
        </form>

        <section class="overflow-hidden rounded-lg bg-white shadow-sm">
            <div class="border-b border-gray-200 px-5 py-4">
                <h3 class="font-semibold text-gray-900">Periodo: {{ $periodLabel }}</h3>
                <p class="mt-1 text-sm text-gray-600">Cada fila agrupa los registros filtrados de un empleado por {{ $isFortnight ? 'quincena' : 'semana ISO' }}. Las horas se presentan como H:MM sin truncar minutos.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <caption class="sr-only">Matriz semanal de asistencia para {{ $periodLabel }}</caption>
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-600">
                        <tr>
                            <th scope="col" class="px-5 py-3">Empleado</th>
                            <th scope="col" class="px-5 py-3">{{ $isFortnight ? 'Quincena' : 'Semana ISO' }}</th>
                            <th scope="col" class="px-5 py-3">Sucursal</th>
                            @foreach ($weekdays as $weekday)
                                <th scope="col" class="px-3 py-3">{{ $weekday }}</th>
                            @endforeach
                            <th scope="col" class="px-5 py-3">Totales</th>
                            <th scope="col" class="px-5 py-3">Incidencias</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-sm text-gray-800">
                        @forelse ($groups as $group)
                            <tr>
                                <td class="px-5 py-4">
                                    <span class="font-medium">{{ $group->employee_name }}</span>
                                    <span class="block text-xs text-gray-500">{{ $group->employee_code }}</span>
                                </td>
                                <td class="whitespace-nowrap px-5 py-4 font-semibold">{{ $group->iso_label }}</td>
                                <td class="px-5 py-4">
                                    {{ $group->branches === [] ? 'Sin sucursal registrada' : implode(', ', $group->branches) }}
                                </td>
                                @foreach ($isFortnight ? [] : $group->days as $day)
                                    <td class="min-w-32 px-3 py-4 align-top">
                                        @if ($day === null)
                                            <span class="text-gray-400">—</span>
                                        @else
                                            <dl class="space-y-1 text-xs">
                                                <div><dt class="sr-only">Fecha</dt><dd class="font-semibold">{{ $day->work_date }}</dd></div>
                                                <div><dt class="inline text-gray-500">Trab.</dt><dd class="inline font-medium">{{ $day->worked_display }}</dd></div>
                                                <div><dt class="inline text-gray-500">Reg.</dt><dd class="inline">{{ $day->regular_display ?? 'N/D' }}</dd></div>
                                                <div><dt class="inline text-gray-500">Doble</dt><dd class="inline">{{ $day->double_display ?? 'N/D' }}</dd></div>
                                                <div><dt class="inline text-gray-500">Triple</dt><dd class="inline">{{ $day->triple_display ?? 'N/D' }}</dd></div>
                                                <div><dt class="sr-only">Estado</dt><dd class="font-medium">{{ $day->status }}</dd></div>
                                            </dl>
                                            @if (! $day->is_verified)
                                                <ul class="mt-2 list-disc pl-4 text-xs text-amber-900">
                                                    @foreach ($day->warnings as $warning)
                                                        <li>{{ $warning }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        @endif
                                        @foreach ($group->locked_deltas as $delta)
                                            <div class="mt-2 text-xs">
                                                <span class="font-medium">Diferencias contra jornada cerrada {{ $delta['work_date'] }}:</span>
                                                @foreach (['worked_minutes' => 'trabajados', 'base_minutes' => 'base', 'above_shift_minutes' => 'sobre turno', 'overtime_double_minutes' => 'dobles', 'overtime_triple_minutes' => 'triples', 'scheduled_minutes' => 'programados', 'weekly_cap_minutes' => 'límite semanal'] as $field => $label)
                                                    <span class="block">{{ $label }}: {{ isset($delta['delta'][$field]) ? sprintf('%+d min', $delta['delta'][$field]) : 'N/D' }}</span>
                                                @endforeach
                                                <span class="block">residuo: {{ isset($delta['delta']['remainder_microseconds']) ? sprintf('%+d μs', $delta['delta']['remainder_microseconds']) : 'N/D' }}</span>
                                            </div>
                                        @endforeach
                                    </td>
                                @endforeach
                                @if ($isFortnight)
                                    <td colspan="7" class="px-3 py-4 align-top">
                                        <div class="space-y-2">
                                            @foreach ($group->weeks as $week)
                                                <div class="rounded border border-gray-200 p-2 text-xs">
                                                    <span class="font-semibold">{{ $week->iso_label }}</span>
                                                    <span class="ml-2 text-gray-600">{{ $week->worked_display }} trabajadas</span>
                                                    <span class="ml-2 {{ $week->is_verified ? 'text-emerald-800' : 'text-amber-800' }}">
                                                        {{ $week->is_verified ? 'Clasificación disponible' : 'Clasificación pendiente' }}
                                                    </span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </td>
                                @endif
                                <td class="whitespace-nowrap px-5 py-4 align-top">
                                    <dl class="space-y-1">
                                        <div><dt class="inline text-gray-500">Trab.</dt><dd class="inline font-medium">{{ $group->worked_display }}</dd></div>
                                        <div><dt class="inline text-gray-500">Reg.</dt><dd class="inline">{{ $group->regular_display ?? 'N/D' }}</dd></div>
                                        <div><dt class="inline text-gray-500">Doble</dt><dd class="inline">{{ $group->double_display ?? 'N/D' }}</dd></div>
                                        <div><dt class="inline text-gray-500">Triple</dt><dd class="inline">{{ $group->triple_display ?? 'N/D' }}</dd></div>
                                    </dl>
                                    <p class="mt-2 text-xs font-medium {{ $group->is_verified ? 'text-emerald-800' : 'text-amber-800' }}">
                                        {{ $group->is_verified ? 'Clasificación disponible' : 'Clasificación pendiente' }}
                                    </p>
                                </td>
                                <td class="min-w-64 px-5 py-4 align-top">
                                    @if ($group->incident_details === [])
                                        <span class="text-gray-500">Sin incidencias</span>
                                    @else
                                        <ul class="space-y-2 text-xs">
                                            @foreach ($group->incident_details as $incident)
                                                <li>
                                                    <span class="block font-medium">{{ $incident['description'] }}</span>
                                                    <code class="text-gray-500">{{ $incident['code'] }}</code>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="12" class="px-5 py-8 text-center text-gray-600">No hay periodos que coincidan con los filtros.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <nav class="p-5" aria-label="Páginas de grupos semanales">{{ $groups->links() }}</nav>
        </section>
    </div>
</x-app-layout>
