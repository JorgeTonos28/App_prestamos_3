<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Head } from '@inertiajs/vue3'
defineProps({ coreUrl: String })
</script>

<template>
  <GuestLayout>
    <Head title="Sesión cerrada" />
    <h1 class="text-xl font-semibold">Sesión de Presto cerrada</h1>
    <p class="mt-3 text-sm text-slate-600">La sesión de Caona puede seguir abierta en otras aplicaciones. Puedes cerrarla desde Caona.</p>
    <a v-if="coreUrl" :href="coreUrl" class="mt-3 block underline">Abrir Caona</a>
    <a class="mt-5 block rounded border p-2 text-center" :href="route('login')">Volver al acceso</a>
  </GuestLayout>
</template>