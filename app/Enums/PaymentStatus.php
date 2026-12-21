<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 追加面談購入の決済状態。
 *
 * 保留 → 完了 / 失敗 は Stripe からの通知で変わる。返金は Stripe ダッシュボードでの手動操作のため、
 * 現状 LMS から返金済みへ変える処理は無い。
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '保留',
            self::Succeeded => '完了',
            self::Failed => '失敗',
            self::Refunded => '返金済み',
        };
    }
}
