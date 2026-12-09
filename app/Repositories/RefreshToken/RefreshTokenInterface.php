<?php

namespace App\Repositories\RefreshToken;

use App\Repositories\Base\BaseInterface;

interface RefreshTokenInterface extends BaseInterface
{
    public function findByToken(string $token);

    /**
     * Tìm token theo hash (kể cả token đã bị thu hồi) và khóa dòng để xoay vòng an toàn.
     */
    public function findByTokenForUpdate(string $token);

    public function findActiveTokenForUser(int $userId, string $token);

    public function revokeTokenForUser(int $userId, string $token);

    public function revokeUserTokens(int $userId);

    /**
     * Thu hồi toàn bộ token cùng family, trả về danh sách access_token_id liên quan.
     *
     * @return array<int, int>
     */
    public function revokeFamily(string $familyId): array;

    public function markRotated(int $id, int $replacedById);

    public function markAsUsed(int $id);

    public function deleteExpiredTokens();

    public function deleteUserExpiredTokens(int $userId);
}
