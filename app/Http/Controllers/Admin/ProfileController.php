<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        return view('admin.profile', [
            'user' => $this->admin($request),
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $this->admin($request);

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            return back()->withErrors([
                'current_password' => 'A senha atual não confere.',
            ]);
        }

        $user->password = $data['password'];
        $user->save();

        return redirect()
            ->route('admin.profile')
            ->with('success', 'Senha alterada.');
    }

    private function admin(Request $request): User
    {
        $user = $request->attributes->get('adminUser');

        if ($user instanceof User) {
            return $user;
        }

        abort(403);
    }
}
