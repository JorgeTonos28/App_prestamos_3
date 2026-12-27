<script setup>
import { Link } from '@inertiajs/vue3';
defineProps({ state: String, message: String });
</script>

<template>
    <main class="min-h-screen bg-surface-50 flex items-center justify-center p-6">
        <section class="max-w-lg rounded-2xl bg-white p-8 shadow">
            <h1 class="text-2xl font-semibold">{{ state === 'blocked' ? 'Acceso bloqueado' : 'Operación restringida' }}</h1>
            <p class="mt-3">{{ message }}</p>
            <p v-if="state !== 'blocked'" class="mt-2 text-sm text-surface-600">El historial sigue disponible para los miembros autorizados.</p>
            <div class="mt-6 flex gap-4">
                <Link :href="route('tenants.index')" class="text-primary-700 underline">Carteras</Link>
                <Link v-if="state !== 'blocked'" :href="route('dashboard')" class="text-primary-700 underline">Consultar historial</Link>
            </div>
        </section>
    </main>
</template>
