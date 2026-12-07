<?php

declare(strict_types=1);

namespace App\UseCases\Avatar;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * アイコン画像の削除。未設定でもエラーにしない。
 */
final class DestroyAction
{
    public function __invoke(User $user): void
    {
        DB::transaction(function () use ($user) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $path = $locked->avatarStoragePath();

            $locked->update(['avatar_url' => null]);

            if ($path !== null) {
                DB::afterCommit(fn () => Storage::disk('public')->delete($path));
            }
        });
    }
}
