<script setup>
import { Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
defineProps({ mode: String, coveredUntil: String, graceUntil: String, cutoff: String,
  reconciliationPending: Boolean, canRequestRecovery: Boolean, recoveryRequests: Array })
const recoveryReference = ref('')
const recoveryPurpose = ref('portability')
const csrfToken = typeof document === 'undefined' ? '' : (document.querySelector('meta[name="csrf-token"]')?.content || '')
const requestRecovery = () => router.post(route('portfolio.recovery.request'), {
  reference: recoveryReference.value, purpose: recoveryPurpose.value
})
const labels = {
  active: 'Activa', grace: 'Período de gracia', suspended: 'Suspendida', archived: 'Archivada',
  reactivating: 'Reactivación en proceso', sync_pending: 'Sincronización pendiente',
  core_unavailable: 'Core temporalmente inaccesible', blocked: 'Bloqueada por seguridad', none: 'Sin cobertura confirmada',
}
const descriptions = {
  active: 'La cartera puede operar según los permisos de cada miembro.',
  grace: 'La renovación falló. Las operaciones siguen disponibles durante la gracia. Regulariza el pago antes del vencimiento.',
  suspended: 'Las operaciones están suspendidas. Los registros disponibles corresponden al corte indicado.',
  archived: 'El procesamiento automático está detenido. Los datos se conservan y puedes contratar un nuevo periodo.',
  reactivating: 'Se están recuperando y verificando los movimientos. El acceso operativo espera a que termine el proceso.',
  sync_pending: 'La cobertura aún no se ha verificado. Intenta sincronizar de nuevo.',
  core_unavailable: 'No se pudo verificar la cobertura con Core. Esto no confirma un impago.',
  none: 'No hay cobertura comercial confirmada.',
}
const date = value => value ? new Date(value).toLocaleString('es') : ''
</script>
<template>
  <AuthenticatedLayout>
    <section class="mx-auto max-w-3xl space-y-5 rounded-2xl bg-white p-6 shadow">
      <h1 class="text-2xl font-semibold">{{ labels[mode] || 'Estado comercial' }}</h1>
      <p role="status">{{ descriptions[mode] }}</p>
      <p v-if="coveredUntil">Cobertura confirmada hasta {{ date(coveredUntil) }}</p>
      <p v-if="graceUntil">Fin de la gracia · {{ date(graceUntil) }}</p>
      <p v-if="cutoff">Corte histórico · {{ date(cutoff) }}</p>
      <div v-if="cutoff && ['suspended','archived','reactivating','core_unavailable','sync_pending'].includes(mode)" class="flex flex-wrap gap-4">
        <Link :href="route('history.index', { kind: 'clients' })" class="underline">Clientes históricos</Link>
        <Link :href="route('history.index', { kind: 'loans' })" class="underline">Préstamos históricos</Link>
      </div>
      <p v-if="reconciliationPending">Las comunicaciones permanecen pausadas hasta que la persona propietaria confirme la conciliación.</p>
      <button v-if="reconciliationPending && mode === 'active' && $page.props.tenantRole === 'owner'"
        class="rounded border px-4 py-2" @click="router.post(route('portfolio.reconciliation.confirm'))">Confirmar conciliación</button>
      <div class="flex flex-wrap gap-4">
        <Link v-if="$page.props.tenantRole === 'owner'" :href="route('commercial.index')" class="underline">Gestionar membresía</Link>
        <Link :href="route('portfolio.status')" class="underline">Actualizar estado</Link>
        <Link v-if="mode === 'active' || mode === 'grace'" :href="route('dashboard')" class="underline">Ir al dashboard</Link>
      </div>
      <section v-if="canRequestRecovery" class="space-y-2 border-t pt-4">
        <h2 class="font-semibold">Recuperación integral de datos</h2>
        <p>La administración revisará la solicitud antes de habilitar una descarga de un solo uso.</p>
        <form v-if="!recoveryRequests?.length" class="flex flex-wrap gap-2" @submit.prevent="requestRecovery">
          <input v-model="recoveryReference" required pattern="[A-Za-z0-9._-]{3,120}" placeholder="Referencia del caso" class="rounded border px-2">
          <select v-model="recoveryPurpose" class="rounded border px-2">
            <option value="portability">Portabilidad</option>
            <option value="termination">Terminación</option>
            <option value="support">Soporte</option>
          </select>
          <button class="rounded border px-3">Solicitar</button>
        </form>
        <div v-for="item in recoveryRequests" :key="item.id">
          <span>{{ item.state === 'approved' ? 'Aprobada' : 'Pendiente de revisión' }} · vence {{ date(item.expires_at) }}</span>
          <form v-if="item.state === 'approved'" method="post" :action="route('portfolio.recovery.download', item.id)" class="ml-2 inline">
            <input type="hidden" name="_token" :value="csrfToken">
            <button type="submit" class="rounded border px-3">Descargar una vez</button>
          </form>
        </div>
      </section>
      <p class="text-sm text-surface-600">Para soporte adicional, contacta a la administración de Presto.</p>
    </section>
  </AuthenticatedLayout>
</template>
