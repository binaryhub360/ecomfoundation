<?php

namespace App\Http\Controllers\Api\V2;

use App\Notifications\AppEmailVerificationNotification;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\PasswordReset;
use App\Notifications\PasswordResetRequest;
use Illuminate\Support\Str;
use App\Http\Controllers\OTPVerificationController;
use App\Rules\Recaptcha;
use App\Utility\VerificationCode;
use Hash;
use Illuminate\Validation\Rule;

class PasswordResetController extends Controller
{
    public function forgetRequest(Request $request)
    {

         // validate recaptcha
        $request->validate([
            'g-recaptcha-response' => [
                Rule::when(get_setting('google_recaptcha') == 1 && get_setting('recaptcha_forgot_password') == 1, ['required', new Recaptcha()], ['sometimes'])
            ],
        ]);
        if ($request->send_code_by == 'email') {
            $user = User::where('email', $request->email_or_phone)->first();
        } else {
            $user = User::where('phone', $request->email_or_phone)->first();
        }


        if (!$user) {
            return response()->json([
                'result' => false,
                'message' => translate('User is not found')
            ], 404);
        }

        if ($user) {
            $user->verification_code = VerificationCode::generate();
            $user->save();
            if ($request->send_code_by == 'phone') {

                $otpController = new OTPVerificationController();
                $otpController->send_code($user);
            } else {
                try {

                    $user->notify(new AppEmailVerificationNotification());
                } catch (\Exception $e) {
                }
            }
        }

        return response()->json([
            'result' => true,
            'message' => translate('A code is sent')
        ], 200);
    }

    /**
     * Security (SEC-10): the lookup used to be by code alone, across all users.
     * A missing code matched "IS NULL" (the admin); any user's code reset that
     * user's password. Now the code must be present and match the account
     * identified by email_or_phone; attempts are throttled and all API tokens
     * are revoked after a reset.
     *
     * Older app builds send no identifier. They are rejected unless
     * API_PASSWORD_RESET_LEGACY=true (not recommended; still requires a
     * non-empty matching code and is throttled).
     */
    public function confirmReset(Request $request)
    {
        $code = $request->verification_code;
        $identifier = trim((string) $request->email_or_phone);
        $throttleKey = 'api-password-reset|' . strtolower($identifier) . '|' . $request->ip();

        if (VerificationCode::tooManyAttempts($throttleKey)) {
            return response()->json([
                'result' => false,
                'message' => translate('Too many attempts. Please try again later.'),
            ], 429);
        }

        if (!VerificationCode::isPresent($code) || strlen((string) $request->password) < 6) {
            VerificationCode::hit($throttleKey);
            return response()->json([
                'result' => false,
                'message' => translate('Verification code and a password of at least 6 characters are required'),
            ], 422);
        }

        if ($identifier !== '') {
            $user = User::whereNotNull('verification_code')
                ->where(function ($query) use ($identifier) {
                    $query->where('email', $identifier)->orWhere('phone', $identifier);
                })
                ->first();
        } elseif (config('auth.api_password_reset_legacy')) {
            $user = User::whereNotNull('verification_code')
                ->where('verification_code', (string) $code)
                ->first();
        } else {
            return response()->json([
                'result' => false,
                'message' => translate('email_or_phone is required'),
            ], 422);
        }

        if ($user != null && !VerificationCode::matches($user->verification_code, $code)) {
            $user = null;
        }

        if ($user == null) {
            VerificationCode::hit($throttleKey);
        }

        if ($user != null) {
            VerificationCode::clear($throttleKey);
            $user->verification_code = null;
            $user->password = Hash::make($request->password);
            $user->save();
            $user->tokens()->delete();
            return response()->json([
                'result' => true,
                'message' => translate('Your password is reset.Please login'),
            ], 200);
        } else {
            return response()->json([
                'result' => false,
                'message' => translate('No user is found'),
            ], 200);
        }
    }

    public function resendCode(Request $request)
    {

        if ($request->verify_by == 'email') {
            $user = User::where('email', $request->email_or_phone)->first();
        } else {
            $user = User::where('phone', $request->email_or_phone)->first();
        }


        if (!$user) {
            return response()->json([
                'result' => false,
                'message' => translate('User is not found')
            ], 404);
        }

        $user->verification_code = VerificationCode::generate();
        $user->save();

        if ($request->verify_by == 'email') {
            $user->notify(new AppEmailVerificationNotification());
        } else {
            $otpController = new OTPVerificationController();
            $otpController->send_code($user);
        }



        return response()->json([
            'result' => true,
            'message' => translate('A code is sent again'),
        ], 200);
    }
}
