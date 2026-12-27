<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Head, useForm } from '@inertiajs/vue3'
defineProps({ email: String })
const link = useForm({ email: '', password: '', confirm: false })
const create = useForm({ confirm: false })
</script>

<template>
  <GuestLayout>
    <Head title="Vincular identidad" />
    <h1 class="text-xl font-semibold">Completa tu acceso</h1>
    <p class="mt-2 text-sm text-slate-600">Identidad verificada en Caona · {{ email }}</p>
    <p class="mt-4 text-sm">Si ya usabas Presto, vincula tu cuenta local con sus credenciales actuales. Conservaremos tu historial y cartera.</p>
    <form class="mt-4 space-y-3" @submit.prevent="link.post(route('identity.link'), { onFinish: () => link.reset('password') })">
      <label class="block">Correo local <input v-model="link.email" type="email" autocomplete="username" required class="block w-full rounded border p-2" /></label>
      <label class="block">Contraseña local <input v-model="link.password" type="password" autocomplete="current-password" required class="block w-full rounded border p-2" /></label>
      <label class="flex gap-2 text-sm"><input v-model="link.confirm" type="checkbox" required /> Confirmo vincular esta cuenta con mi identidad de Caona.</label>
      <p v-if="link.hasErrors" role="alert" class="text-sm text-red-700">{{ Object.values(link.errors).join(' ') }}</p>
      <button :disabled="link.processing" class="rounded bg-indigo-700 px-4 py-2 text-white">Vincular cuenta existente</button>
    </form>
    <form class="mt-6 space-y-3 border-t pt-4" @submit.prevent="create.post(route('identity.create'))">
      <label class="flex gap-2 text-sm"><input v-model="create.confirm" type="checkbox" required /> Soy nuevo en Presto y no tengo una cuenta local que vincular.</label>
      <p v-if="create.hasErrors" role="alert" class="text-sm text-red-700">{{ Object.values(create.errors).join(' ') }}</p>
      <button :disabled="create.processing" class="rounded border px-4 py-2">Continuar como usuario nuevo</button>
    </form>
  </GuestLayout>
</template>