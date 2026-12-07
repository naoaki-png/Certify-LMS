<?php

declare(strict_types=1);

namespace App\UseCases\Avatar;

use App\Exceptions\Profile\AvatarStorageException;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * アイコン画像のアップロード。`avatars/{ulid}.{ext}` で public disk に保存し、公開 URL を users.avatar_url に持つ。
 * 差し替え前のファイルは DB の更新が確定してから削除する。更新に失敗した場合は、保存した新しいファイルを消す。
 */
final class StoreAction
{
    /**
     * @throws AvatarStorageException
     */
    public function __invoke(User $user, UploadedFile $file): void
    {
        // 拡張子はファイル名ではなく中身から決める
        $path = Storage::disk('public')->putFileAs('avatars', $file, Str::ulid().'.'.$file->extension());

        if ($path === false) {
            throw new AvatarStorageException;
        }

        try {
            DB::transaction(function () use ($user, $path) {
                // 同時に差し替えても古いファイルが残らないよう、行をロックして現在の値を読む
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                $oldPath = $locked->avatarStoragePath();

                $locked->update(['avatar_url' => Storage::disk('public')->url($path)]);

                if ($oldPath !== null) {
                    DB::afterCommit(fn () => Storage::disk('public')->delete($oldPath));
                }
            });
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path);

            throw $e;
        }
    }
}
