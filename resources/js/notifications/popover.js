/**
 * ヘッダーのベルから開く通知ポップオーバー(受講生・コーチ)。
 *
 * - 開くたび・タブを切り替えるたびに、最新の通知を取得し直す
 * - 通知行を押すと、既読化に成功してから対応する画面へ移動する
 * - 既読化 API が返す未読件数で、ベルとタブのバッジを更新する
 */

import { fetchNotifications, markAllAsRead, markAsRead } from './api';

const EMPTY_TEXT = '通知はありません。';
const LOAD_ERROR_TEXT = '通知を取得できませんでした。時間をおいて再度お試しください。';
const READ_ERROR_TEXT = '既読にできませんでした。時間をおいて再度お試しください。';
const SCREEN_MARGIN = 8;

const badgeText = (count) => (count > 99 ? '99+' : String(count));

class NotificationPopover {
    constructor(root, trigger, panel) {
        const find = (name) => panel.querySelector(`[data-notification-popover-${name}]`);

        this.root = root;
        this.trigger = trigger;
        this.panel = panel;
        this.badge = root.querySelector('[data-notification-popover-badge]');
        this.tabs = [...panel.querySelectorAll('[data-notification-popover-tab]')];
        this.unreadCount = find('unread-count');
        this.markAllButton = find('mark-all');
        this.loading = find('loading');
        this.message = find('empty');
        this.items = find('items');
        this.rowTemplate = find('row-template');

        this.tab = 'all';
        this.isOpen = false;
        this.isSending = false;
        this.requestId = 0;

        this.bindEvents();
    }

    bindEvents() {
        this.trigger.addEventListener('click', () => (this.isOpen ? this.close() : this.open()));
        this.tabs.forEach((tab) => {
            tab.addEventListener('click', () => this.selectTab(tab.dataset.notificationPopoverTab));
        });
        this.markAllButton.addEventListener('click', () => this.readAll());

        // 他のドロップダウンはクリックの伝播を止めるため、キャプチャ段階で外側クリックを拾う。
        document.addEventListener('click', (event) => {
            if (this.isOpen && !this.root.contains(event.target)) {
                this.close();
            }
        }, true);
        this.root.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && this.isOpen) {
                this.close();
                this.trigger.focus();
            }
        });
    }

    open() {
        this.isOpen = true;
        this.trigger.setAttribute('aria-expanded', 'true');
        this.panel.classList.remove('hidden');
        this.panel.style.display = 'flex';
        this.panel.style.right = '';
        // 狭い画面ではベルの右端にそろえると左にはみ出すため、はみ出した分だけ右へずらす。
        // (ここで位置を測って表示を確定させないと、次の行のフェードインも効かない)
        const overflow = SCREEN_MARGIN - this.panel.getBoundingClientRect().left;
        if (overflow > 0) {
            this.panel.style.right = `${-overflow}px`;
        }
        this.panel.classList.remove('opacity-0', '-translate-y-1');
        this.selectTab('all');
    }

    close() {
        this.isOpen = false;
        this.requestId += 1;
        this.trigger.setAttribute('aria-expanded', 'false');
        this.panel.classList.add('hidden', 'opacity-0', '-translate-y-1');
        this.panel.style.display = 'none';
    }

    selectTab(name) {
        this.tab = name;
        this.tabs.forEach((tab) => {
            tab.setAttribute('aria-selected', String(tab.dataset.notificationPopoverTab === name));
        });

        return this.load();
    }

    async load() {
        // タブを続けて切り替えたとき、遅れて届いた古い応答で上書きしないための番号。
        this.requestId += 1;
        const requestId = this.requestId;

        this.items.replaceChildren();
        this.showMessage(null);
        this.loading.classList.remove('hidden');

        try {
            const { data, meta } = await fetchNotifications(this.tab);
            if (requestId !== this.requestId) return;

            this.items.replaceChildren(...data.map((notification) => this.buildRow(notification)));
            this.showMessage(data.length === 0 ? EMPTY_TEXT : null);
            this.setUnreadCount(meta.unread_count);
        } catch {
            if (requestId !== this.requestId) return;
            this.showMessage(LOAD_ERROR_TEXT);
        }

        this.loading.classList.add('hidden');
    }

    buildRow(notification) {
        const item = this.rowTemplate.content.firstElementChild.cloneNode(true);
        const find = (name) => item.querySelector(`[data-notification-popover-${name}]`);
        const row = find('row');

        row.href = notification.url;
        // 提供済みの行テンプレートは、この属性で未読の背景色を切り替える。
        row.setAttribute('aria-data-unread', String(notification.is_unread));
        find('row-dot').classList.toggle('invisible', !notification.is_unread);
        // 本文は利用者の入力を含むため、HTML として解釈しない。
        find('row-title').textContent = notification.title;
        find('row-message').textContent = notification.message;
        find('row-time').textContent = notification.created_at_label;

        row.addEventListener('click', (event) => {
            event.preventDefault();
            this.readAndGo(notification.id);
        });

        return item;
    }

    readAndGo(id) {
        return this.sendOnce(async () => {
            const { data, meta } = await markAsRead(id);
            this.setUnreadCount(meta.unread_count);
            window.location.assign(data.url);
        });
    }

    readAll() {
        return this.sendOnce(async () => {
            const { meta } = await markAllAsRead();
            this.setUnreadCount(meta.unread_count);
            await this.load();
        });
    }

    // 連打による二重送信を防ぐ。失敗したら移動せず、理由を表示する。
    async sendOnce(action) {
        if (this.isSending) return;
        this.isSending = true;

        try {
            await action();
        } catch {
            this.showMessage(READ_ERROR_TEXT);
        } finally {
            this.isSending = false;
        }
    }

    showMessage(text) {
        this.message.textContent = text ?? '';
        this.message.classList.toggle('hidden', text === null);
    }

    setUnreadCount(count) {
        this.badge.textContent = badgeText(count);
        this.badge.classList.toggle('hidden', count <= 0);
        this.unreadCount.textContent = badgeText(count);
        this.unreadCount.classList.toggle('hidden', count <= 0);
        this.trigger.setAttribute('aria-label', `通知 (${count} 件未読)`);
    }
}

export function initNotificationPopover() {
    const root = document.querySelector('[data-notification-popover-root]');
    const trigger = root?.querySelector('[data-notification-popover-trigger]');
    const panel = root?.querySelector('[data-notification-popover-panel]');
    if (!trigger || !panel) return;

    new NotificationPopover(root, trigger, panel);
}
