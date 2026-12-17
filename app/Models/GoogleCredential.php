<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\GoogleCredentialFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * コーチの Google カレンダー連携情報(コーチ 1 人につき 1 件)。
 *
 * calendar_id はプライマリカレンダーの ID(= 連携した Google アカウントのメールアドレス)。
 * トークンは平文で保存する(暗号化はスコープ外。本番運用での暗号化は README を参照)。
 */
class GoogleCredential extends Model
{
    /** @use HasFactory<GoogleCredentialFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'user_id',
        'access_token',
        'refresh_token',
        'expires_at',
        'calendar_id',
        'connected_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** アクセストークンが期限切れ(または 1 分以内に切れる)か。 */
    public function accessTokenExpired(): bool
    {
        return $this->expires_at->lessThanOrEqualTo(now()->addMinute());
    }
}
