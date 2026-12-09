<?php

namespace App\Services\User;

use App\Models\RefreshToken\RefreshToken;
use App\Models\Role\Role;
use App\Repositories\RefreshToken\RefreshTokenInterface;
use App\Repositories\User\UserInterface;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use RuntimeException;

class UserAuthService
{
    protected $userRepository;

    protected $refreshTokenRepository;

    protected $userAvatarService;

    const ACCESS_TOKEN_EXPIRATION = 15; // minutes

    const REFRESH_TOKEN_EXPIRATION = 7; // days

    public function __construct(
        UserInterface $userRepository,
        RefreshTokenInterface $refreshTokenRepository,
        UserAvatarService $userAvatarService
    ) {
        $this->userRepository = $userRepository;
        $this->refreshTokenRepository = $refreshTokenRepository;
        $this->userAvatarService = $userAvatarService;
    }

    public function login(array $credentials, array $deviceInfo = [])
    {
        $email = $credentials['email'];
        $user = $this->userRepository->findByEmail($email);

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid credentials'],
            ]);
        }

        $this->refreshTokenRepository->deleteUserExpiredTokens($user->id);

        $accessToken = $this->createAccessToken($user);

        // Mỗi lần đăng nhập mở một "family" mới; các lần refresh sau đều nằm trong family này.
        $refreshToken = $this->createRefreshToken(
            $user,
            (string) Str::uuid(),
            $accessToken->accessToken->id,
            $deviceInfo
        );

        return [
            'user' => $user,
            'access_token' => $accessToken->plainTextToken,
            'refresh_token' => $refreshToken->token,
            'token_type' => 'Bearer',
            'access_token_expires_in' => self::ACCESS_TOKEN_EXPIRATION * 60,
            'refresh_token_expires_in' => self::REFRESH_TOKEN_EXPIRATION * 24 * 60 * 60,
        ];
    }

    public function register(array $data)
    {
        $basicUserRoleId = Role::getBasicUserRoleID();

        if (! $basicUserRoleId) {
            throw new RuntimeException('Basic user role does not exist. Run RoleSeeder first.');
        }

        unset($data['password_confirmation']);

        $data['password'] = Hash::make($data['password']);
        $data['status'] = 1;
        $data['is_super_admin'] = false;

        return DB::transaction(function () use ($data, $basicUserRoleId) {
            $user = $this->userRepository->create($data);
            $user->roles()->sync([$basicUserRoleId]);

            return $user->load('roles');
        });
    }

    /**
     * Refresh token rotation:
     * - Mỗi refresh token chỉ dùng được đúng một lần; dùng xong bị thu hồi và thay bằng token mới.
     * - Access token cũ đi kèm bị xóa, access token mới được cấp.
     * - Nếu một token ĐÃ bị thu hồi lại được gửi lên (reuse), coi như token đã bị đánh cắp:
     *   thu hồi toàn bộ family và access token liên quan, buộc đăng nhập lại.
     */
    public function refresh(string $refreshTokenString, array $deviceInfo = [])
    {
        $hashedToken = hash('sha256', $refreshTokenString);

        // Không throw bên trong transaction, nếu không việc thu hồi family khi phát hiện reuse sẽ bị rollback.
        $result = DB::transaction(function () use ($hashedToken, $deviceInfo) {
            $current = $this->refreshTokenRepository->findByTokenForUpdate($hashedToken);

            if (! $current) {
                return null;
            }

            if ($current->is_revoked) {
                $this->revokeFamilyOf($current);

                Log::warning('Refresh token reuse detected; token family revoked.', [
                    'user_id' => $current->user_id,
                    'family_id' => $current->family_id,
                    'refresh_token_id' => $current->id,
                    'ip_address' => $deviceInfo['ip_address'] ?? null,
                ]);

                return null;
            }

            if ($current->isExpired() || ! $current->user) {
                return null;
            }

            $user = $current->user;
            $familyId = $current->family_id ?? (string) Str::uuid();

            if ($current->access_token_id) {
                $user->tokens()->whereKey($current->access_token_id)->delete();
            }

            $accessToken = $this->createAccessToken($user);
            $newRefreshToken = $this->createRefreshToken(
                $user,
                $familyId,
                $accessToken->accessToken->id,
                [
                    'device_name' => $current->device_name,
                    'ip_address' => $deviceInfo['ip_address'] ?? $current->ip_address,
                    'user_agent' => $deviceInfo['user_agent'] ?? $current->user_agent,
                ]
            );

            $this->refreshTokenRepository->markRotated($current->id, $newRefreshToken->id);

            return [
                'user' => $user,
                'access_token' => $accessToken->plainTextToken,
                'refresh_token' => $newRefreshToken->token,
            ];
        });

        if ($result === null) {
            throw ValidationException::withMessages([
                'refresh_token' => ['Invalid or expired refresh token'],
            ]);
        }

        return [
            ...$result,
            'token_type' => 'Bearer',
            'access_token_expires_in' => self::ACCESS_TOKEN_EXPIRATION * 60,
            'refresh_token_expires_in' => self::REFRESH_TOKEN_EXPIRATION * 24 * 60 * 60,
        ];
    }

    public function logout($user, $refreshTokenString = null)
    {
        $user->currentAccessToken()?->delete();

        if ($refreshTokenString) {
            $this->revokeSession($user, $refreshTokenString);
        }

        return true;
    }

    public function logoutFromDevice($user, string $refreshTokenString)
    {
        $this->revokeSession($user, $refreshTokenString);

        return true;
    }

    public function logoutFromAllDevices($user)
    {
        $user->tokens()->delete();
        $this->refreshTokenRepository->revokeUserTokens($user->id);

        return true;
    }

    public function update($user, $data)
    {
        $avatar = $data['avatar'] ?? null;
        unset($data['avatar'], $data['password_confirmation']);

        if (isset($data['password']) && ! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        if ($avatar instanceof UploadedFile) {
            $data['avatar'] = $this->userAvatarService->store($user, $avatar);
        }

        return $this->userRepository->edit($user, $data);
    }

    /**
     * Thu hồi phiên (family) chứa refresh token này cùng các access token đi kèm.
     */
    protected function revokeSession($user, string $refreshTokenString): void
    {
        $hashedToken = hash('sha256', $refreshTokenString);
        $refreshToken = $this->refreshTokenRepository->findActiveTokenForUser($user->id, $hashedToken);

        if (! $refreshToken) {
            return;
        }

        $this->revokeFamilyOf($refreshToken);
    }

    protected function revokeFamilyOf(RefreshToken $refreshToken): void
    {
        $user = $refreshToken->user;

        // Token cũ (trước khi có rotation) không có family_id: thu hồi mọi phiên của user cho chắc.
        if (! $refreshToken->family_id) {
            $this->refreshTokenRepository->revokeUserTokens($refreshToken->user_id);
            $user?->tokens()->delete();

            return;
        }

        $accessTokenIds = $this->refreshTokenRepository->revokeFamily($refreshToken->family_id);

        if ($user && ! empty($accessTokenIds)) {
            $user->tokens()->whereIn('id', $accessTokenIds)->delete();
        }
    }

    protected function createAccessToken($user): NewAccessToken
    {
        return $user->createToken(
            'access_token',
            ['*'],
            now()->addMinutes(self::ACCESS_TOKEN_EXPIRATION)
        );
    }

    protected function createRefreshToken($user, string $familyId, ?int $accessTokenId, array $deviceInfo = [])
    {
        $token = Str::random(128);
        $hashedToken = hash('sha256', $token);

        $refreshToken = $this->refreshTokenRepository->create([
            'user_id' => $user->id,
            'family_id' => $familyId,
            'access_token_id' => $accessTokenId,
            'token' => $hashedToken,
            'expires_at' => Carbon::now()->addDays(self::REFRESH_TOKEN_EXPIRATION),
            'device_name' => $deviceInfo['device_name'] ?? null,
            'ip_address' => $deviceInfo['ip_address'] ?? null,
            'user_agent' => $deviceInfo['user_agent'] ?? null,
        ]);

        $refreshToken->token = $token;

        return $refreshToken;
    }
}
