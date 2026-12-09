<?php

namespace App\Repositories\RefreshToken;

use App\Models\RefreshToken\RefreshToken;
use App\Repositories\Base\BaseRepository;
use Carbon\Carbon;

class RefreshTokenRepository extends BaseRepository implements RefreshTokenInterface
{
    public function model()
    {
        return RefreshToken::class;
    }

    public function findByToken(string $token)
    {
        return $this->model
            ->where('token', $token)
            ->where('is_revoked', false)
            ->first();
    }

    public function findByTokenForUpdate(string $token)
    {
        return $this->model
            ->newQuery()
            ->where('token', $token)
            ->lockForUpdate()
            ->first();
    }

    public function findActiveTokenForUser(int $userId, string $token)
    {
        return $this->model
            ->newQuery()
            ->where('user_id', $userId)
            ->where('token', $token)
            ->where('is_revoked', false)
            ->first();
    }

    public function revokeTokenForUser(int $userId, string $token)
    {
        return $this->model
            ->newQuery()
            ->where('user_id', $userId)
            ->where('token', $token)
            ->where('is_revoked', false)
            ->update(['is_revoked' => true, 'revoked_at' => Carbon::now()]);
    }

    public function revokeUserTokens(int $userId)
    {
        return $this->model
            ->newQuery()
            ->where('user_id', $userId)
            ->where('is_revoked', false)
            ->update(['is_revoked' => true, 'revoked_at' => Carbon::now()]);
    }

    public function revokeFamily(string $familyId): array
    {
        $accessTokenIds = $this->model
            ->newQuery()
            ->where('family_id', $familyId)
            ->whereNotNull('access_token_id')
            ->pluck('access_token_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->model
            ->newQuery()
            ->where('family_id', $familyId)
            ->where('is_revoked', false)
            ->update(['is_revoked' => true, 'revoked_at' => Carbon::now()]);

        return $accessTokenIds;
    }

    public function markRotated(int $id, int $replacedById)
    {
        return $this->model
            ->newQuery()
            ->where('id', $id)
            ->update([
                'is_revoked' => true,
                'revoked_at' => Carbon::now(),
                'last_used_at' => Carbon::now(),
                'replaced_by_id' => $replacedById,
            ]);
    }

    public function markAsUsed(int $id)
    {
        return $this->model
            ->newQuery()
            ->where('id', $id)
            ->update(['last_used_at' => Carbon::now()]);
    }

    public function deleteExpiredTokens()
    {
        return $this->model
            ->newQuery()
            ->where('expires_at', '<', Carbon::now())
            ->delete();
    }

    public function deleteUserExpiredTokens(int $userId)
    {
        return $this->model
            ->newQuery()
            ->where('user_id', $userId)
            ->where('expires_at', '<', Carbon::now())
            ->delete();
    }
}
