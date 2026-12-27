<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Models\LoanLedgerEntry;
use App\Models\Payment;
use App\Models\Setting;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function store(Request $request, Loan $loan, PaymentService $paymentService)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'method' => 'required|string',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
            'paid_at' => 'nullable|date|before_or_equal:today' // Allow retroactive
        ]);

        if ($loan->consolidated_into_loan_id !== null
            || in_array($loan->status, ['written_off', 'cancelled', 'closed_refinanced'], true)
            || !in_array($loan->status, ['active', 'defaulted', 'under_adjustment'], true)
        ) {
            abort(403, 'No se puede registrar pagos en préstamos cerrados, cancelados o consolidados.');
        }

        $paidAt = $request->input('paid_at')
            ? Carbon::parse($validated['paid_at'])->startOfDay()
            : now()->startOfDay();

        return DB::transaction(function () use ($loan, $paymentService, $validated, $paidAt) {

            $paymentService->registerPayment(
                $loan,
                $paidAt,
                $validated['amount'],
                $validated['method'],
                $validated['reference'] ?? null,
                $validated['notes'] ?? null
            );

            return redirect()->back();
        });
    }

    public function destroy(Loan $loan, Payment $payment, PaymentService $paymentService)
    {
        if ($this->isPaymentDeletionDisabled()) {
            abort(403, 'La eliminación de pagos está deshabilitada por configuración del sistema.');
        }
        if ((int)$payment->loan_id !== (int)$loan->id) {
            abort(403, 'El pago no pertenece a este préstamo.');
        }

        if ($loan->consolidated_into_loan_id !== null
            || in_array($loan->status, ['written_off', 'cancelled', 'closed_refinanced'], true)
            || !in_array($loan->status, ['active', 'defaulted', 'under_adjustment'], true)
        ) {
            abort(403, 'No se puede eliminar pagos de préstamos cerrados, cancelados o consolidados.');
        }

        try {
            DB::transaction(function () use ($payment, $paymentService) {
                $paymentService->deletePayment($payment);
            });
        } catch (\App\Commercial\CommercialWriteDenied $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Payment reversal failed.', [
                'tenant_id' => app(\App\Tenancy\TenantContext::class)->id(),
                'payment_id' => $payment->id, 'exception_type' => $e::class,
            ]);
            throw ValidationException::withMessages([
                'payment' => 'No se pudo revertir el pago. Consulta al administrador.',
            ]);
        }

        return redirect()->back();
    }

    private function isPaymentDeletionDisabled(): bool
    {
        $value = Setting::where('key', 'disable_payment_deletion')->value('value');

        if ($value === null) {
            return false;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }
}
