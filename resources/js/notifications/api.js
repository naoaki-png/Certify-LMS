/**
 * 通知 JSON API(/api/v1/notifications)の呼び出し。Sanctum の Cookie 認証を使う。
 *
 * - ログイン中かどうか: ブラウザが自動で送るセッション Cookie で判定される
 * - CSRF 対策: XSRF-TOKEN Cookie の値を読み、X-XSRF-TOKEN ヘッダーに付けて送る
 *   (別サイトのページはこの Cookie を読めないため、ヘッダーを付けられない)
 */

import { getJson } from '../utils/fetch-json';

const BASE_URL = '/api/v1/notifications';

function readXsrfToken() {
    const pair = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));

    return pair ? decodeURIComponent(pair.slice('XSRF-TOKEN='.length)) : null;
}

// Sanctum に XSRF-TOKEN Cookie を発行し直してもらう。
async function refreshXsrfToken() {
    await getJson('/sanctum/csrf-cookie');

    return readXsrfToken() ?? '';
}

function send(url, token) {
    return fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': token,
        },
        credentials: 'same-origin',
    });
}

async function post(url) {
    let response = await send(url, readXsrfToken() ?? (await refreshXsrfToken()));

    // 419 = トークンが古い。発行し直して 1 回だけ送り直す。
    if (response.status === 419) {
        response = await send(url, await refreshXsrfToken());
    }

    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }

    return response.json();
}

export const fetchNotifications = (tab) => getJson(`${BASE_URL}?tab=${encodeURIComponent(tab)}`);
export const markAsRead = (id) => post(`${BASE_URL}/${encodeURIComponent(id)}/read`);
export const markAllAsRead = () => post(`${BASE_URL}/read-all`);
