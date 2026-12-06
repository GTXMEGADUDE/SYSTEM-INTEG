<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\IdentityVerification;
use App\Models\Organization;
use App\Models\OrganizationDocument;
use App\Models\User;
use App\Rules\PersonName;
use App\Support\AppState;
use App\Support\BarangayDirectory;
use App\Support\Documents;
use App\Support\EmailNotifications;
use App\Support\MediaStorage;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

// Signing in and out, and creating accounts. Buyers can shop right away; an organization's representative
// applies and can sign in once an administrator approves the organization. Every attempt goes in the activity log.
class AuthController extends Controller
{
    private const HOSTED_DEMO_LOGIN_EMAILS = ['alex@example.com', 'ramon@example.com', 'admin@example.com'];

    private const POLICIES_VERSION = '2026-11-27';

    public function state(Request $request): JsonResponse
    {
        $user = Auth::user();
        // An account suspended or terminated since it signed in is signed out here, and the page is told why.
        if ($user && $user->status !== 'Active') {
            $blocked = strtolower($user->status);
            $blockedReason = match ($user->status) {
                'Suspended' => $user->suspension_reason,
                'Declined' => $user->organization?->application_decline_reason,
                'Terminated' => $user->organization?->terminated_for,
                default => null,
            };
            $this->signOut($request);

            return response()->json(['blocked' => $blocked, 'blockedReason' => $blockedReason] + AppState::for(null))->header('Cache-Control', 'no-store');
        }

        return response()->json(AppState::for($user))->header('Cache-Control', 'no-store');
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|max:160', 'password' => 'required|string|max:200'], ['email.*' => 'Enter your email address.', 'password.*' => 'Enter your password.']);
        $email = strtolower(trim($data['email']));
        $account = User::where('email', $email)->first();
        $refuse = function (string $type, string $detail, string $message) use ($account, $email) {
            Activity::record($type, $account ? $account->email : $email, $detail);

            return response()->json(['message' => $message], 422);
        };
        if (! $account) {
            return $refuse('signin-failed', 'No account with this email', 'The email or password is incorrect.');
        }
        if (! Hash::check($data['password'], $account->password)
            || ($this->isSharedStarterPassword($data['password']) && ! in_array($email, self::HOSTED_DEMO_LOGIN_EMAILS, true))) {
            return $refuse('signin-failed', 'Wrong password', 'The email or password is incorrect.');
        }
        if (! $account->email_verified_at) {
            return $refuse('signin-unverified', 'Email verification required', 'Verify your email with the code we sent before signing in.');
        }
        if ($account->status === 'Suspended') {
            $reason = trim((string) $account->suspension_reason);
            $message = 'This account is suspended.'.($reason ? ' Reason: '.$reason : ' Contact AniBayan support if you think this is a mistake.');

            return $refuse('signin-blocked', 'Account suspended', $message);
        }
        $organization = $account->organization;
        $declineReason = trim((string) ($organization?->application_decline_reason ?? ''));
        $terminationReason = trim((string) ($organization?->terminated_for ?? ''));
        $blocked = [
            'Pending' => ['signin-waiting', 'Application under review', 'Your organization application is still being reviewed. You can sign in once an administrator approves it.'],
            'Declined' => ['signin-blocked', 'Application declined', 'Your organization application was declined, so this account can’t sign in.'.($declineReason ? ' Reason: '.$declineReason : '')],
            'Terminated' => ['signin-blocked', 'Organization terminated', 'Your organization was terminated, so this account can’t sign in.'.($terminationReason ? ' Reason: '.$terminationReason : ' Contact AniBayan support if you think this is a mistake.')],
        ][$account->status] ?? null;
        if ($blocked) {
            return $refuse(...$blocked);
        }
        Auth::login($account);
        $request->session()->regenerate();
        $account->update(['last_active_on' => today()]);
        Activity::record('signin', $account->email);

        // A dual-role account lands in the buyer workspace first and can switch to its seller workspace.
        return response()->json(['role' => $account->isBuyer() ? 'Consumer' : $account->role]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        if (! EmailNotifications::isConfigured()) {
            return response()->json(['message' => 'Password reset email is not available yet. Contact AniBayan support.'], 503);
        }

        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email|max:160'], ['email.*' => 'Enter your email address.']);

        if (EmailNotifications::isPlaceholderAddress($data['email'])) {
            return response()->json(['message' => 'If an account exists for that email, we sent a password reset link.']);
        }

        // Keep the response identical whether or not an account exists.
        try {
            $status = Password::sendResetLink($data);
        } catch (Throwable $exception) {
            try {
                if ($user = User::where('email', $data['email'])->first()) {
                    Password::broker()->deleteToken($user);
                }
            } catch (Throwable $cleanupException) {
                Log::warning('AniBayan password reset token cleanup failed.', ['error_type' => $cleanupException::class]);
            }
            Log::warning('AniBayan password reset email failed.', ['error_type' => $exception::class]);

            return response()->json(['message' => 'The reset email could not be sent right now. Try again later.'], 503);
        }

        if ($status === Password::RESET_THROTTLED) {
            return response()->json(['message' => 'Wait a little before requesting another reset link.'], 429);
        }

        return response()->json(['message' => 'If an account exists for that email, we sent a password reset link.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => 'required|email|max:160', 'token' => 'required|string',
            'password' => ['required', 'string', 'min:8', 'max:200', 'confirmed', $this->rejectSharedStarterPassword()],
        ], [
            'email.*' => 'Enter your email address.', 'token.*' => 'This reset link is invalid or expired. Request a new one.',
            'password.min' => 'Use at least 8 characters.', 'password.confirmed' => 'The passwords do not match.',
        ]);

        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            event(new PasswordReset($user));
            EmailNotifications::send($user->email, 'AniBayan account security notice', 'Your password was reset',
                'The password for your AniBayan account was reset. If you did not make this change, contact AniBayan support.',
                ['Account' => $user->name], url('/anibayan/login.html'), 'Sign in');
        });

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Your password has been reset.']);
        }

        $message = match ($status) {
            Password::RESET_THROTTLED => 'Wait a little before trying another reset link.',
            default => 'This reset link is invalid or expired. Request a new one.',
        };

        return response()->json(['message' => $message], 422);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email|max:160', 'code' => 'required|digits:6']);
        $account = User::where('email', $data['email'])->first();
        if (! $account || $account->email_verified_at) {
            return response()->json(['message' => 'That verification code is invalid or expired. Request a new code.'], 422);
        }
        if ($account->email_otp_attempts >= 5 || ! $account->email_otp_expires_at?->isFuture()
            || ! $account->email_otp_hash || ! Hash::check($data['code'], $account->email_otp_hash)) {
            $attempts = (int) $account->email_otp_attempts + 1;
            $account->update([
                'email_otp_attempts' => $attempts,
                'email_otp_hash' => $attempts >= 5 ? null : $account->email_otp_hash,
                'email_otp_expires_at' => $attempts >= 5 ? null : $account->email_otp_expires_at,
            ]);
            Activity::record('email-otp-failed', $account->email, 'Email code rejected');

            return response()->json(['message' => 'That verification code is invalid or expired. Request a new code.'], 422);
        }
        $account->update(['email_verified_at' => now(), 'email_otp_hash' => null, 'email_otp_expires_at' => null, 'email_otp_attempts' => 0]);
        Activity::record('email-verified', $account->email);

        return response()->json(['verified' => true, 'status' => $account->status]);
    }

    public function resendEmailCode(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email|max:160']);
        $account = User::where('email', $data['email'])->first();
        if (! $account || $account->email_verified_at) {
            return response()->json(['message' => 'If the account needs verification, a new code has been sent.']);
        }
        if (! EmailNotifications::isConfigured()) {
            return response()->json(['message' => 'Email verification is not available yet. '.EmailNotifications::setupMessage()], 503);
        }
        $code = (string) random_int(100000, 999999);
        $account->update(['email_otp_hash' => Hash::make($code), 'email_otp_expires_at' => now()->addMinutes(10), 'email_otp_attempts' => 0]);
        EmailNotifications::send($account->email, 'AniBayan email verification code', 'Verify your email address',
            'Enter this one-time code on AniBayan to verify your email. It expires in 10 minutes.', ['Verification code' => $code]);
        Activity::record('email-otp-sent', $account->email);

        return response()->json(['message' => 'If the account needs verification, a new code has been sent.']);
    }

    // Existing buyers can apply to sell from their signed-in account; no second email or password is created.
    public function register(Request $request): JsonResponse
    {
        $organization = $request->input('type') === 'organization';
        $signedIn = Auth::user();
        // Emails are kept in lower case, and names are compared ignoring capitals (Postgres compares them exactly).
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
            'first_name' => PersonName::normalize((string) $request->input('first_name')),
            'middle_initial' => trim((string) $request->input('middle_initial')),
            'last_name' => PersonName::normalize((string) $request->input('last_name')),
        ]);
        if ($organization && is_string($request->input('barangay'))) {
            $request->merge(['barangay' => trim(preg_replace('/\s+/', ' ', $request->input('barangay')))]);
        }
        $existingSellerApplication = $organization && $signedIn && $signedIn->isBuyer()
            && strcasecmp($signedIn->email, (string) $request->input('email')) === 0 && ! $signedIn->organization_id;
        $rules = [
            'type' => 'required|in:buyer,organization', 'first_name' => ['required', 'string', 'min:1', 'max:60', new PersonName],
            'middle_initial' => ['nullable', 'string', 'max:2', 'regex:/^\p{L}\.?$/u'],
            'last_name' => ['required', 'string', 'min:1', 'max:60', new PersonName],
            'email' => ['required', 'email', 'max:120', ...($existingSellerApplication ? [] : ['unique:users,email'])],
            'phone' => ['required', 'regex:'.ActionController::PHONE],
            'sensitive_data_consent' => ['required', 'in:'.self::POLICIES_VERSION],
            'policies_accepted' => ['required', 'in:'.self::POLICIES_VERSION],
            'terms_version' => ['required', 'in:'.self::POLICIES_VERSION], 'privacy_notice_version' => ['required', 'in:'.self::POLICIES_VERSION],
        ];
        if (! $existingSellerApplication) {
            $rules['password'] = ['required', 'string', 'min:8', 'max:200', 'confirmed', $this->rejectSharedStarterPassword()];
            $rules['id_type'] = ['required', Rule::in(['Philippine National ID', 'Passport', 'Driver’s license', 'UMID', 'SSS ID', 'PhilHealth ID', 'Voter’s ID', 'Postal ID', 'Other government ID'])];
            $rules['id_number'] = ['required', 'string', 'min:4', 'max:80', function (string $attribute, mixed $value, \Closure $fail) {
                if (strlen(preg_replace('/[^a-z0-9]/i', '', (string) $value)) < 4) {
                    $fail('Enter at least four letters or numbers from the ID.');
                }
            }];
            $rules['identity_document'] = 'required|file|max:'.Documents::MAX_KB.'|mimetypes:'.implode(',', Documents::MIMES);
        }
        if ($organization) {
            $rules += [
                'orgName' => ['required', 'string', 'min:3', 'max:80', function (string $attribute, mixed $value, \Closure $fail) {
                    if (Organization::whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $value))])->exists()) {
                        $fail('An organization with this name is already on AniBayan.');
                    }
                }], 'barangay' => 'required|string|min:2|max:80|not_in:__other__',
                'crops' => 'required|string|min:3|max:80',
                'documents' => 'required|array:'.implode(',', array_keys(Documents::TYPES)).'|min:1',
                'documents.*' => 'required|file|max:'.Documents::MAX_KB.'|mimetypes:'.implode(',', Documents::MIMES),
            ];
        }
        $validator = Validator::make($request->all(), $rules, [
            'middle_initial.regex' => 'Enter one letter for your middle initial, or leave it blank.',
        ]);
        if ($validator->fails()) {
            Activity::record('register-refused', strtolower(trim((string) $request->input('email'))), implode(', ', array_keys($validator->errors()->messages())));

            return response()->json(['message' => $organization
                ? 'Your application couldn’t be submitted. Check your details and try again.'
                : 'Your account couldn’t be created. Check your details and try again.'], 422);
        }
        $data = $validator->validated();
        if (! $existingSellerApplication && EmailNotifications::isPlaceholderAddress($data['email'])) {
            return response()->json(['message' => 'Enter an email address that can receive a verification code.'], 422);
        }
        if (! $existingSellerApplication && ! EmailNotifications::isConfigured()) {
            return response()->json(['message' => 'Email verification is not available yet. '.EmailNotifications::setupMessage()], 503);
        }
        $data['name'] = trim(implode(' ', array_filter([
            trim($data['first_name']),
            trim((string) ($data['middle_initial'] ?? '')) !== '' ? mb_substr(strtoupper(rtrim(trim($data['middle_initial']), '.')), 0, 1).'.' : null,
            trim($data['last_name']),
        ])));
        $identityHash = null;
        $otp = null;
        if (! $existingSellerApplication) {
            $otp = (string) random_int(100000, 999999);
            $identityHash = hash_hmac('sha256', preg_replace('/[^a-z0-9]/u', '', mb_strtolower(trim($data['id_number']))), (string) config('app.key'));
            if (IdentityVerification::where('id_number_hash', $identityHash)->exists()) {
                Activity::record('identity-duplicate', $data['email'], 'Duplicate identity submission');

                return response()->json(['message' => 'Your account couldn’t be created. Check your details and try again.'], 422);
            }
        }
        if ($organization) {
            $data['barangay'] = trim(preg_replace('/\s+/', ' ', $data['barangay']));
            $knownBarangay = collect(BarangayDirectory::names())->first(fn ($name) => mb_strtolower($name) === mb_strtolower($data['barangay']));
            if ($knownBarangay) {
                $data['barangay'] = $knownBarangay;
            }
        }
        $stored = [];
        try {
            $account = DB::transaction(function () use ($data, $organization, $request, &$stored, $existingSellerApplication, $signedIn, $identityHash, $otp) {
                $org = null;
                if ($organization) {
                    $org = Organization::create([
                        'name' => $data['orgName'], 'barangay' => $data['barangay'], 'crop' => $data['crops'], 'image' => 'field-detail.jpg',
                        'status' => 'Pending review', 'representative' => $data['name'], 'phone' => $data['phone'], 'applied_on' => today(),
                    ]);
                    foreach (array_keys(Documents::TYPES) as $type) {
                        if ($file = $request->file('documents.'.$type)) {
                            $stored[] = Documents::store($org, $type, $file);
                        }
                    }
                }

                if ($existingSellerApplication) {
                    $account = $signedIn;
                    $account->update([
                        'name' => $data['name'], 'first_name' => $data['first_name'], 'middle_initial' => $data['middle_initial'] ?? null,
                        'last_name' => $data['last_name'], 'role' => 'Representative', 'roles' => array_values(array_unique(array_merge($account->roles ?? ['buyer'], ['buyer', 'seller']))),
                        'organization_id' => $org->id, 'phone' => $data['phone'],
                        'sensitive_data_consent_version' => $data['sensitive_data_consent'], 'sensitive_data_consent_at' => now(),
                    ]);
                } else {
                    $account = User::create([
                        'name' => $data['name'], 'first_name' => $data['first_name'], 'middle_initial' => $data['middle_initial'] ?? null,
                        'last_name' => $data['last_name'], 'email' => strtolower($data['email']), 'password' => $data['password'],
                        'role' => $organization ? 'Representative' : 'Consumer', 'roles' => $organization ? ['buyer', 'seller'] : ['buyer'],
                        'organization_id' => $org?->id, 'status' => $organization ? 'Pending' : 'Active', 'email_verified_at' => null,
                        'email_otp_hash' => Hash::make((string) $otp),
                        'email_otp_expires_at' => now()->addMinutes(10), 'email_otp_attempts' => 0,
                        'verification_status' => 'Pending', 'phone' => $data['phone'], 'joined_on' => today(), 'last_active_on' => today(),
                        'terms_version' => $data['terms_version'], 'privacy_notice_version' => $data['privacy_notice_version'], 'policies_accepted_at' => now(),
                        'sensitive_data_consent_version' => $data['sensitive_data_consent'],
                        'sensitive_data_consent_at' => now(),
                    ]);
                    $file = $request->file('identity_document');
                    $path = 'identity-verifications/'.Str::random(40).'.'.$file->guessExtension();
                    MediaStorage::putPrivate($path, (string) file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream');
                    $stored[] = $path;
                    $account->identityVerification()->create([
                        'id_type' => $data['id_type'], 'id_number_hash' => $identityHash, 'name' => $data['name'], 'path' => $path,
                        'original_name' => Str::limit(str_replace(["\0", '/', '\\'], ' ', $file->getClientOriginalName()) ?: 'identity-document', 150, ''),
                        'mime' => $file->getMimeType() ?: 'application/octet-stream', 'size' => $file->getSize(), 'status' => 'Pending',
                    ]);
                }

                return $account;
            });
        } catch (QueryException $e) {
            MediaStorage::deletePrivate($stored);
            if ($identityHash && IdentityVerification::where('id_number_hash', $identityHash)->exists()) {
                Activity::record('identity-duplicate', $data['email'], 'Duplicate identity submission');

                return response()->json(['message' => 'Your account couldnâ€™t be created. Check your details and try again.'], 422);
            }
            throw $e;
        } catch (Throwable $e) {
            MediaStorage::deletePrivate($stored);
            throw $e;
        }
        Activity::record($existingSellerApplication ? 'seller-role-added' : 'register', $account->email, $organization ? 'Organization application · '.$data['orgName'] : 'Buyer');
        if (! $existingSellerApplication) {
            EmailNotifications::send($account->email, 'AniBayan email verification code', 'Verify your email address',
                'Enter this one-time code on AniBayan to verify your email. It expires in 10 minutes.', ['Verification code' => $otp]);
        }
        EmailNotifications::send($account->email,
            $organization ? 'AniBayan organization application received' : 'Welcome to AniBayan',
            $organization ? 'Your organization application is in' : 'Welcome to AniBayan',
            $organization
                ? 'We received the application for '.$data['orgName'].'. An administrator will review it and email you when there is an update.'
                : 'Your account is ready. You can browse local harvests and place an order from AniBayan.',
            ['Account' => $account->name, 'Status' => $organization ? 'Application under review' : 'Active'],
            url($organization ? '/anibayan/login.html' : '/anibayan/consumer.html'),
            $organization ? 'View application status' : 'Shop the harvest');

        return response()->json([
            'role' => $account->isBuyer() ? 'Consumer' : 'Representative', 'organization' => $organization ? $data['orgName'] : null,
            'email' => $account->email, 'verificationRequired' => ! $existingSellerApplication,
        ]);
    }

    // An application's file, for administrators only; anyone else gets the same answer as for a file that doesn't exist.
    public function document(int $id): Response
    {
        $document = OrganizationDocument::find($id);
        if (! $document || ! Auth::user()?->isAdmin()) {
            self::refuse('That file isn’t available.', 404);
        }

        return MediaStorage::privateResponse($document->path, $document->mime);
    }

    public function verificationDocument(int $id): Response
    {
        $document = IdentityVerification::find($id);
        if (! $document || ! Auth::user()?->isAdmin()) {
            self::refuse('That file isn’t available.', 404);
        }

        return MediaStorage::privateResponse($document->path, $document->mime);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($user = Auth::user()) {
            Activity::record('signout', $user->email);
        }
        $this->signOut($request);

        return response()->json(['signedOut' => true]);
    }

    private function signOut(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function isSharedStarterPassword(string $password): bool
    {
        $starter = (string) config('anibayan.demo_password', '');

        return config('app.env') === 'production' && $starter !== '' && hash_equals($starter, $password);
    }

    private function rejectSharedStarterPassword(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && $this->isSharedStarterPassword($value)) {
                $fail('This shared starter password is disabled. Choose another password or use password reset.');
            }
        };
    }
}
