<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router, usePage } from '@inertiajs/vue3';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Card, CardContent } from '@/Components/ui/card';
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/Components/ui/table';
import { computed, ref, watch } from 'vue';
import ClientModalForm from '@/Components/ClientModalForm.vue';
import WarningModal from '@/Components/WarningModal.vue';
import axios from 'axios';
import { RadioGroup, RadioGroupItem } from '@/Components/ui/radio-group';

const props = defineProps({
    clients: Array,
    client_id: [String, Number],
    consolidation_data: Object
});

const getTodayDatetimeString = () => {
    const d = new Date();
    // YYYY-MM-DD - Date type only now
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

const page = usePage();
const canConfigureLegal = computed(() => !page.props.tenantRole || ['owner', 'admin'].includes(page.props.tenantRole));

const defaultLateFeeDailyAmount = computed(() => {
    const value = Number(page.props.settings?.global_late_fee_daily_amount ?? 100);
    return Number.isNaN(value) ? 100 : value;
});

const defaultLateFeeGracePeriod = computed(() => {
    const value = Number(page.props.settings?.global_late_fee_grace_period ?? 3);
    return Number.isNaN(value) ? 3 : value;
});

const defaultLegalFeeAmount = computed(() => {
    const value = Number(page.props.settings?.legal_fee_default_amount ?? 1000);
    return Number.isNaN(value) ? 1000 : value;
});

const defaultLegalEntryFeeAmount = computed(() => {
    const value = Number(page.props.settings?.legal_entry_fee_default ?? 4000);
    return Number.isNaN(value) ? 4000 : value;
});

const defaultLateFeeCutoffMode = computed(() => page.props.settings?.global_late_fee_cutoff_mode || 'dynamic_payment');

const defaultPaymentAccrualMode = computed(() => page.props.settings?.global_payment_accrual_mode || 'realtime');
const defaultCutoffCycleMode = computed(() => page.props.settings?.global_cutoff_cycle_mode || 'calendar');
const defaultMonthDayCountMode = computed(() => page.props.settings?.global_month_day_count_mode || 'exact');
const defaultLateFeeTriggerValue = computed(() => Number(page.props.settings?.global_late_fee_trigger_value ?? 3));
const defaultLateFeeDayType = computed(() => page.props.settings?.global_late_fee_day_type || 'business');

const defaultLegalDaysThreshold = computed(() => {
    const value = Number(page.props.settings?.legal_days_overdue_threshold ?? 30);
    return Number.isNaN(value) ? 30 : value;
});

const form = useForm({
    client_id: props.client_id ? Number(props.client_id) : '',
    start_date: props.consolidation_data ? props.consolidation_data.min_start_date : getTodayDatetimeString(),
    principal_initial: '',
    modality: 'monthly',
    monthly_rate: 5,
    days_in_month_convention: 30,
    interest_mode: 'simple',

    // Toggle Strategy
    calculation_strategy: 'quota', // 'quota' (Fixed Installment) or 'term' (Fixed Term)

    target_term_periods: '', // If strategy = term
    installment_amount: '', // If strategy = quota

    notes: '',
    historical_payments: [],

    // Consolidation
    consolidation_loan_ids: props.consolidation_data ? props.consolidation_data.ids : [],
    consolidation_basis: 'balance', // 'balance' (Total Balance) or 'principal' (Principal Only)

    enable_late_fees: false,
    late_fee_grace_period: defaultLateFeeGracePeriod.value,
    late_fee_daily_amount: defaultLateFeeDailyAmount.value,
    late_fee_cutoff_mode: defaultLateFeeCutoffMode.value,
    payment_accrual_mode: defaultPaymentAccrualMode.value,
    cutoff_anchor_date: props.consolidation_data ? props.consolidation_data.min_start_date : getTodayDatetimeString(),
    cutoff_cycle_mode: defaultCutoffCycleMode.value,
    month_day_count_mode: defaultMonthDayCountMode.value,
    late_fee_trigger_type: 'installments',
    late_fee_trigger_value: defaultLateFeeTriggerValue.value,
    late_fee_day_type: defaultLateFeeDayType.value,

    legal_fee_enabled: true,
    legal_fee_amount: defaultLegalFeeAmount.value,
    legal_fee_financed: false,

    legal_auto_enabled: true,
    legal_days_overdue_threshold: defaultLegalDaysThreshold.value,
    legal_entry_fee_amount: defaultLegalEntryFeeAmount.value,
});

// Amortization Table State
const amortizationTable = ref([]);
const isCalculating = ref(false);
const calculationError = ref(null);
const estimatedInstallment = ref(null);
const isEstimatingInstallment = ref(false);
const expandLateFeeConfig = ref(false);
const expandLegalConfig = ref(false);
const showOverpaymentModal = ref(false);
const overpaymentMessage = ref('');

watch(
    () => props.client_id,
    (newVal) => {
        if (newVal) {
            form.client_id = Number(newVal);
        }
    },
    { immediate: true }
);

// Consolidation Logic
watch(() => form.consolidation_basis, (newBasis) => {
    if (props.consolidation_data) {
        if (newBasis === 'balance') {
            form.principal_initial = props.consolidation_data.total_balance;
        } else {
            form.principal_initial = props.consolidation_data.total_principal;
        }
    }
}, { immediate: true });

// Watchers to trigger calculation preview
watch(
    () => [
        form.calculation_strategy,
        form.principal_initial,
        form.monthly_rate,
        form.modality,
        form.target_term_periods,
        form.installment_amount,
        form.start_date
    ],
    async () => {
        // Debounce or simple logic
        // If strategy is Quota: Need Principal, Rate, Modality, Installment
        if (form.calculation_strategy === 'quota' &&
            form.principal_initial && form.monthly_rate && form.installment_amount) {

            estimatedInstallment.value = null;
            await calculateSchedule();
        }
        // If strategy is Term: Need Principal, Rate, Modality, Term
        else if (form.calculation_strategy === 'term' &&
             form.principal_initial && form.monthly_rate && form.target_term_periods) {

            await calculateInstallmentAndSchedule();
        } else {
             estimatedInstallment.value = null;
             amortizationTable.value = [];
        }
    },
    { deep: true }
);

watch(
    () => form.enable_late_fees,
    (enabled) => {
        if (enabled && (!form.late_fee_daily_amount || Number(form.late_fee_daily_amount) === 0)) {
            form.late_fee_daily_amount = defaultLateFeeDailyAmount.value;
        }

        if (enabled && (form.late_fee_grace_period === null || form.late_fee_grace_period === '')) {
            form.late_fee_grace_period = defaultLateFeeGracePeriod.value;
        }
    }
);


watch(
    () => form.start_date,
    (newDate) => {
        if (!newDate) return;
        const needsCustomAnchor = form.late_fee_cutoff_mode === 'fixed_cutoff' || form.payment_accrual_mode === 'cutoff_only';
        if (!needsCustomAnchor) {
            form.cutoff_anchor_date = newDate;
        }
    }
);

watch(
    () => form.modality,
    (modality) => {
        if (modality === 'daily' || modality === 'weekly') {
            form.cutoff_cycle_mode = 'calendar';
        }
        if (modality !== 'monthly' && modality !== 'biweekly') {
            form.month_day_count_mode = 'exact';
        }
    }
);

const calculateSchedule = async (installmentOverride = null) => {
    isCalculating.value = true;
    calculationError.value = null;
    const installmentAmount = installmentOverride ?? form.installment_amount;
    if (!installmentAmount) {
        amortizationTable.value = [];
        isCalculating.value = false;
        return;
    }

    try {
        const response = await axios.post(route('loans.calculate-amortization'), {
            principal: form.principal_initial,
            monthly_rate: form.monthly_rate,
            modality: form.modality,
            installment_amount: installmentAmount,
            start_date: form.start_date,
            interest_mode: form.interest_mode,
            days_in_month_convention: form.days_in_month_convention
        });

        if (response.data.error) {
            calculationError.value = response.data.error;
            amortizationTable.value = [];
        } else {
            amortizationTable.value = response.data;
        }
    } catch (e) {
        console.error(e);
        calculationError.value = "Error al calcular tabla.";
    } finally {
        isCalculating.value = false;
    }
};

const calculateInstallmentAndSchedule = async () => {
    isEstimatingInstallment.value = true;
    calculationError.value = null;
    try {
        const response = await axios.post(route('loans.calculate-installment'), {
            principal: form.principal_initial,
            monthly_rate: form.monthly_rate,
            modality: form.modality,
            interest_mode: form.interest_mode,
            days_in_month_convention: form.days_in_month_convention,
            target_term_periods: form.target_term_periods
        });

        estimatedInstallment.value = response.data.installment ?? null;
        if (estimatedInstallment.value) {
            await calculateSchedule(estimatedInstallment.value);
        } else {
            amortizationTable.value = [];
        }
    } catch (e) {
        console.error(e);
        calculationError.value = "Error al calcular cuota.";
        estimatedInstallment.value = null;
        amortizationTable.value = [];
    } finally {
        isEstimatingInstallment.value = false;
    }
};

const estimatedInstallmentFromTerm = computed(() => {
    if (form.calculation_strategy !== 'term') return '0.00';
    return estimatedInstallment.value ? Number(estimatedInstallment.value).toFixed(2) : '0.00';
});

const periodDaysByModality = {
    daily: 1,
    weekly: 7,
    biweekly: 15,
    monthly: () => Number(form.days_in_month_convention || 30),
};

const minimumInterestInstallment = computed(() => {
    const principal = Number(form.principal_initial || 0);
    const monthlyRate = Number(form.monthly_rate || 0);
    const daysConvention = Number(form.days_in_month_convention || 30);

    if (principal <= 0 || monthlyRate < 0 || daysConvention <= 0) {
        return 0;
    }

    const modalityDays = periodDaysByModality[form.modality];
    const daysInPeriod = typeof modalityDays === 'function' ? modalityDays() : (modalityDays || 30);
    const dailyRate = (monthlyRate / 100) / daysConvention;
    const periodRate = dailyRate * daysInPeriod;
    const minInterest = principal * periodRate;

    return Number(minInterest.toFixed(2));
});

const assignMinimumInterestInstallment = () => {
    const value = minimumInterestInstallment.value;
    if (!value || value <= 0) return;

    form.installment_amount = value;
};


// Helper to get local date string YYYY-MM-DD
const getTodayString = () => {
    const d = new Date();
    return d.getFullYear() + '-' +
        String(d.getMonth() + 1).padStart(2, '0') + '-' +
        String(d.getDate()).padStart(2, '0');
};

// Historical Payments Logic
const showHistoricalPayments = computed(() => {
    if (!form.start_date) return false;
    // Simple string comparison YYYY-MM-DD
    // If consolidating, we might restrict historical payments or treat them normally?
    // User didn't specify, but consolidation is usually "starting now" based on old loans.
    // If consolidation date is retroactive, we might allow payments.
    return form.start_date < getTodayString();
});

const newPayment = ref({
    date: '',
    amount: '',
    method: 'cash',
    reference: '',
    notes: ''
});

const addHistoricalPayment = () => {
    if (!newPayment.value.date || !newPayment.value.amount) return;

    const today = getTodayString();

    if (newPayment.value.date < form.start_date) {
        alert('La fecha del pago no puede ser anterior a la fecha de inicio del préstamo.');
        return;
    }
    if (newPayment.value.date > today) {
        alert('La fecha del pago no puede ser futura.');
        return;
    }

    form.historical_payments.push({ ...newPayment.value });

    // Sort by date
    form.historical_payments.sort((a, b) => new Date(a.date) - new Date(b.date));

    // Reset temporary form
    newPayment.value = {
        date: '',
        amount: '',
        method: 'cash',
        reference: '',
        notes: ''
    };
};

const removePayment = (index) => {
    form.historical_payments.splice(index, 1);
};

const submit = () => {
    // Clear non-relevant fields based on strategy
    if (form.calculation_strategy === 'quota') {
        form.target_term_periods = null;
    } else {
        form.installment_amount = null;
    }

    if (!form.enable_late_fees) {
        form.late_fee_daily_amount = null;
        form.late_fee_grace_period = defaultLateFeeGracePeriod.value;
    }

    if (!form.legal_fee_enabled) {
        form.legal_fee_amount = 0;
        form.legal_fee_financed = false;
    }

    form.transform((data) => {
        if (canConfigureLegal.value) return data;
        const result = { ...data };
        for (const key of ['legal_fee_enabled', 'legal_fee_amount', 'legal_fee_financed', 'legal_auto_enabled',
            'legal_days_overdue_threshold', 'legal_entry_fee_amount']) delete result[key];
        return result;
    }).post(route('loans.store'), {
        preserveScroll: true,
        onError: (errors) => {
            if (errors.overpayment) {
                overpaymentMessage.value = errors.overpayment;
                showOverpaymentModal.value = true;
            }
        },
    });
};

const showClientModal = ref(false);

const onClientCreated = (newClient) => {
    router.reload({
        only: ['clients'],
        onSuccess: () => {
            form.client_id = newClient.id;
        }
    });
};

const goBack = () => {
    window.history.back();
};

const formatCurrency = (value) => {
    return `$${Number(value || 0).toLocaleString('es-DO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
};

const formatDate = (dateString) => {
    if (!dateString) return '-';
    // Ensure we handle plain date strings YYYY-MM-DD correctly without TZ issues
    const parts = dateString.split('T')[0].split('-');
    if (parts.length === 3) {
        const date = new Date(parts[0], parts[1] - 1, parts[2]);
        return date.toLocaleDateString('es-DO', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric'
        });
    }
    return dateString;
};
import { useCommercialAccess } from '@/Composables/useCommercialAccess';
const canWrite = useCommercialAccess();
</script>

<template>
    <Head title="Nuevo Préstamo" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-4">
                <Button variant="ghost" @click="goBack" class="p-2 h-10 w-10 rounded-full hover:bg-surface-100 text-surface-500">
                    <i class="fa-solid fa-arrow-left"></i>
                </Button>
                <h2 class="font-bold text-2xl text-surface-800 leading-tight">
                    {{ consolidation_data ? 'Unificar Préstamos' : 'Crear Nuevo Préstamo' }}
                </h2>
            </div>
        </template>

        <div class="py-6 space-y-6">
            <!-- Error Banner -->
            <div v-if="Object.keys($page.props.errors).length > 0" class="max-w-4xl mx-auto bg-danger-50 border border-danger-200 rounded-xl p-4 mb-4">
                <div class="flex items-start gap-3">
                    <i class="fa-solid fa-circle-exclamation text-danger-600 mt-1"></i>
                    <div>
                        <h4 class="font-bold text-danger-800">Error en el formulario</h4>
                        <ul class="text-sm text-danger-600 list-disc list-inside mt-1">
                            <li v-for="(error, key) in $page.props.errors" :key="key">{{ error }}</li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Consolidation Alert -->
            <div v-if="consolidation_data" class="max-w-4xl mx-auto bg-purple-50 border border-purple-200 rounded-xl p-6 mb-4 animate-in fade-in slide-in-from-top-4">
                <div class="flex items-start gap-4">
                    <div class="w-10 h-10 bg-purple-100 rounded-full flex items-center justify-center text-purple-600 flex-shrink-0">
                        <i class="fa-solid fa-link text-xl"></i>
                    </div>
                    <div>
                        <h3 class="text-lg font-bold text-purple-900">Modo de Unificación de Deuda</h3>
                        <p class="text-purple-700 text-sm mt-1 mb-3">
                            Está creando un nuevo préstamo para unificar <strong>{{ consolidation_data.loans.length }}</strong> préstamos activos.
                            Los préstamos originales serán cancelados automáticamente.
                        </p>
                        <div class="flex gap-4 flex-wrap">
                            <span v-for="l in consolidation_data.loans" :key="l.id" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800">
                                {{ l.code }} ({{ formatCurrency(l.balance_total) }})
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Main Card -->
            <div class="max-w-4xl mx-auto">
                <Card class="rounded-2xl shadow-sm border border-surface-100 overflow-hidden">
                    <div class="p-6 border-b border-surface-100 bg-surface-50/50">
                        <h3 class="font-bold text-lg text-surface-800">Configuración del Préstamo</h3>
                        <p class="text-sm text-surface-500">Complete los detalles para registrar la operación.</p>
                    </div>
                    <CardContent class="p-8">
                        <form @submit.prevent="submit" class="space-y-8">

                            <!-- Client -->
                            <div class="grid grid-cols-1 gap-6">
                                <div class="space-y-2">
                                    <Label for="client_id">Cliente <span class="text-danger-500">*</span></Label>
                                    <div class="flex gap-2">
                                        <div class="relative flex-1">
                                            <select id="client_id" v-model="form.client_id" required :disabled="!!consolidation_data" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500 appearance-none disabled:bg-surface-100">
                                                <option value="" disabled>Seleccionar Cliente</option>
                                                <option v-for="client in clients" :key="client.id" :value="client.id">
                                                    {{ client.first_name }} {{ client.last_name }} ({{ client.national_id }})
                                                </option>
                                            </select>
                                            <i v-if="!consolidation_data" class="fa-solid fa-chevron-down absolute right-4 top-4 text-surface-400 pointer-events-none text-xs"></i>
                                        </div>
                                        <Button v-if="!consolidation_data" type="button" @click="showClientModal = true" class="h-12 px-4 rounded-xl flex-shrink-0 bg-primary-50 text-primary-600 border border-primary-100 hover:bg-primary-100 transition-colors shadow-sm font-medium">
                                            <i class="fa-solid fa-user-plus mr-2"></i> Nuevo
                                        </Button>
                                    </div>
                                    <span v-if="form.errors.client_id" class="text-sm text-danger-500">{{ form.errors.client_id }}</span>
                                </div>
                            </div>

                            <div class="h-px bg-surface-100"></div>

                            <!-- Consolidation Basis Selection -->
                            <div v-if="consolidation_data" class="bg-surface-50 p-4 rounded-xl border border-surface-200">
                                <Label class="mb-3 block text-surface-800 font-semibold">Base del Nuevo Capital</Label>
                                <RadioGroup v-model="form.consolidation_basis" class="flex flex-col space-y-3">
                                    <div class="flex items-center space-x-3 bg-white p-3 rounded-lg border border-surface-200 hover:border-primary-300 transition-colors cursor-pointer" @click="form.consolidation_basis = 'balance'">
                                        <RadioGroupItem id="opt-balance" value="balance" />
                                        <Label for="opt-balance" class="flex-1 cursor-pointer">
                                            <div class="font-bold text-surface-700">Balance Total ({{ formatCurrency(consolidation_data.total_balance) }})</div>
                                            <div class="text-xs text-surface-500">Incluye capital pendiente, intereses acumulados y mora.</div>
                                        </Label>
                                    </div>
                                    <div class="flex items-center space-x-3 bg-white p-3 rounded-lg border border-surface-200 hover:border-primary-300 transition-colors cursor-pointer" @click="form.consolidation_basis = 'principal'">
                                        <RadioGroupItem id="opt-principal" value="principal" />
                                        <Label for="opt-principal" class="flex-1 cursor-pointer">
                                            <div class="font-bold text-surface-700">Solo Capital ({{ formatCurrency(consolidation_data.total_principal) }})</div>
                                            <div class="text-xs text-surface-500">Se condonan los intereses acumulados de los préstamos anteriores.</div>
                                        </Label>
                                    </div>
                                </RadioGroup>
                            </div>

                            <!-- Amounts & Dates -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div class="space-y-2">
                                    <Label for="start_date">Fecha Inicio <span class="text-danger-500">*</span></Label>
                                    <Input id="start_date" type="date" :min="consolidation_data?.min_start_date" :max="getTodayDatetimeString()" v-model="form.start_date" required />
                                    <p v-if="consolidation_data" class="text-xs text-surface-500">Debe ser posterior a {{ formatDate(consolidation_data.min_start_date) }}</p>
                                </div>
                                <div class="space-y-2">
                                    <Label for="principal_initial">Monto Principal <span class="text-danger-500">*</span></Label>
                                    <div class="relative">
                                        <span class="absolute left-4 top-3.5 text-surface-400 font-bold">$</span>
                                        <Input id="principal_initial" type="number" step="0.01" v-model="form.principal_initial" required :readonly="!!consolidation_data" :class="{'bg-surface-100': !!consolidation_data}" class="pl-8 font-bold text-lg text-surface-800" placeholder="0.00" />
                                    </div>
                                </div>
                            </div>

                            <div v-if="canConfigureLegal" class="bg-success-50/60 p-4 rounded-xl border border-success-100 space-y-4">
                                <button type="button" class="w-full flex items-center justify-between" @click="expandLegalConfig = !expandLegalConfig">
                                    <div class="text-left">
                                        <Label class="text-success-800 font-semibold">Sección de Gastos Legales</Label>
                                        <p class="text-xs text-success-600">Costo del documento legal y reglas de legal.</p>
                                    </div>
                                    <i class="fa-solid" :class="expandLegalConfig ? 'fa-chevron-up' : 'fa-chevron-down'"></i>
                                </button>

                                <div v-if="expandLegalConfig" class="space-y-4">
                                    <div class="flex items-center justify-between">
                                        <div>
                                            <Label class="text-success-800 font-semibold">Gastos Legales</Label>
                                            <p class="text-xs text-success-600">Costo del documento legal requerido para el desembolso.</p>
                                        </div>
                                        <label class="inline-flex items-center gap-2 text-sm font-medium text-surface-700 cursor-pointer">
                                            <input type="checkbox" v-model="form.legal_fee_enabled" class="rounded border-surface-300 text-success-600 focus:ring-success-500" />
                                            Aplicar gastos legales
                                        </label>
                                    </div>

                                    <div v-if="form.legal_fee_enabled" class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                        <div class="space-y-2">
                                            <Label for="legal_fee_amount">Monto de Gastos Legales (RD$)</Label>
                                            <Input id="legal_fee_amount" type="number" step="0.01" min="0" v-model="form.legal_fee_amount" />
                                        </div>
                                        <div class="space-y-2">
                                            <Label class="block">Agregar a la deuda</Label>
                                            <label class="inline-flex items-center gap-2 text-sm font-medium text-surface-700 cursor-pointer">
                                                <input type="checkbox" v-model="form.legal_fee_financed" class="rounded border-surface-300 text-success-600 focus:ring-success-500" />
                                                Incluir en el balance del préstamo
                                            </label>
                                            <p class="text-xs text-surface-500">Si está activo, el monto se sumará al balance inicial.</p>
                                        </div>
                                    </div>

                                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                                        <div class="space-y-2">
                                            <Label class="block">Auto pasar a Legal</Label>
                                            <label class="inline-flex items-center gap-2 text-sm font-medium text-surface-700 cursor-pointer">
                                                <input type="checkbox" v-model="form.legal_auto_enabled" class="rounded border-surface-300 text-success-600 focus:ring-success-500" />
                                                Habilitar
                                            </label>
                                        </div>
                                        <div class="space-y-2">
                                            <Label for="legal_days_overdue_threshold">Días de mora para Legal</Label>
                                            <Input id="legal_days_overdue_threshold" type="number" min="0" v-model="form.legal_days_overdue_threshold" />
                                        </div>
                                        <div class="space-y-2">
                                            <Label for="legal_entry_fee_amount">Costo de entrada a Legal (RD$)</Label>
                                            <Input id="legal_entry_fee_amount" type="number" step="0.01" min="0" v-model="form.legal_entry_fee_amount" />
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Rates & Modality -->
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                                <div class="space-y-2">
                                    <Label for="modality">Modalidad</Label>
                                    <div class="relative">
                                        <select id="modality" v-model="form.modality" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500 appearance-none">
                                            <option value="daily">Diario</option>
                                            <option value="weekly">Semanal</option>
                                            <option value="biweekly">Quincenal</option>
                                            <option value="monthly">Mensual</option>
                                        </select>
                                        <i class="fa-solid fa-chevron-down absolute right-4 top-4 text-surface-400 pointer-events-none text-xs"></i>
                                    </div>
                                </div>
                                <div class="space-y-2">
                                    <Label for="monthly_rate">Tasa Mensual (%)</Label>
                                    <div class="relative">
                                        <Input id="monthly_rate" type="number" step="0.01" v-model="form.monthly_rate" required class="pr-8" />
                                        <span class="absolute right-4 top-3.5 text-surface-400 font-bold">%</span>
                                    </div>
                                </div>
                                <div class="space-y-2">
                                    <Label for="interest_mode">Tipo Interés</Label>
                                    <div class="relative">
                                        <select id="interest_mode" v-model="form.interest_mode" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500 appearance-none">
                                            <option value="simple">Simple</option>
                                            <option value="compound">Compuesto</option>
                                        </select>
                                        <i class="fa-solid fa-chevron-down absolute right-4 top-4 text-surface-400 pointer-events-none text-xs"></i>
                                    </div>
                                </div>
                            </div>

                            <div class="h-px bg-surface-100"></div>

                            <!-- Late Fees Configuration -->
                            <div class="bg-warning-50/60 p-4 rounded-xl border border-warning-100 space-y-4">
                                <button type="button" class="w-full flex items-center justify-between" @click="expandLateFeeConfig = !expandLateFeeConfig">
                                    <div class="text-left">
                                        <Label class="text-warning-800 font-semibold">Sección Configuración de Mora</Label>
                                        <p class="text-xs text-warning-600">Definir modo de corte, disparadores y tipo de días.</p>
                                    </div>
                                    <i class="fa-solid" :class="expandLateFeeConfig ? 'fa-chevron-up' : 'fa-chevron-down'"></i>
                                </button>

                                <div v-if="expandLateFeeConfig" class="space-y-4">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <Label class="text-warning-800 font-semibold">Configuración de Mora</Label>
                                        <p class="text-xs text-warning-600">Aplica mora solo en días laborables.</p>
                                    </div>
                                    <label class="inline-flex items-center gap-2 text-sm font-medium text-surface-700 cursor-pointer">
                                        <input type="checkbox" v-model="form.enable_late_fees" class="rounded border-surface-300 text-warning-600 focus:ring-warning-500" />
                                        Activar Mora Automática
                                    </label>
                                </div>

                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div class="space-y-2" v-if="form.enable_late_fees">
                                        <Label for="late_fee_grace_period">Días de Gracia (Laborables)</Label>
                                        <Input id="late_fee_grace_period" type="number" min="0" v-model="form.late_fee_grace_period" />
                                    </div>
                                    <div class="space-y-2" v-if="form.enable_late_fees">
                                        <Label for="late_fee_daily_amount">Monto por Día de Atraso (RD$)</Label>
                                        <Input id="late_fee_daily_amount" type="number" step="0.01" min="0" v-model="form.late_fee_daily_amount" />
                                    </div>
                                    <div class="space-y-2 md:col-span-2" v-if="form.enable_late_fees">
                                        <Label for="late_fee_cutoff_mode">Modo de corte para mora</Label>
                                        <select id="late_fee_cutoff_mode" v-model="form.late_fee_cutoff_mode" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500">
                                            <option value="dynamic_payment">Dinámico por pagos</option>
                                            <option value="fixed_cutoff">Fijo por fecha de corte</option>
                                        </select>
                                    </div>
                                    <div class="space-y-2 md:col-span-2">
                                        <Label for="payment_accrual_mode">Devengo al registrar pago</Label>
                                        <select id="payment_accrual_mode" v-model="form.payment_accrual_mode" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500">
                                            <option value="realtime">En tiempo real</option>
                                            <option value="cutoff_only">Solo en cortes</option>
                                        </select>
                                    </div>
                                    <div class="space-y-2 md:col-span-2" v-if="form.modality === 'biweekly' || form.modality === 'monthly'">
                                        <Label for="cutoff_cycle_mode">Tipo de cortes</Label>
                                        <select id="cutoff_cycle_mode" v-model="form.cutoff_cycle_mode" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500">
                                            <option value="calendar">Calendario desde fecha de corte</option>
                                            <option value="fixed_dates">Fechas fijas</option>
                                        </select>
                                    </div>
                                    <div class="space-y-2 md:col-span-2" v-if="(form.modality === 'monthly' || form.modality === 'biweekly')">
                                        <Label for="month_day_count_mode">Cálculo de meses</Label>
                                        <select id="month_day_count_mode" v-model="form.month_day_count_mode" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500">
                                            <option value="exact">Días exactos del mes</option>
                                            <option value="thirty">30 días comerciales</option>
                                        </select>
                                    </div>
                                    <div class="space-y-2 md:col-span-2" v-if="form.enable_late_fees">
                                        <Label>Mora inicia por</Label>
                                        <div class="h-12 flex items-center px-4 rounded-xl border border-surface-200 bg-surface-50 text-sm text-surface-700">Cantidad de cuotas vencidas</div>
                                    </div>
                                    <div class="space-y-2" v-if="form.enable_late_fees">
                                        <Label for="late_fee_trigger_value">Cuotas para disparar mora</Label>
                                        <Input id="late_fee_trigger_value" type="number" min="0" v-model="form.late_fee_trigger_value" />
                                    </div>
                                    <div class="space-y-2" v-if="form.enable_late_fees">
                                        <Label for="late_fee_day_type">Tipo de días mora</Label>
                                        <select id="late_fee_day_type" v-model="form.late_fee_day_type" class="flex h-12 w-full rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm focus:border-primary-500 focus:ring-primary-500">
                                            <option value="business">Laborables</option>
                                            <option value="calendar">Calendario</option>
                                        </select>
                                    </div>
                                    <div class="space-y-2 md:col-span-2" v-if="form.payment_accrual_mode === 'cutoff_only' || (form.enable_late_fees && form.late_fee_cutoff_mode === 'fixed_cutoff')">
                                        <Label for="cutoff_anchor_date">Fecha de corte base</Label>
                                        <Input id="cutoff_anchor_date" type="date" v-model="form.cutoff_anchor_date" />
                                    </div>
                                </div>
                                </div>
                            </div>

                            <div class="h-px bg-surface-100"></div>

                            <!-- Calculation Strategy Toggle -->
                            <div class="bg-primary-50/50 p-4 rounded-xl border border-primary-100">
                                <Label class="mb-3 block text-primary-800 font-semibold">Método de Cálculo</Label>
                                <div class="flex gap-4">
                                    <label class="flex items-center gap-2 cursor-pointer">
                                        <input type="radio" v-model="form.calculation_strategy" value="quota" class="w-4 h-4 text-primary-600 focus:ring-primary-500" />
                                        <span class="text-sm font-medium text-surface-700">Fijar Monto Cuota (Calcular Plazo)</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer">
                                        <input type="radio" v-model="form.calculation_strategy" value="term" class="w-4 h-4 text-primary-600 focus:ring-primary-500" />
                                        <span class="text-sm font-medium text-surface-700">Fijar Cantidad Cuotas (Calcular Monto)</span>
                                    </label>
                                </div>
                            </div>

                            <!-- Dynamic Inputs based on Strategy -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <!-- Option A: Input Quota -->
                                <div v-if="form.calculation_strategy === 'quota'" class="space-y-2">
                                    <Label for="installment_amount">Monto Cuota Fija <span class="text-danger-500">*</span></Label>
                                    <div class="relative">
                                        <span class="absolute left-4 top-3.5 text-surface-400 font-bold">$</span>
                                        <Input id="installment_amount" type="number" step="0.01" v-model="form.installment_amount" placeholder="Ej: 5000.00" class="pl-8 text-lg font-bold text-primary-700" />
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <Button type="button" variant="outline" class="h-8 px-3 text-xs" @click="assignMinimumInterestInstallment" :disabled="minimumInterestInstallment <= 0">
                                            Usar interés mínimo ({{ formatCurrency(minimumInterestInstallment) }})
                                        </Button>
                                        <p class="text-xs text-surface-500">Ingrese cuánto pagará el cliente y calcularemos el tiempo.</p>
                                    </div>
                                </div>

                                <!-- Option B: Input Term -->
                                <div v-if="form.calculation_strategy === 'term'" class="space-y-2">
                                    <Label for="target_term_periods">Cantidad de Cuotas <span class="text-danger-500">*</span></Label>
                                    <Input id="target_term_periods" type="number" v-model="form.target_term_periods" placeholder="Ej: 12" />
                                </div>

                                <!-- Result Display -->
                                <div class="space-y-2">
                                    <Label>Resultado Estimado</Label>
                                    <div class="h-12 flex items-center px-4 bg-success-50 border border-success-100 rounded-xl text-success-700 font-bold text-lg">
                                        <span v-if="form.calculation_strategy === 'term'">
                                            <span v-if="isEstimatingInstallment">Calculando cuota...</span>
                                            <span v-else>Cuota: {{ formatCurrency(estimatedInstallmentFromTerm) }}</span>
                                        </span>
                                        <span v-else-if="amortizationTable.length > 0">
                                            Plazo: {{ amortizationTable.length }} Cuotas
                                        </span>
                                        <span v-else-if="calculationError" class="text-danger-500 text-sm">
                                            {{ calculationError }}
                                        </span>
                                        <span v-else class="text-gray-400 text-sm font-normal">
                                            Esperando datos...
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Amortization Table Preview -->
                            <div v-if="amortizationTable.length > 0" class="border rounded-xl overflow-hidden mt-4">
                                <div class="bg-surface-50 p-3 border-b text-xs font-bold text-surface-500 uppercase">Tabla de Amortización Proyectada</div>
                                <div class="max-h-60 overflow-y-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead class="h-8 text-xs">#</TableHead>
                                                <TableHead class="h-8 text-xs">Fecha</TableHead>
                                                <TableHead class="h-8 text-xs text-right">Cuota</TableHead>
                                                <TableHead class="h-8 text-xs text-right">Interés</TableHead>
                                                <TableHead class="h-8 text-xs text-right">Capital</TableHead>
                                                <TableHead class="h-8 text-xs text-right">Balance</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            <TableRow v-for="row in amortizationTable" :key="row.period" class="hover:bg-surface-50">
                                                <TableCell class="py-1 text-xs">{{ row.period }}</TableCell>
                                                <TableCell class="py-1 text-xs">{{ row.date }}</TableCell>
                                                <TableCell class="py-1 text-xs text-right">{{ formatCurrency(row.installment) }}</TableCell>
                                                <TableCell class="py-1 text-xs text-right text-surface-500">{{ formatCurrency(row.interest) }}</TableCell>
                                                <TableCell class="py-1 text-xs text-right text-success-600 font-medium">{{ formatCurrency(row.principal) }}</TableCell>
                                                <TableCell class="py-1 text-xs text-right font-bold">{{ formatCurrency(row.balance) }}</TableCell>
                                            </TableRow>
                                        </TableBody>
                                    </Table>
                                </div>
                            </div>

                            <div class="space-y-2">
                                <Label for="notes">Notas</Label>
                                <Input id="notes" v-model="form.notes" placeholder="Detalles adicionales del préstamo..." />
                            </div>

                            <!-- Historical Payments Section -->
                            <div v-if="showHistoricalPayments" class="border border-surface-200 rounded-2xl bg-surface-50 overflow-hidden">
                                <div class="p-4 border-b border-surface-200 bg-surface-100/50">
                                    <h3 class="font-bold text-surface-800 flex items-center">
                                        <i class="fa-solid fa-clock-rotate-left mr-2 text-surface-500"></i> Pagos Históricos (Retroactivos)
                                    </h3>
                                    <p class="text-sm text-surface-500 mt-1">
                                        La fecha de inicio es anterior a hoy. Registre pagos ocurridos antes de hoy.
                                    </p>
                                </div>

                                <div class="p-4 space-y-4">
                                    <!-- Add Payment Form -->
                                    <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                                        <div class="md:col-span-3">
                                            <Label class="text-xs mb-1 block">Fecha</Label>
                                            <Input type="date" v-model="newPayment.date" :min="form.start_date" :max="getTodayString()" class="bg-white h-10 py-2" />
                                        </div>
                                        <div class="md:col-span-3">
                                            <Label class="text-xs mb-1 block">Monto</Label>
                                            <Input type="number" step="0.01" v-model="newPayment.amount" placeholder="0.00" class="bg-white h-10 py-2" />
                                        </div>
                                        <div class="md:col-span-2">
                                            <Label class="text-xs mb-1 block">Método</Label>
                                            <select v-model="newPayment.method" class="flex h-10 w-full rounded-xl border border-surface-200 bg-white px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500">
                                                <option value="cash">Efectivo</option>
                                                <option value="transfer">Transferencia</option>
                                            </select>
                                        </div>
                                        <div class="md:col-span-2">
                                             <Label class="text-xs mb-1 block">Ref/Nota</Label>
                                             <Input type="text" v-model="newPayment.reference" placeholder="Ref" class="bg-white h-10 py-2" />
                                        </div>
                                        <div class="md:col-span-2">
                                            <Button type="button" @click="addHistoricalPayment" variant="secondary" class="w-full h-10 bg-surface-200 hover:bg-surface-300 text-surface-800">
                                                <i class="fa-solid fa-plus mr-1"></i> Agregar
                                            </Button>
                                        </div>
                                    </div>

                                    <!-- List -->
                                    <div v-if="form.historical_payments.length > 0" class="bg-white rounded-xl border border-surface-200 overflow-hidden">
                                        <Table>
                                            <TableHeader class="bg-surface-50">
                                                <TableRow>
                                                    <TableHead class="py-2 h-8 text-xs">Fecha</TableHead>
                                                    <TableHead class="py-2 h-8 text-xs">Monto</TableHead>
                                                    <TableHead class="py-2 h-8 text-xs">Método</TableHead>
                                                    <TableHead class="py-2 h-8 w-10"></TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                <TableRow v-for="(payment, index) in form.historical_payments" :key="index" class="hover:bg-surface-50">
                                                    <TableCell class="py-2 h-10">{{ payment.date }}</TableCell>
                                                    <TableCell class="py-2 h-10 font-bold text-surface-700">{{ payment.amount }}</TableCell>
                                                    <TableCell class="py-2 h-10 capitalize">{{ payment.method }}</TableCell>
                                                    <TableCell class="py-2 h-10 text-right">
                                                        <button type="button" @click="removePayment(index)" class="text-danger-400 hover:text-danger-600">
                                                            <i class="fa-solid fa-trash-can"></i>
                                                        </button>
                                                    </TableCell>
                                                </TableRow>
                                            </TableBody>
                                        </Table>
                                    </div>
                                </div>
                            </div>

                            <div class="flex justify-end pt-6">
                                <Button type="submit" :disabled="form.processing || !canWrite" class="bg-primary-600 hover:bg-primary-700 text-white shadow-lg shadow-primary-200 rounded-xl px-8 h-12 text-base font-medium transition-all hover:scale-105">
                                    <i class="fa-solid fa-check mr-2"></i>
                                    {{ consolidation_data ? 'Confirmar Unificación' : 'Crear Préstamo' }}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </div>

        <WarningModal
            :open="showOverpaymentModal"
            @update:open="showOverpaymentModal = $event"
            title="Pago retroactivo no permitido"
            :message="overpaymentMessage"
        />

        <ClientModalForm v-if="showClientModal" @close="showClientModal = false" @success="onClientCreated" />
    </AuthenticatedLayout>
</template>
