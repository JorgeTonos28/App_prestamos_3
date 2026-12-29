<script setup>
import { Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'

defineProps({ state: String, mode: String, coveredUntil: String, cutoff: String })
const date = value => value ? new Date(value).toLocaleString('es') : ''
</script>

<template>
  <AuthenticatedLayout>
    <main class="mx-auto max-w-3xl space-y-4 rounded-2xl bg-white p-6 shadow">
      <h1 class="text-2xl font-semibold">Membresía de la cartera</h1>
      <p v-if="state === 'exception' && mode === 'active'" role="status">Acceso comercial excepcional autorizado hasta {{ date(coveredUntil) }}.</p>
      <p v-else-if="state === 'activation_required'" role="status">Activa una suscripción para recuperar el acceso operativo. Consulta con soporte para completar la contratación.</p>
      <p v-else-if="mode === 'blocked'" role="alert">El acceso está bloqueado por seguridad. Contacta con soporte.</p>
      <p v-else-if="mode === 'core_unavailable' || mode === 'sync_pending'" role="status">La cobertura aún no se ha podido verificar. Intenta actualizar el estado.</p>
      <p v-else role="status">Estado comercial · {{ mode }}</p>
      <p v-if="coveredUntil && state !== 'exception'">Cobertura confirmada hasta {{ date(coveredUntil) }}.</p>
      <p v-if="cutoff">Corte histórico · {{ date(cutoff) }}</p>
      <Link :href="route('commercial.index')" class="underline">Actualizar estado</Link>
      <Link :href="route('portfolio.status')" class="ml-4 underline">Estado de la cartera</Link>
    </main>
  </AuthenticatedLayout>
</template>