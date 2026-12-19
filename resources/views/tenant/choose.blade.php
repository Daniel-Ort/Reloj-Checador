<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold text-gray-800">Selecciona una empresa</h2></x-slot>
    <div class="mx-auto max-w-3xl px-4 py-8 sm:px-6 lg:px-8">
        <form method="POST" action="{{ route('tenant.select') }}" class="space-y-5 bg-white p-6 shadow-sm sm:rounded-lg">
            @csrf
            @foreach ($tenants as $tenant)
                <label class="flex cursor-pointer items-center justify-between gap-4 border-b border-gray-100 py-4">
                    <span><span class="block font-medium text-gray-900">{{ $tenant->name }}</span><span class="text-sm text-gray-500">{{ str_replace('_', ' ', $tenant->role) }}</span></span>
                    <input type="radio" name="tenant_id" value="{{ $tenant->id }}" required class="border-gray-300 text-emerald-800 focus:ring-emerald-700">
                </label>
            @endforeach
            @error('tenant_id')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
            <div class="text-right"><button class="rounded bg-emerald-800 px-4 py-2 text-sm font-semibold text-white">Continuar</button></div>
        </form>
    </div>
</x-app-layout>