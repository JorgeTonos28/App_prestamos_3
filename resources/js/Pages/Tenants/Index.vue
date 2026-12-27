<script setup>
import { useForm, router, Link } from '@inertiajs/vue3'
defineProps({ memberships: Array, canCreateTenant: Boolean, canAdministerCommercial: Boolean })
const form = useForm({ name: '' })
</script>
<template>
  <main class="mx-auto max-w-xl p-6 space-y-4">
    <h1 class="text-2xl font-semibold">Seleccionar cartera</h1>
    <Link v-if="canAdministerCommercial" :href="route('platform.commercial')" class="block rounded border p-3">Administración comercial</Link>
    <button v-for="m in memberships" :key="m.id" class="block w-full rounded border p-3 text-left" @click="router.post(route('tenants.select', m.tenant.public_id))">{{ m.tenant.name }} · {{ m.role }}</button>
    <form v-if="canCreateTenant" class="space-y-2" @submit.prevent="form.post(route('tenants.store'))">
      <label>Nombre de la nueva cartera <input v-model="form.name" class="border p-2" required /></label>
      <p v-if="form.errors.name">{{ form.errors.name }}</p>
      <button :disabled="form.processing" class="rounded border p-2">Crear cartera</button>
    </form>
  </main>
</template>
