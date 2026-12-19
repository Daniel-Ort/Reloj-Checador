<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-800">Reloj Checador · {{ $tenant->name }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl px-4 py-6 sm:px-6 sm:py-10">
        <section
            class="overflow-hidden rounded-3xl bg-slate-950 text-white shadow-2xl ring-1 ring-slate-900"
            data-kiosk
            data-endpoint="{{ route('tenant.clock.punches.store') }}"
            data-server-time="{{ $serverTime }}"
            data-timezone="{{ $timezone }}"
        >
            <header class="space-y-3 bg-slate-900 px-5 py-6 text-center sm:px-8">
                <p class="text-sm font-bold uppercase tracking-[0.2em] text-emerald-300">Reloj Checador</p>
                <p class="text-5xl font-black tabular-nums sm:text-6xl" id="kiosk-clock" aria-live="off">--:--:--</p>
                <p class="text-base font-medium text-slate-200" id="kiosk-date"></p>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Zona horaria: {{ $timezone }}</p>
            </header>

            <div class="space-y-6 p-5 sm:p-8">
                <form id="kiosk-form" class="space-y-6" method="POST" action="{{ route('tenant.clock.punches.store') }}">
                    @csrf

                    <div class="grid gap-5">
                        <div>
                            <label for="employee-code" class="mb-2 block text-sm font-bold uppercase tracking-wide text-slate-200">
                                Número de empleado
                            </label>
                            <input
                                id="employee-code"
                                name="employee_code"
                                type="text"
                                inputmode="numeric"
                                autocomplete="off"
                                required
                                maxlength="64"
                                class="block min-h-16 w-full rounded-xl border-4 border-slate-500 bg-white px-4 text-2xl font-bold text-slate-950 shadow-inner focus:border-emerald-400 focus:outline-none focus:ring-4 focus:ring-emerald-400/40"
                                aria-describedby="active-field"
                            >
                        </div>

                        <div>
                            <label for="employee-pin" class="mb-2 block text-sm font-bold uppercase tracking-wide text-slate-200">
                                PIN
                            </label>
                            <input
                                id="employee-pin"
                                name="pin"
                                type="password"
                                inputmode="numeric"
                                autocomplete="new-password"
                                required
                                maxlength="12"
                                class="block min-h-16 w-full rounded-xl border-4 border-slate-500 bg-white px-4 text-2xl font-bold tracking-[0.35em] text-slate-950 shadow-inner focus:border-emerald-400 focus:outline-none focus:ring-4 focus:ring-emerald-400/40"
                                aria-describedby="active-field"
                            >
                        </div>
                    </div>

                    <p id="active-field" class="rounded-lg bg-slate-800 px-4 py-3 text-center text-sm font-bold text-emerald-200" aria-live="polite">
                        Campo activo: Número de empleado
                    </p>

                    <div class="grid grid-cols-3 gap-3 sm:gap-4" aria-label="Teclado numérico">
                        @foreach (range(1, 9) as $digit)
                            <button type="button" data-key="{{ $digit }}" class="min-h-16 rounded-xl border-2 border-slate-500 bg-slate-800 text-3xl font-black text-white shadow-lg transition hover:bg-slate-700 focus:outline-none focus:ring-4 focus:ring-emerald-400 active:scale-95">
                                {{ $digit }}
                            </button>
                        @endforeach

                        <button type="button" data-action="erase" class="min-h-16 rounded-xl border-2 border-amber-400 bg-amber-500 px-2 text-sm font-black text-slate-950 shadow-lg transition hover:bg-amber-400 focus:outline-none focus:ring-4 focus:ring-amber-200">
                            Borrar
                        </button>
                        <button type="button" data-key="0" class="min-h-16 rounded-xl border-2 border-slate-500 bg-slate-800 text-3xl font-black text-white shadow-lg transition hover:bg-slate-700 focus:outline-none focus:ring-4 focus:ring-emerald-400 active:scale-95">
                            0
                        </button>
                        <button type="button" data-action="clear" class="min-h-16 rounded-xl border-2 border-rose-400 bg-rose-600 px-2 text-sm font-black text-white shadow-lg transition hover:bg-rose-500 focus:outline-none focus:ring-4 focus:ring-rose-200">
                            Limpiar
                        </button>
                    </div>

                    <button id="submit-punch" type="submit" class="min-h-16 w-full rounded-xl bg-emerald-400 px-5 py-4 text-xl font-black text-slate-950 shadow-lg transition hover:bg-emerald-300 focus:outline-none focus:ring-4 focus:ring-emerald-200 disabled:cursor-wait disabled:opacity-60">
                        Registrar checada
                    </button>
                </form>

                <p id="kiosk-status" class="min-h-6 text-center text-base font-semibold text-slate-100" role="status" aria-live="polite"></p>

                <section id="punch-feedback" class="hidden rounded-2xl border-2 border-emerald-300 bg-emerald-950 p-5 text-center" aria-live="polite">
                    <p class="text-sm font-bold uppercase tracking-wide text-emerald-200">Checada registrada</p>
                    <p id="feedback-employee" class="mt-2 text-2xl font-black text-white"></p>
                    <p id="feedback-direction" class="mt-1 text-xl font-bold text-emerald-200"></p>
                    <p id="feedback-time" class="mt-1 text-lg font-semibold text-white"></p>
                </section>
            </div>
        </section>
    </div>

    <script>
        (() => {
            const kiosk = document.querySelector('[data-kiosk]');
            const employeeCodeInput = document.getElementById('employee-code');
            const pinInput = document.getElementById('employee-pin');
            const form = document.getElementById('kiosk-form');
            const submitButton = document.getElementById('submit-punch');
            const status = document.getElementById('kiosk-status');
            const feedback = document.getElementById('punch-feedback');
            const activeFieldIndicator = document.getElementById('active-field');
            const clock = document.getElementById('kiosk-clock');
            const date = document.getElementById('kiosk-date');
            let activeInput = employeeCodeInput;
            let requestInFlight = false;
            let clientEventId = createUuid();

            function createUuid() {
                if (typeof crypto.randomUUID === 'function') {
                    return crypto.randomUUID();
                }

                const bytes = crypto.getRandomValues(new Uint8Array(16));
                bytes[6] = (bytes[6] & 0x0f) | 0x40;
                bytes[8] = (bytes[8] & 0x3f) | 0x80;
                const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

                return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
            }

            function setActiveInput(input) {
                activeInput = input;
                activeFieldIndicator.textContent = `Campo activo: ${input === employeeCodeInput ? 'Número de empleado' : 'PIN'}`;

                [employeeCodeInput, pinInput].forEach((field) => {
                    field.classList.toggle('border-emerald-400', field === input);
                    field.classList.toggle('border-slate-500', field !== input);
                });
            }

            setActiveInput(employeeCodeInput);

            [employeeCodeInput, pinInput].forEach((input) => {
                input.addEventListener('focus', () => setActiveInput(input));
            });

            document.querySelectorAll('[data-key]').forEach((button) => {
                button.addEventListener('click', () => {
                    activeInput.value += button.dataset.key;
                    activeInput.dispatchEvent(new Event('input', { bubbles: true }));
                    activeInput.focus();
                });
            });

            document.querySelector('[data-action="erase"]').addEventListener('click', () => {
                activeInput.value = activeInput.value.slice(0, -1);
                activeInput.dispatchEvent(new Event('input', { bubbles: true }));
                activeInput.focus();
            });

            document.querySelector('[data-action="clear"]').addEventListener('click', () => {
                employeeCodeInput.value = '';
                pinInput.value = '';
                status.textContent = '';
                feedback.classList.add('hidden');
                activeInput.focus();
            });

            const startedAt = performance.now();
            const serverTime = Number(kiosk.dataset.serverTime);
            const dateFormatter = new Intl.DateTimeFormat('es-MX', {
                timeZone: kiosk.dataset.timezone,
                weekday: 'long',
                year: 'numeric',
                month: 'long',
                day: 'numeric',
            });
            const timeFormatter = new Intl.DateTimeFormat('es-MX', {
                timeZone: kiosk.dataset.timezone,
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
            });

            function updateClock() {
                const now = new Date(serverTime + (performance.now() - startedAt));
                clock.textContent = timeFormatter.format(now);
                date.textContent = dateFormatter.format(now);
            }

            updateClock();
            window.setInterval(updateClock, 1000);

            form.addEventListener('submit', async (event) => {
                event.preventDefault();

                if (requestInFlight) {
                    return;
                }

                requestInFlight = true;
                submitButton.disabled = true;
                status.textContent = 'Validando PIN…';
                feedback.classList.add('hidden');

                try {
                    const response = await fetch(kiosk.dataset.endpoint, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({
                            employee_code: employeeCodeInput.value,
                            pin: pinInput.value,
                            client_event_id: clientEventId,
                        }),
                    });
                    const result = await response.json();

                    if (!response.ok) {
                        status.textContent = result.message || 'No se pudo registrar la checada. Inténtalo de nuevo.';
                        return;
                    }

                    document.getElementById('feedback-employee').textContent =
                        `${result.punch.employee.name} · ${result.punch.employee.employee_code}`;
                    document.getElementById('feedback-direction').textContent = result.punch.direction_label;
                    document.getElementById('feedback-time').textContent =
                        `${result.punch.punched_at_local} (${result.punch.timezone})`;
                    feedback.classList.remove('hidden');
                    status.textContent = result.message;
                    pinInput.value = '';
                    clientEventId = createUuid();
                    setActiveInput(employeeCodeInput);
                } catch {
                    status.textContent = 'No se pudo conectar con el servidor. Inténtalo de nuevo.';
                } finally {
                    requestInFlight = false;
                    submitButton.disabled = false;
                }
            });
        })();
    </script>
</x-app-layout>
