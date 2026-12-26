<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Models\Client;
use App\Models\Payment;
use App\Models\LoanLedgerEntry;
use App\Services\ArrearsCalculator;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $defaultEndDate = Carbon::today();
        $defaultStartDate = $defaultEndDate->copy()->subMonthNoOverflow();

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
        ]);

        $startDate = !empty($validated['start_date'])
            ? Carbon::createFromFormat('Y-m-d', $validated['start_date'])->startOfDay()
            : $defaultStartDate->copy()->startOfDay();

        $endDate = !empty($validated['end_date'])
            ? Carbon::createFromFormat('Y-m-d', $validated['end_date'])->endOfDay()
            : $defaultEndDate->copy()->endOfDay();

        if ($startDate->gt($endDate)) {
            [$startDate, $endDate] = [$endDate->copy()->startOfDay(), $startDate->copy()->endOfDay()];
        }

        $loanCheckpoint = Loan::max('updated_at');
        $paymentCheckpoint = Payment::max('updated_at');
        $ledgerCheckpoint = LoanLedgerEntry::max('updated_at');

        $cacheKey = sprintf(
            'dashboard_stats_v2:%s:%s:%s:%s',
            $startDate->format('Y-m-d') . '_' . $endDate->format('Y-m-d'),
            $loanCheckpoint ? Carbon::parse($loanCheckpoint)->timestamp : 'none',
            $paymentCheckpoint ? Carbon::parse($paymentCheckpoint)->timestamp : 'none',
            $ledgerCheckpoint ? Carbon::parse($ledgerCheckpoint)->timestamp : 'none'
        );

        $stats = Cache::remember(app(\App\Tenancy\TenantContext::class)->cacheKey($cacheKey), 600, function () use ($startDate, $endDate) {
            // General Stats
            $activeLoansQuery = Loan::where('status', 'active')
                ->where('is_archived', false)
                ->whereBetween('start_date', [$startDate, $endDate]);

            $activeLoansCount = (clone $activeLoansQuery)->count();
            $portfolioBalance = (clone $activeLoansQuery)->sum('balance_total');

            // Calculate Overdue Count using strict ArrearsCalculator logic
            // This ensures consistency with the detailed views.
            $calculator = new ArrearsCalculator();
            $activeLoans = (clone $activeLoansQuery)->with('ledgerEntries')->get(); // Eager load for performance

            $overdueCount = 0;
            foreach ($activeLoans as $loan) {
                $arrears = $calculator->calculate($loan, $endDate->copy());
                if ($arrears['amount'] > 0) {
                    $overdueCount++;
                }
            }

            // Monthly Insights
            // Income = Interest Paid portion of payments
            $monthlyInterestIncome = LoanLedgerEntry::where('type', 'payment')
                ->whereBetween('occurred_at', [$startDate, $endDate])
                ->whereHas('loan', fn ($query) => $query->where('is_archived', false)->where('status', '!=', 'under_adjustment'))
                ->sum(DB::raw('ABS(interest_delta)'));

            $monthlyPrincipalRecovered = LoanLedgerEntry::where('type', 'payment')
                ->whereBetween('occurred_at', [$startDate, $endDate])
                ->whereHas('loan', fn ($query) => $query->where('is_archived', false)->where('status', '!=', 'under_adjustment'))
                ->sum(DB::raw('ABS(principal_delta)'));

            $newLoansCount = Loan::where('is_archived', false)->whereBetween('start_date', [$startDate, $endDate])->count();
            $newLoansVolume = Loan::where('is_archived', false)->whereBetween('start_date', [$startDate, $endDate])->sum('principal_initial');

            $monthlyLegalFees = Loan::where('legal_fee_enabled', true)
                ->where('is_archived', false)
                ->whereBetween('start_date', [$startDate, $endDate])
                ->sum('legal_fee_amount');

            $monthlyCashIncome = Payment::query()
                ->whereBetween('paid_at', [$startDate, $endDate])
                ->where('method', 'cash')
                ->whereHas('loan', fn ($query) => $query->where('is_archived', false)->where('status', '!=', 'under_adjustment'))
                ->sum('amount');

            $monthlyBankIncome = Payment::query()
                ->whereBetween('paid_at', [$startDate, $endDate])
                ->whereIn('method', ['transfer', 'card'])
                ->whereHas('loan', fn ($query) => $query->where('is_archived', false)->where('status', '!=', 'under_adjustment'))
                ->sum('amount');

            $activeClientsCount = Client::where('status', 'active')->count();
            $loansInAdjustmentCount = Loan::where('status', 'under_adjustment')->where('is_archived', false)->count();
            $arrearsRate = $activeLoansCount > 0 ? round(($overdueCount / $activeLoansCount) * 100, 1) : 0;

            return [
                'active_loans_count' => $activeLoansCount,
                'portfolio_principal' => (float) $portfolioBalance, // Renamed to match Vue
                'loans_in_arrears_count' => $overdueCount,
                'interest_earnings_month' => (float) $monthlyInterestIncome,
                'principal_recovered_month' => (float) $monthlyPrincipalRecovered,
                'new_loans_month' => $newLoansCount,
                'new_loans_volume' => (float) $newLoansVolume,
                'legal_fees_month' => (float) $monthlyLegalFees,
                'cash_income_month' => (float) $monthlyCashIncome,
                'bank_income_month' => (float) $monthlyBankIncome,
                'active_clients_count' => $activeClientsCount,
                'arrears_rate' => $arrearsRate,
                'loans_in_adjustment_count' => $loansInAdjustmentCount,
            ];
        });

        // Recent Activity (Simple Feed)
        // Use withTrashed() for client to ensure we can display name even if client is soft deleted.
        $recentDisbursements = Loan::with(['client' => function ($query) {
                $query->withTrashed();
            }])
            ->where('is_archived', false)
            ->whereBetween('start_date', [$startDate, $endDate])
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($loan) {
                return [
                    'id' => $loan->id,
                    'type' => 'disbursement',
                    'description' => "Préstamo {$loan->code}",
                    'client_name' => $loan->client ? ($loan->client->first_name . ' ' . $loan->client->last_name) : 'Cliente Desconocido',
                    'amount' => (float) $loan->principal_initial,
                    'date' => $loan->start_date,
                ];
            });

        // We could also fetch recent payments, but merging them might be complex for a simple dash.
        // Let's stick to these metrics for "Resumen General".

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'recent_loans' => $recentDisbursements,
            'filters' => [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'default_start_date' => $defaultStartDate->toDateString(),
                'default_end_date' => $defaultEndDate->toDateString(),
            ],
        ]);
    }
}
