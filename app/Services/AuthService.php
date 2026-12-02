<?php

namespace App\Services;

use App\DTOs\RegisterUserDTO;
use App\DTOs\LoginDTO;
use App\Models\User;
use App\Models\Rider;
use App\Models\Driver;
use App\Models\Wallet;
use App\Enums\DriverStatus;
use App\Repositories\UserRepository;
use App\Repositories\WalletRepository;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
class AuthService
{
    public function __construct(
        private UserRepository $userRepo,
        private WalletRepository $walletRepo,
    ) {}

    public function register(RegisterUserDTO $dto): array
    {
        if (!in_array($dto->role, ['rider', 'driver'])) {
            abort(403, 'Unauthorized role registration.');
        }

        $user = $this->userRepo->create([
            'name' => $dto->name,
            'email' => $dto->email,
            'phone' => $dto->phone,
            'password' => Hash::make($dto->password),
            'gender' => $dto->gender,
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

        \App\Services\AuditLogService::log('register', $user->id, $dto->role, \App\Models\User::class, $user->id);

        return ['user' => $user, 'token' => $token];
    }

    public function login(LoginDTO $dto): array
    {
        // Phone keyboards capitalise the first letter and add a trailing space; match on trimmed, lower-case email
        $email = trim($dto->email);
        $user = $this->userRepo->findByEmail($email)
            ?? \App\Models\User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();

        if (!$user || !Hash::check($dto->password, $user->password)) {
            $actorId = $user ? $user->id : null;
            \App\Services\AuditLogService::log('login_failed', $actorId, null, null, null, null, ['email' => $dto->email]);
            abort(401, 'The provided credentials are incorrect.');
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        \App\Services\AuditLogService::log('login', $user->id, null, \App\Models\User::class, $user->id);

        return ['user' => $user, 'token' => $token];
    }

    public function logout(User $user): void
    {
        \App\Services\AuditLogService::log('logout', $user->id, null, \App\Models\User::class, $user->id);
        $token = $user->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }
    }

}
