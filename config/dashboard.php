<?php

declare(strict_types=1);

/**
 * 管理者ダッシュボードの集計キャッシュの設定。
 * 全体 KPI と資格別修了率を別々のキーで保存し、受講状態が変わったときは両方を消す。
 */
return [
    'admin_kpi_cache_key' => 'dashboard:admin:kpi',
    'admin_completion_rate_cache_key' => 'dashboard:admin:completion-rate',

    // 保存時間(秒)。初期値は 5 分
    'admin_cache_ttl_seconds' => (int) env('DASHBOARD_ADMIN_CACHE_TTL_SECONDS', 300),
];
