<?php

namespace App\Services;

use App\DTOs\LoginDTO;
use App\DTOs\RegisterUserDTO;
use App\Models\Driver;
use App\Models\Rider;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Repositories\WalletRepository;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;

class AuthService
{
    public function __construct(
        private UserRepository $userRepo,
        private WalletRepository $walletRepo,
    ) {}

    public function register(RegisterUserDTO $dto): array
    {
        if (! in_array($dto->role, ['rider', 'driver'])) {
            abort(403, 'Unauthorized role registration.');
        }

        $user = $this->userRepo->create([
            'name' => $dto->name,
            'email' => $dto->email,
            'phone' => $dto->phone,
            'password' => Hash::make($dto->password),
            'gender' => $dto->gender,
            'national_id' => $dto->nationalId,
            'national_id_verified_at' => null,
            'name_parts' => $dto->nameParts,
        ]);

        $role = Role::findOrCreate($dto->role);
        $user->roles()->attach($role->id);

        if ($dto->role === 'rider') {
            Rider::create(['user_id' => $user->id]);
        } elseif ($dto->role === 'driver') {
            Driver::create(['user_id' => $user->id]);
        }

        $this->walletRepo->createForUser($user->id);

        $token = $user->createToken('auth-token')->plainTextToken;

        AuditLogService::log('register', $user->id, $dto->role, User::class, $user->id);

        return ['user' => $user, 'token' => $token];
    }

    public function login(LoginDTO $dto): array
    {
        // Phone keyboards capitalise the first letter and add a trailing space; match on trimmed, lower-case email
        $email = trim($dto->email);
        $throttleKeys = [
            'login:acct:'.mb_strtolower($email),
            'login:ip-acct:'.request()->ip().'|'.mb_strtolower($email),
        ];
        $maxAttempts = (int) config('security.login_max_attempts', 5);
        $lockSeconds = (int) config('security.login_lock_minutes', 15) * 60;
        foreach ($throttleKeys as $key) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                Log::channel('security')->warning('login_locked_out', ['email' => $email, 'ip' => request()->ip()]);
                abort(response()->json([
                    'success' => false,
                    'message' => 'Too many failed attempts. Try again later.',
                    'code' => 'LOGIN_LOCKED',
                ], 429, ['Retry-After' => RateLimiter::availableIn($key)]));
            }
        }

        $user = $this->userRepo->findByEmail($email)
            ?? User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();

        if (! $user || ! Hash::check($dto->password, $user->password)) {
            foreach ($throttleKeys as $key) {
                RateLimiter::hit($key, $lockSeconds);
            }
            Log::channel('security')->notice('login_failed', ['email' => $email, 'ip' => request()->ip()]);
            $actorId = $user ? $user->id : null;
            AuditLogService::log('login_failed', $actorId, null, null, null, null, ['email' => $dto->email]);
            abort(401, 'The provided credentials are incorrect.');
        }

        foreach ($throttleKeys as $key) {
            RateLimiter::clear($key);
        }
        $token = $user->createToken('auth-token')->plainTextToken;

        AuditLogService::log('login', $user->id, null, User::class, $user->id);

        return ['user' => $user, 'token' => $token];
    }

    public function logout(User $user): void
    {
        AuditLogService::log('logout', $user->id, null, User::class, $user->id);
        $token = $user->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }
    }
}
