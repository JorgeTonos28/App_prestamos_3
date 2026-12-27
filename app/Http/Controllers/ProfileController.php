<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'federated' => (bool) $request->user()->isFederated(),
            'coreProfileUrl' => $request->user()->isFederated()
                ? app(\App\Identity\CaonaIdentityClient::class)->configuration()['origin'].'/profile' : null,
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        abort_if(config('caona.enabled') || $request->user()?->isFederated(), 403);
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        if (\App\Models\TenantMembership::where('user_id', $user->id)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'password' => 'La cuenta tiene membresías históricas. La eliminación requiere un procedimiento administrativo.',
            ]);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
