<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Head, usePage } from '@inertiajs/vue3'

defineProps({ googleEnabled: Boolean })
const page = usePage()
</script>

<template>
  <GuestLayout>
    <Head title="Acceso con Caona" />
    <h1 class="text-xl font-semibold">Acceso a Presto</h1>
    <p class="mt-2 text-sm text-slate-600">Tu identidad y seguridad se gestionan en Caona.</p>
    <p v-if="page.props.flash?.error" role="alert" class="mt-3 text-sm text-red-700">{{ page.props.flash.error }}</p>
    <div class="mt-5 space-y-3">
      <a class="block rounded bg-indigo-700 px-4 py-2 text-center text-white" :href="route('identity.start', 'login')">Iniciar sesión con Caona</a>
      <a class="block rounded border px-4 py-2 text-center" :href="route('identity.start', 'register')">Crear cuenta en Caona</a>
      <a class="block text-center text-sm underline" :href="route('identity.start', 'switch')">Usar otra cuenta</a>
      <a class="block text-center text-sm underline" :href="route('identity.start', 'recover')">Recuperar contraseña</a>
      <a v-if="googleEnabled" class="block text-center text-sm underline" :href="route('identity.start', 'google')">Continuar con Google</a>
    </div>
  </GuestLayout>
</template>