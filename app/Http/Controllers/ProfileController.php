<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(): View
    {
        $user = \auth()->user();
        return view('admin.profile.index', compact('user'));
    }

    /**
     * Update the user's profile information.
     */
    public function update(User $user, ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        $request->user()->save();

        return redirect()->back()->with('success', 'Успешно изменено');
    }

    /**
     * PATCH /api/profile/{user}: только свой профиль.
     *
     * {user} оставлен в адресе для совместимости с порталом партнёров, но менять можно
     * только пользователя из токена. Раньше здесь менялся любой {user}: токеном партнёра
     * можно было сменить почту админа и затем сбросить ему пароль.
     */
    public function updateApi(User $user, ProfileUpdateRequest $request)
    {
        $current = $request->user();
        abort_unless($current && (int) $user->id === (int) $current->id, 403, 'Можно изменить только свой профиль.');

        $data = $request->validated();

        // Смена почты: если вызывающая сторона прислала текущий пароль, он должен совпасть.
        // Обязательным пароль станет после доработки портала (PROFILE_EMAIL_CHANGE_REQUIRES_PASSWORD=true).
        $emailChanged = mb_strtolower(trim((string) $data['email'])) !== mb_strtolower(trim((string) $current->email));
        if ($emailChanged) {
            $request->validate([
                'current_password' => [
                    config('auth.profile_email_change_requires_password') ? 'required' : 'nullable',
                    'string',
                    'current_password:sanctum',
                ],
            ], [
                'current_password.required' => 'Для смены почты введите текущий пароль.',
                'current_password.current_password' => 'Неверный текущий пароль.',
            ]);
        }

        $current->fill($data);
        $current->save();

        return response()->json(['result' => true]);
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

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed']
        ]);

        Auth::user()->password = Hash::make($data['password']);
        Auth::user()->save();


        return redirect()->back()->with('success', 'Пароль успешно изменен');
    }

    public function changePasswordApi(Request $request)
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:8']
        ]);

        Auth::user()->password = Hash::make($data['password']);
        Auth::user()->save();

        return response()->json(['result' => true]);


    }
}
