<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\AiChatConversationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 受講生と AI の会話。教材から始めた会話は `section_id` を持ち、同じ教材の会話は 1 人 1 つにする。
 *
 * `is_title_provisional` が true の間は暫定タイトル。AI が付け直すか、受講生が編集すると false になる。
 *
 * 関連: User(会話の持ち主) / Enrollment(相談の対象の受講登録) / Section(相談を始めた教材) / AiChatMessage
 */
class AiChatConversation extends Model
{
    /** @use HasFactory<AiChatConversationFactory> */
    use HasFactory, HasUlids;

    public const INITIAL_TITLE = '新しい相談';

    protected $fillable = [
        'user_id',
        'enrollment_id',
        'section_id',
        'title',
        'is_title_provisional',
        'last_message_at',
    ];

    protected $casts = [
        'is_title_provisional' => 'boolean',
        'last_message_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * 古い順。同じ秒に作られた質問と回答は、作成順に増える ID で並べる。
     *
     * @return HasMany<AiChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class)->orderBy('created_at')->orderBy('id');
    }
}
