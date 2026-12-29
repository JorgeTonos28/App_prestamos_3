<script setup>
import { router } from '@inertiajs/vue3'
import { ref } from 'vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'

defineProps({ status: Object, catalog: Object, error: String, primary: Boolean, canClaim: Boolean, owners: Array, transfer: Object, canReconcile: Boolean, canTransfer: Boolean })
const target = ref('')
const busy = ref(false)
const post = (name, data = {}) => {
  if (busy.value) return
  router.post(route(name), data, { onStart: () => busy.value = true, onFinish: () => busy.value = false })
}
const price = amount => new Intl.NumberFormat('es', { style: 'currency', currency: 'USD' }).format(amount / 100)
const labels = { monthly: 'Mensual', quarterly: 'Trimestral', semiannual: 'Semestral', annual: 'Anual' }
const states = { none: 'Sin suscripción', pending: 'Contratación pendiente', active: 'Activa', canceling: 'Cancelación al vencimiento',
  renewal_pending: 'Renovación pendiente de confirmar', past_due: 'Pago atrasado', expired: 'Cobertura vencida', blocked: 'Bloqueo de seguridad', manual: 'Cobertura manual temporal',
  sync_pending: 'Sincronización pendiente', checkout_uncertain: 'Contratación sin confirmar', core_unavailable: 'Core temporalmente inaccesible',
  exception: 'Acceso excepcional temporal', activation_required: 'Contratación requerida' }
const blockers = { portal_unconfirmed: 'Hay un portal alojado pendiente de cierre confirmado.',
  checkout_unconfirmed: 'Hay una contratación alojada sin resolver.', account_blocked: 'La cuenta está bloqueada.',
  target_unavailable: 'La identidad de destino no está disponible.', core_unavailable: 'Core no está disponible.' }
</script>

<template>
  <AuthenticatedLayout>
    <main class="mx-auto max-w-4xl space-y-6 p-6">
      <h1 class="text-2xl font-semibold">Membresía de la cartera</h1>
      <p v-if="$page.props.flash?.success" class="text-green-700">{{ $page.props.flash.success }}</p>
      <p v-if="$page.props.flash?.error" class="text-red-700">{{ $page.props.flash.error }}</p>
      <p v-if="error" class="text-red-700">{{ error === 'core_unavailable' ? 'Core está temporalmente inaccesible. No hay cobertura verificada.' : 'La sincronización comercial está pendiente de revisión.' }}</p>
      <section v-if="transfer" class="space-y-2 rounded border p-4">
        <h2 class="font-semibold">Transferencia pendiente</h2>
        <p>{{ blockers[transfer.blocker] || 'Se requiere confirmación de Core.' }}</p>
        <p>Las operaciones comerciales permanecen bloqueadas hasta conciliar la transferencia.</p>
        <button v-if="canReconcile" class="rounded border px-4 py-2" :disabled="busy" @click="post('commercial.reconcile')">Conciliar con Core</button>
      </section>
      <section v-if="!transfer && (canClaim || (primary && !status))" class="rounded border p-4">
        <p>Confirma el vínculo comercial de esta cartera con Caona Core.</p>
        <button class="mt-2 rounded border px-4 py-2" :disabled="busy" @click="post('commercial.bind')">Vincular o sincronizar</button>
      </section>
      <p v-if="!primary && !canClaim">La gestión comercial está asignada a otra persona propietaria.</p>
      <section v-if="status" class="space-y-2 rounded border p-4">
        <h2 class="font-semibold">Estado · {{ states[status.state] || 'Sin verificar' }}</h2>
        <p v-if="status.covered_until">Cobertura hasta {{ new Date(status.covered_until).toLocaleString('es') }}</p>
        <p v-if="status.next_renewal_at">Próxima renovación {{ new Date(status.next_renewal_at).toLocaleString('es') }}</p>
        <p v-if="status.cancel_at_period_end">La renovación está cancelada al final del periodo.</p>
        <p v-if="status.checkout_state === 'uncertain'">Hay una contratación sin confirmar. Consulta de nuevo antes de iniciar otra.</p>
        <p v-if="status.manual_coverage_ended && !status.covered_until">La cobertura manual anterior ha vencido.</p>
        <p v-if="status.state === 'exception'">El acceso excepcional continúa hasta su vencimiento o hasta que un administrador autorizado solicite la activación o lo revoque.</p>
        <p v-if="status.state === 'activation_required'">Selecciona un periodo para iniciar la primera suscripción. La cobertura se confirmará después del pago.</p>
        <button v-if="['active', 'canceling', 'renewal_pending', 'past_due', 'expired'].includes(status.state)"
          class="rounded border px-4 py-2" :disabled="busy" @click="post('commercial.portal')">Administrar pagos en Core</button>
      </section>
      <section v-if="catalog?.offers" class="space-y-3">
        <h2 class="text-xl font-semibold">Planes</h2>
        <p v-if="catalog.offers.every(offer => offer.tax_behavior === 'inclusive')">Importes finales por periodo en USD, con los impuestos aplicables incluidos.</p>
        <p v-else>Importes de referencia por periodo en USD. La configuración fiscal de pruebas puede diferir del precio final publicado.</p>
        <p v-if="catalog.tax_mode === 'automatic'">Stripe calculará los impuestos aplicables en Checkout.</p>
        <p v-else-if="catalog.tax_mode === 'none'">Core no tiene impuestos automáticos configurados para este entorno.</p>
        <p v-else class="text-red-700">La configuración fiscal está pendiente. La contratación está deshabilitada.</p>
        <div class="grid gap-3 sm:grid-cols-2">
          <article v-for="offer in catalog.offers" :key="offer.offer_id" class="space-y-2 rounded border p-4">
            <h3 class="font-semibold">{{ labels[offer.cadence] }}</h3>
            <p>{{ price(offer.amount) }} · {{ offer.months }} mes(es)</p>
            <p>Descuento {{ offer.discount_percent }} %</p>
            <button class="rounded border px-4 py-2" :disabled="busy || !(['none', 'expired', 'activation_required', 'pending', 'checkout_uncertain'].includes(status?.state) || (catalog.environment === 'sandbox' && status?.state === 'manual')) || !['automatic', 'none'].includes(catalog.tax_mode)"
              @click="post('commercial.checkout', { offer_id: offer.offer_id })">Contratar en Stripe</button>
          </article>
        </div>
      </section>
      <form v-if="canTransfer && !transfer && primary && owners?.length > 1" class="space-y-2 rounded border p-4" @submit.prevent="post('commercial.transfer', { user_id: target })">
        <h2 class="font-semibold">Transferir gestión comercial</h2>
        <p>La nueva persona propietaria deberá sincronizar el vínculo con Core.</p>
        <select v-model="target" required class="border p-2">
          <option disabled value="">Selecciona una persona propietaria</option>
          <option v-for="owner in owners" :key="owner.id" :value="owner.id">{{ owner.name }}</option>
        </select>
        <button class="rounded border px-4 py-2" :disabled="busy">Transferir</button>
      </form>
    </main>
  </AuthenticatedLayout>
</template>
