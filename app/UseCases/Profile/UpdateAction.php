<?php

declare(strict_types=1);

namespace App\UseCases\Profile;

use App\Models\User;

/**
 * プロフィール更新。渡された検証済みの項目だけを書き換える。
 */
final class UpdateAction
{
    /**
     * @param array{name: string, bio?: ?string, meeting_url?: ?string} $validated
     */
    public function __invoke(User $user, array $validated): void
    {
        $user->update($validated);
    }
}
