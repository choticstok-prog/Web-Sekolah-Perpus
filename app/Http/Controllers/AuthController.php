<?php

namespace App\Http\Controllers;

use App\Mail\EmailVerificationCodeMail;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Throwable;

class AuthController extends Controller
{
    /**
     * Show the login form.
     */
    public function showLoginForm(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an authentication attempt.
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'password.required' => 'Password wajib diisi.',
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $request->session()->regenerate();

            /** @var User $user */
            $user = Auth::user();

            if ($user->isAdmin()) {
                return redirect()->intended(route('admin.dashboard'))
                    ->with('success', 'Selamat datang kembali, Admin '.$user->name.'!');
            }

            return redirect()->intended(route('catalog.index'))
                ->with('success', 'Selamat datang kembali, '.$user->name.'!');
        }

        return back()->withErrors([
            'email' => 'Email atau password yang Anda masukkan salah.',
        ])->onlyInput('email');
    }

    /**
     * Show the registration form.
     */
    public function showRegisterForm(): View
    {
        return view('auth.register');
    }

    /**
     * Send a 6-digit email verification code from choticstok@gmail.com.
     */
    public function sendVerificationCode(Request $request): JsonResponse
    {
        if ($request->has('email')) {
            $request->merge([
                'email' => strtolower(mb_trim((string) $request->input('email'))),
            ]);
        }

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'name' => ['nullable', 'string', 'max:255'],
        ], [
            'email.required' => 'Masukkan alamat email terlebih dahulu.',
            'email.email' => 'Format alamat email tidak valid.',
            'email.unique' => 'Email ini sudah terdaftar. Silakan langsung masuk ke akun Anda.',
        ]);

        $existingOtp = $request->session()->get('email_verification_otp');
        if (is_array($existingOtp) && isset($existingOtp['sent_at'])) {
            $elapsed = now()->timestamp - (int) $existingOtp['sent_at'];
            if ($elapsed < 60) {
                $remaining = 60 - $elapsed;

                return response()->json([
                    'message' => "Tunggu {$remaining} detik sebelum mengirim ulang kode verifikasi.",
                    'retry_after' => $remaining,
                ], 429);
            }
        }

        if (app()->environment('production') && config('mail.default') === 'log') {
            return response()->json([
                'message' => 'Layanan pengiriman email (SMTP choticstok@gmail.com) belum dikonfigurasi pada server. Hubungi admin untuk mengatur kredensial SMTP.',
            ], 503);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        try {
            Mail::to($validated['email'])->send(
                new EmailVerificationCodeMail($code, $validated['name'] ?? null)
            );
        } catch (Throwable $e) {
            Log::error('Gagal mengirim email verifikasi pendaftaran', [
                'email' => $validated['email'],
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal mengirim email verifikasi. Pastikan alamat email valid dan server SMTP aktif.',
            ], 500);
        }

        $request->session()->put('email_verification_otp', [
            'email' => $validated['email'],
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(10)->timestamp,
            'sent_at' => now()->timestamp,
        ]);

        return response()->json([
            'message' => 'Kode verifikasi 6 digit telah dikirim ke '.$validated['email'].' dari choticstok@gmail.com.',
            'expires_in' => 600,
            'retry_after' => 60,
        ]);
    }

    /**
     * Handle user registration.
     */
    public function register(Request $request): RedirectResponse
    {
        if ($request->has('email')) {
            $request->merge([
                'email' => strtolower(mb_trim((string) $request->input('email'))),
            ]);
        }

        if ($request->has('verification_code')) {
            $request->merge([
                'verification_code' => mb_trim((string) $request->input('verification_code')),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'verification_code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.unique' => 'Email sudah terdaftar.',
            'verification_code.required' => 'Kode verifikasi email wajib diisi.',
            'verification_code.digits' => 'Kode verifikasi harus berupa 6 digit angka.',
            'password.required' => 'Password wajib diisi.',
            'password.min' => 'Password minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
        ]);

        $otpData = $request->session()->get('email_verification_otp');
        if (! is_array($otpData) || ($otpData['email'] ?? null) !== $validated['email']) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->withErrors([
                    'verification_code' => 'Silakan kirim kode verifikasi ke email '.$validated['email'].' terlebih dahulu.',
                ]);
        }

        if (now()->timestamp > (int) ($otpData['expires_at'] ?? 0)) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->withErrors([
                    'verification_code' => 'Kode verifikasi sudah kedaluwarsa. Silakan kirim ulang kode baru.',
                ]);
        }

        if (! Hash::check($validated['verification_code'], (string) ($otpData['code_hash'] ?? ''))) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->withErrors([
                    'verification_code' => 'Kode verifikasi yang Anda masukkan salah.',
                ]);
        }

        try {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => 'peminjam',
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'email_verified_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->withErrors([
                    'email' => 'Email sudah terdaftar. Silakan gunakan email lain atau langsung masuk ke akun Anda.',
                ]);
        }

        $request->session()->forget('email_verification_otp');

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('catalog.index'))
            ->with('success', 'Pendaftaran dan verifikasi email berhasil! Selamat datang di Sistem Perpustakaan.');
    }

    /**
     * Log the user out of the application.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('success', 'Anda telah berhasil logout.');
    }
}
