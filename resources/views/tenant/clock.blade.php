<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold text-gray-800">Reloj · {{ $tenant->name }}</h2></x-slot>
    <div class="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:px-8">
        <section class="bg-white p-6 shadow-sm sm:rounded-lg">
            <p class="text-gray-900">Tu espacio de reloj está activo para {{ $tenant->name }}.</p>
            <p class="mt-2 text-sm text-gray-500">La captura de checadas se habilitará al completar el módulo de dispositivos y empleados.</p>
        </section>
    </div>
</x-app-layout>