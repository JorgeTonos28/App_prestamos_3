<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AuthorizeTenantResource
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (config('tenancy.enabled')) {
            $ability = in_array($request->method(), ['GET','HEAD'], true) ? 'view' : ($request->isMethod('DELETE') ? 'delete' : 'update');
            foreach (['client','loan','payment'] as $key) {
                $resource = $request->route($key);
                if ($resource instanceof Model) Gate::authorize($ability, $resource);
            }
            $loan = $request->route('loan');
            $payment = $request->route('payment');
            if ($loan instanceof Model && $payment instanceof Model) abort_unless((int) $payment->loan_id === (int) $loan->id, 404);
        }
        return $next($request);
    }
}
