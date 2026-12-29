<?php

namespace App\Http\Controllers;

use App\Commercial\CommercialFailure;
use App\Commercial\WorkspaceCommercialService;
use App\Identity\CaonaIdentityClient;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CommercialController extends Controller
{
    public function __construct(private WorkspaceCommercialService $service, private CaonaIdentityClient $identity) {}

    public function index(Request $request)
    {
        [$tenant, $actor, $token] = $this->context($request);
        $account = $this->service->current($tenant);
        $owner = $this->service->isOwner($tenant, $actor->id);
        abort_unless($owner, 403);
        if (\App\Commercial\CommercialEnvironment::value() === 'live'
            && !\App\Commercial\CommercialEnvironment::actionsAvailable()) {
            $primary = $account && (int) $account->owner_user_id === (int) $actor->id;
            if ($primary) $this->service->refreshOperationalProjection($tenant);
            $mode = $primary ? app(\App\Commercial\CommercialAccess::class)->decision($tenant->id, false) : 'sync_pending';
            $account = $primary ? $this->service->current($tenant) : null;
            $fresh = $account && app(\App\Commercial\CommercialPolicy::class)->fresh($account);
            return Inertia::render('Commercial/LiveStatus', [
                'mode' => $mode, 'state' => $fresh ? $account->state : null,
                'coveredUntil' => $fresh ? $account->covered_until?->toIso8601String() : null,
                'cutoff' => $account?->accrual_suspended_at?->toIso8601String(),
            ]);
        }
        $transfer = $account ? $this->service->pending($account) : null;
        $canReconcile = $transfer && in_array((int) $actor->id, [(int) $transfer->from_user_id, (int) $transfer->to_user_id], true);
        $primary = $account && (int) $account->owner_user_id === (int) $actor->id;
        $canClaim = !$account;
        $status = $catalog = null;
        $error = null;
        if ($primary && !$transfer) {
            try {
                $status = $this->service->fetch($tenant, $actor, $token, 'status');
                $catalog = $this->service->fetch($tenant, $actor, $token, 'catalog');
                $attempt = $this->service->latestAttempt($tenant, $actor);
                if ($attempt && in_array($attempt->state, ['created', 'open', 'uncertain'], true)) {
                    $observed = $this->service->fetch($tenant, $actor, $token, 'checkout-status', $attempt->offer_id, $attempt->idempotency_key);
                    $state = match ($observed['state'] ?? null) {
                        'open', 'completed', 'expired', 'failed' => $observed['state'],
                        default => 'uncertain',
                    };
                    $this->service->updateAttempt($tenant, $actor, $attempt, $state);
                }
            } catch (CommercialFailure $failure) {
                $error = $failure->reason;
            }
        }
        $owners = $primary ? TenantMembership::where('tenant_id', $tenant->id)->where('role', 'owner')->where('status', 'active')
            ->with('user:id,name,caona_user_id')->get()->filter(fn ($m) => $m->user?->isFederated())
            ->map(fn ($m) => ['id' => $m->user_id, 'name' => $m->user->name])->values() : [];
        $transfer = $transfer ? ['state' => $transfer->state, 'blocker' => $transfer->blocker] : null;
        $canTransfer = \App\Commercial\CommercialEnvironment::value() === 'sandbox';
        return Inertia::render('Commercial/Index', compact('status', 'catalog', 'error', 'primary', 'canClaim', 'owners', 'transfer', 'canReconcile', 'canTransfer'));
    }

    public function bind(Request $request)
    {
        [$tenant, $actor, $token] = $this->context($request);
        try {
            $this->service->claim($tenant, $actor);
            $this->service->fetch($tenant, $actor, $token, 'bind');
            return redirect()->route('commercial.index')->with('success', 'Cartera comercial vinculada.');
        } catch (CommercialFailure $failure) {
            return redirect()->route('commercial.index')->with('error', $this->message($failure->reason));
        }
    }

    public function checkout(Request $request)
    {
        [$tenant, $actor, $token] = $this->context($request);
        $offer = $request->validate(['offer_id' => ['required', 'ulid']])['offer_id'];
        $attempt = null;
        try {
            $attempt = $this->service->attempt($tenant, $actor, $offer);
            $data = $this->service->fetch($tenant, $actor, $token, 'checkout', $offer, $attempt->idempotency_key);
            $url = $this->hostedUrl($data['url'] ?? null, 'checkout');
            $this->service->updateAttempt($tenant, $actor, $attempt, 'open');
            return Inertia::location($url);
        } catch (CommercialFailure $failure) {
            if ($attempt) $this->service->updateAttempt($tenant, $actor, $attempt,
                in_array($failure->reason, ['offer_unavailable', 'coverage_too_close', 'tax_configuration_required', 'exception_active'], true)
                    ? 'failed' : 'uncertain');
            return redirect()->route('commercial.index')->with('error', $this->message($failure->reason));
        }
    }

    public function portal(Request $request)
    {
        [$tenant, $actor, $token] = $this->context($request);
        $slot = 'commercial.portal.'.$tenant->public_id;
        $entry = $request->session()->get($slot);
        if (!is_array($entry) || ($entry['expires'] ?? 0) <= now()->timestamp) {
            $entry = ['key' => (string) Str::uuid(), 'expires' => now()->addMinutes(5)->timestamp];
            $request->session()->put($slot, $entry);
        }
        try {
            $data = $this->service->fetch($tenant, $actor, $token, 'portal', key: $entry['key']);
            return Inertia::location($this->hostedUrl($data['url'] ?? null, 'portal'));
        } catch (CommercialFailure $failure) {
            return redirect()->route('commercial.index')->with('error', $this->message($failure->reason));
        }
    }

    public function transfer(Request $request)
    {
        [$tenant, $actor, $token] = $this->context($request);
        $target = (int) $request->validate(['user_id' => ['required', 'integer', 'min:1']])['user_id'];
        try {
            $this->service->transfer($tenant, $actor, $target);
            $result = $this->service->reconcile($tenant, $actor, $token);
            return redirect()->route('commercial.index')->with('success',
                $result->state === 'completed' ? 'Transferencia confirmada por Core.' : 'Transferencia pendiente de conciliación.');
        } catch (CommercialFailure $failure) {
            return redirect()->route('commercial.index')->with('error', $this->message($failure->reason));
        }
    }

    public function reconcile(Request $request)
    {
        [$tenant, $actor, $token] = $this->context($request);
        try {
            $result = $this->service->reconcile($tenant, $actor, $token);
            return redirect()->route('commercial.index')->with('success', match ($result->state) {
                'completed' => 'Transferencia confirmada por Core.',
                'canceled' => 'Transferencia cancelada.',
                default => 'La transferencia sigue pendiente de conciliación.',
            });
        } catch (CommercialFailure $failure) {
            return redirect()->route('commercial.index')->with('error', $this->message($failure->reason));
        }
    }

    private function context(Request $request): array
    {
        abort_unless(config('commercial.enabled') === true && config('tenancy.enabled') && config('caona.enabled'), 404);
        $tenant = Tenant::findOrFail(app(TenantContext::class)->requireId());
        $actor = $request->user();
        $credentials = $this->identity->open($request->session()->get(CaonaIdentityClient::SESSION));
        abort_unless($actor?->isFederated() && $credentials && hash_equals($actor->caona_user_id, $credentials['subject']), 401);
        return [$tenant, $actor, $credentials['token']];
    }

    private function hostedUrl(mixed $url, string $kind): string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== config('commercial.stripe_hosts.'.$kind)
            || array_intersect(['user', 'pass', 'port'], array_keys($parts))) {
            throw new CommercialFailure('invalid_core_response');
        }
        return $url;
    }

    private function message(string $reason): string
    {
        return match ($reason) {
            'owner_required' => 'Se requiere la persona propietaria comercial de esta cartera.',
            'checkout_pending' => 'Hay una contratación pendiente. Consulta su estado antes de cambiar de plan.',
            'core_conflict' => 'Core requiere revisar el vínculo o la contratación pendiente.',
            'core_forbidden' => 'Core no autorizó la operación. Revisa la sesión y el vínculo.',
            'transfer_pending' => 'La transferencia está pendiente. Requiere conciliación antes de continuar.',
            'coverage_too_close' => 'La cobertura termina pronto. Consulta el procedimiento de contratación con soporte.',
            'tax_configuration_required', 'portal_configuration_required' => 'La configuración comercial de Core requiere revisión.',
            'subscription_exists' => 'Ya existe una suscripción o contratación por conciliar.',
            'exception_active' => 'El acceso excepcional sigue vigente. La activación debe ser solicitada por un administrador autorizado.',
            default => 'No se pudo verificar la operación comercial. Intenta de nuevo más tarde.',
        };
    }
}
