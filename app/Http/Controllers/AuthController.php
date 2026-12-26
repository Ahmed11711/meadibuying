<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function show()
    {
        return Inertia::render('Login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string'], [
            'required' => 'الخانة دي مطلوبة.', 'email' => 'اكتب إيميل صحيح.',
        ]);
        $key = 'login:'.mb_strtolower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'محاولات كتير. جرب تاني بعد '.RateLimiter::availableIn($key).' ثانية.']);
        }
        if (! Auth::attempt($data, $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'الإيميل أو كلمة السر غلط.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function password(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|current_password',
            'password' => ['required', 'confirmed', Password::min(10)],
        ], [
            'required' => 'الخانة دي مطلوبة.', 'current_password' => 'كلمة السر الحالية غلط.',
            'confirmed' => 'التأكيد مش مطابق.', 'password.min' => 'أقل حاجة 10 حروف.',
        ]);
        Auth::logoutOtherDevices($data['current_password']);
        $request->user()->update(['password' => $data['password']]);

        return back()->with('flash', ['ok' => true, 'text' => 'كلمة السر اتغيرت.']);
    }
}
