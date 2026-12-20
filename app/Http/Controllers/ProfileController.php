<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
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

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        DB::connection()->transaction(function () use ($user): void {
            $central = DB::connection();
            $central->table('users')->where('id', $user->id)->lockForUpdate()->firstOrFail();
            $tenantIds = $central->table('tenant_users')->where('user_id', $user->id)
                ->where('role', 'tenant_admin')->orderBy('tenant_id')->pluck('tenant_id');
            $central->table('tenants')->whereIn('id', $tenantIds)->orderBy('id')->lockForUpdate()->get();

            foreach ($tenantIds as $tenantId) {
                $activeAdministrators = $central->table('tenant_users')
                    ->join('users', 'users.id', '=', 'tenant_users.user_id')
                    ->where('tenant_users.tenant_id', $tenantId)
                    ->where('tenant_users.role', 'tenant_admin')
                    ->where('users.is_active', true)
                    ->count();
                abort_if($user->is_active && $activeAdministrators <= 1, 409, 'No se puede retirar al último administrador activo.');
            }

            Auth::logout();
            $user->delete();
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
