<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Loan;
use App\Models\Setting;
use App\Models\SmsNotification;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SmsDispatchService
{
    public function __construct(private readonly LabsMobileSmsService $provider) {}

    public function send(
        Client $client,
        string $message,
        ?Loan $loan = null,
        string $source = 'manual',
        ?User $sentBy = null,
    ): SmsNotification {
        $access = app(\App\Commercial\CommercialAccess::class);
        $tenant = (int) $client->tenant_id;
        if (!$access->legacy() && app(\App\Tenancy\TenantContext::class)->id() !== $tenant) {
            throw new \App\Commercial\CommercialWriteDenied('tenant_required');
        }
        $this->authorizeSender($tenant, $source, $sentBy);
        if (!$access->legacy() && DB::transactionLevel() !== 0) {
            throw new \App\Commercial\CommercialWriteDenied('transaction_required');
        }
        $access->assertMessaging($tenant);
        $profile = $this->provider->messageProfile($message);
        $isTest = (bool) config('services.labsmobile.test_mode', true);
        $creditRate = $isTest ? 0.0 : $this->dominicanCreditRate();
        $costPerCreditDop = SmsTariff::costPerCredit();
        $creditsUsed = $isTest ? 0.0 : round($profile['segments'] * $creditRate, 4);
        $estimatedCost = round($creditsUsed * $costPerCreditDop, 4);
        $ackRequested = $this->provider->deliveryAckUrl() !== null;

        $notification = $access->run($tenant, fn () => DB::transaction(function () use ($client, $loan, $message, $source, $sentBy, $profile, $creditsUsed, $estimatedCost, $ackRequested) {
            Client::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();
            if ($source === 'overdue' && SmsNotification::where('client_id', $client->id)
                ->where('provider', 'labsmobile')->where('source', 'overdue')
                ->whereDate('notification_date', today())->exists()) {
                throw new DuplicateOverdueSms('An overdue notification already exists for today.');
            }

            $resolvedSequence = ((int) SmsNotification::where('client_id', $client->id)
                ->where('provider', 'labsmobile')
                ->whereDate('notification_date', now()->toDateString())
                ->lockForUpdate()
                ->max('message_sequence')) + 1;

            return SmsNotification::create([
                'client_id' => $client->id,
                'loan_id' => $loan?->id,
                'sent_by_user_id' => $sentBy?->id,
                'phone' => $client->phone,
                'message' => $message,
                'provider' => 'labsmobile',
                'source' => $source,
                'status' => 'pending',
                'notification_date' => now()->toDateString(),
                'message_sequence' => $resolvedSequence,
                'segment_count' => $profile['segments'],
                'credits_used' => $creditsUsed,
                'estimated_cost' => $estimatedCost,
                'cost_currency' => 'DOP',
                'ack_requested' => $ackRequested,
            ]);
        }));

        try {
            $this->authorizeSender($tenant, $source, $sentBy);
            $access->assertMessaging($tenant);
        } catch (\App\Commercial\CommercialWriteDenied $denied) {
            $notification->update(['status' => 'cancelled', 'error_message' => 'Cobertura no vigente al enviar.']);
            throw $denied;
        }
        try {
            $result = $this->provider->send($client->phone, $message, [
                'label' => 'app-presto:'.$source,
            ]);

            $notification->update([
                'provider_subid' => $result['subid'] ?? null,
                'api_code' => (string) ($result['code'] ?? '0'),
                'status' => $isTest ? 'simulated' : 'accepted',
                'provider_response' => $result,
                'sent_at' => now(),
            ]);

            if (! $isTest) {
                $this->refreshBalanceCacheQuietly();
            }
        } catch (Throwable $e) {
            $uncertain = $e instanceof SmsDeliveryUncertain || $e instanceof \Illuminate\Database\UniqueConstraintViolationException;
            // A failed save may leave the provider reference dirty in memory.
            $notification->refresh();
            $notification->update([
                'status' => $uncertain ? 'unknown' : 'failed',
                'error_message' => $uncertain
                    ? 'Entrega sin confirmar. Revisa el proveedor antes de reenviar.'
                    : 'No se pudo confirmar el envío con el proveedor.',
            ]);

            throw $e;
        }

        return $notification->refresh();
    }

    private function authorizeSender(int $tenant, string $source, ?User $sender): void
    {
        if (app(\App\Commercial\CommercialAccess::class)->legacy()) return;
        if ($source === 'overdue' && $sender === null) return;
        $membership = $sender ? \App\Models\TenantMembership::where('tenant_id', $tenant)
            ->where('user_id', $sender->id)->where('status', 'active')->first() : null;
        if ($source !== 'manual' || !$membership || !\App\Tenancy\TenantCapabilities::allows($membership->role, 'sms.send')) {
            throw new \App\Commercial\CommercialWriteDenied('membership_revoked');
        }
    }

    public function dominicanCreditRate(bool $forceRefresh = false): float
    {
        if ($forceRefresh) {
            Cache::forget(app(\App\Tenancy\TenantContext::class)->cacheKey('labsmobile.price.DO'));
        }

        try {
            return (float) Cache::remember(
                app(\App\Tenancy\TenantContext::class)->cacheKey('labsmobile.price.DO'),
                now()->addHours(6),
                fn () => $this->provider->countryPrice('DO')
            );
        } catch (Throwable) {
            return (float) (Cache::get(app(\App\Tenancy\TenantContext::class)->cacheKey('labsmobile.price.DO')) ?? 0);
        }
    }

    public function refreshBalanceCacheQuietly(): ?float
    {
        // Provider balance belongs to the platform account, not an individual tenant.
        if (config('tenancy.enabled')) return null;

        try {
            $balance = $this->provider->balance();
            Cache::put(app(\App\Tenancy\TenantContext::class)->cacheKey('labsmobile.balance'), [
                'credits' => $balance,
                'checked_at' => now()->toIso8601String(),
            ], now()->addMinutes(10));

            return $balance;
        } catch (Throwable) {
            return null;
        }
    }
}
