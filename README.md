# Certify LMS

マルチ資格対応の資格学習プラットフォームです。受講生は資格ごとの教材で学習し、演習問題・模擬試験で理解度を確かめながら、コーチの面談サポートを受けて資格取得を目指せます。

> プロジェクト構造・ドメインモデル・コードの読み進め方は [ONBOARDING.md](./ONBOARDING.md) を参照してください。

## 主な機能

| ロール | 機能 |
|---|---|
| 受講生（student） | 教材閲覧 / 演習問題・苦手分野ドリル / 模擬試験（分野別ヒートマップ・合格可能性スコア）/ 面談予約・追加面談の購入 / チャット / 質問掲示板 / AI 相談 / 個人学習目標 / 学習時間・進捗・ストリーク管理 / 通知（アプリ内・メール）/ 修了証 PDF のダウンロード |
| コーチ（coach） | 教材・演習問題・模試の管理 / 担当受講生の進捗フォロー・受講生メモ / 面談対応・面談メモ / Google カレンダー連携 / チャット / 質問掲示板への回答 / 通知（アプリ内・メール）|
| 管理者（admin） | ユーザー招待・管理 / 資格・資格分類マスタ管理 / 資格へのコーチ割当 / プラン・面談パックの管理 / 面談回数の付与 / お知らせ配信 / 受講生メモ / 質問掲示板の管理 / 全体ダッシュボード |

## 動作環境

- Docker Desktop / Docker Compose
- 開発環境は Laravel Sail で構築します（PHP コンテナ・MySQL・Mailpit・phpMyAdmin を起動）

## 環境構築手順

### 1. リポジトリの clone

```bash
git clone <このリポジトリの URL>
cd <リポジトリ名>
```

### 2. 環境変数ファイルの作成

```bash
cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 3. 依存パッケージのインストール（初回のみ）

`vendor/` がまだ無いため、初回のみ Docker 経由で Composer を実行します。

```bash
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 4. Sail エイリアスの設定（推奨）

```bash
alias sail='./vendor/bin/sail'
```

以降のコマンドはこのエイリアス前提で記載します（未設定の場合は `./vendor/bin/sail` に読み替えてください）。

### 5. コンテナの起動

```bash
sail up -d
```

### 6. アプリケーションの初期化

```bash
sail artisan key:generate
sail artisan storage:link
sail artisan migrate:fresh --seed
```

`storage:link` は教材画像・プロフィール画像の配信に必要です。`migrate:fresh --seed` でテーブル作成とデモデータ投入が行われます（いつでも再実行してデータを初期状態に戻せます）。

### 7. フロントエンドのビルド

```bash
sail npm install
sail npm run build
```

Blade / CSS / JS を編集しながら開発する場合は、`build` の代わりに `sail npm run dev` を起動したままにしてください（Vite のホットリロードが効きます）。

### 8. 動作確認

http://localhost:8000 にアクセスし、下記の[ログインアカウント](#ログインアカウント)でログインできればセットアップ完了です。

## 開発環境 URL

| 用途 | URL |
|---|---|
| アプリケーション | http://localhost:8000 |
| phpMyAdmin（DB 確認） | http://localhost:8080 |
| Mailpit（メール確認） | http://localhost:8025 |

アプリケーションが送信するメール（招待メールなど）はすべて Mailpit に届きます。実際のメールは送信されません。

## ログインアカウント

`migrate:fresh --seed` 後、以下の固定アカウントが使えます（パスワードはすべて `password`）。

| ロール | メールアドレス | 備考 |
|---|---|---|
| 管理者 | admin@certify-lms.test | 全機能にアクセス可能 |
| コーチ | coach@certify-lms.test | IT 系資格の担当 |
| コーチ | coach2@certify-lms.test | ビジネス系資格の担当 |
| 受講生 | student@certify-lms.test | 受講中の資格・学習履歴・面談などのデモデータ付き |

このほか、ライフサイクル（招待中 / 受講中 / 卒業 / 退会）を網羅したデモユーザーが投入されます。

> 本サービスは**招待制**です。公開の会員登録画面はありません。新規ユーザーを作るには、管理者でログイン → ユーザー管理から招待 → Mailpit で招待メールの URL を開く → オンボーディング登録、という流れになります。

## キュー（通知・メールの非同期送信）

アプリ内通知・通知メール・招待メールは、操作の確定後にキュー（`jobs` テーブル）へ積み、worker が順に送ります。
`.env` が `QUEUE_CONNECTION=database` のとき、**worker を起動していないと通知もメールも届きません**。

### worker の起動

```bash
sail artisan queue:work
```

起動したターミナルは開いたままにしてください（止めるときは `Ctrl + C`）。
コードを変更したときは、worker を再起動しないと新しいコードで動きません。

```bash
sail artisan queue:restart    # 処理中のジョブが終わったら、worker を止める（その後、再度 queue:work で起動）
```

### 失敗したときの動き

- 一時的な失敗は、待ち時間を延ばしながら自動で再試行します（最初の 1 回 + 再試行 3 回。間隔は 10 秒 → 60 秒 → 300 秒）
- 4 回とも失敗した送信は、失敗ジョブとして `failed_jobs` テーブルに記録されます
- アプリ内通知の作成に成功してメールだけ失敗した場合、再試行ではメールだけを送り直します
- 送信の結果は、channel（`database` / `mail`）ごとに `storage/logs/laravel.log` へ残ります（`notification.sent` / `notification.failed`）

### 失敗ジョブの確認と再投入

```bash
sail artisan queue:failed               # 失敗ジョブの一覧（ID・失敗日時・例外）
sail artisan queue:retry <ID>           # 1 件だけ再投入
sail artisan queue:retry all            # すべて再投入
sail artisan queue:forget <ID>          # 再投入せずに 1 件削除
```

再投入したジョブも、worker が起動していないと処理されません。

## 定期実行（スケジューラー）

面談リマインダーなど、決まった時刻に動く処理があります。**スケジューラーを起動していないと、どれも自動では動きません**。

```bash
sail artisan schedule:work
```

起動したターミナルは開いたままにしてください（止めるときは `Ctrl + C`）。リマインダーを届けるには、[worker](#worker-の起動) も別のターミナルで起動しておきます。

| 時刻 | コマンド | 内容 |
|---|---|---|
| 毎日 00:00 | `enrollments:fail-expired` | 目標受験日を過ぎた受講登録を「学習中止」にする |
| 毎日 00:30 | `invitations:expire` | 有効期限の切れた招待を無効にする |
| 毎日 00:45 | `users:graduate-expired` | プランの期間が終わった受講生を「卒業」にする |
| 毎日 01:00 | `learning:close-stale-sessions` | 開いたままの学習セッションを閉じる |
| 15 分ごと | `meetings:auto-complete` | 終了時刻を過ぎた面談を「完了」にする |
| 毎日 18:00 | `notifications:send-meeting-reminders --window=eve` | 翌日の面談のリマインダーを送る |
| 5 分ごと | `notifications:send-meeting-reminders --window=one_hour_before` | 約 1 時間後に始まる面談のリマインダーを送る |

時刻を待たずに確かめたいときは、コマンドを直接実行します。

```bash
sail artisan schedule:list                                          # 登録されている処理と、次に動く時刻
sail artisan notifications:send-meeting-reminders --window=eve      # 例: 前日のリマインダーを今すぐ送る
```

## Google カレンダー連携(面談予約)

コーチは面談設定タブから自分の Google アカウントを連携できます。連携すると、Google カレンダーに予定がある時刻は予約画面の空き枠から外れ、面談の予約・キャンセルに合わせてコーチのカレンダーへ予定が登録・削除されます。

### 開発環境(既定): Fake で動かす

`.env` が `GOOGLE_CALENDAR_FAKE=true` のとき、Google には接続しません。

- 「Googleカレンダーと連携する」を押すと、同意画面を飛ばしてそのまま連携済みになります
- 連携済みのコーチは、毎日 19:00〜20:00 が Google の予定で埋まっている扱いになります
- 初期データでは、コーチ太郎(`coach@certify-lms.test`)が連携済み、コーチ花子(`coach2@certify-lms.test`)が未連携です

### 本物の Google に接続する

1. Google Cloud Console でプロジェクトを作り、Google Calendar API を有効にする
2. OAuth 同意画面を設定し、スコープ `https://www.googleapis.com/auth/calendar.events` を追加する(テストユーザーに自分のアカウントを登録)
3. 認証情報で「OAuth クライアント ID(ウェブアプリケーション)」を作り、承認済みのリダイレクト URI に `http://localhost:8000/settings/google-calendar/callback` を登録する
4. `.env` に `GOOGLE_CALENDAR_CLIENT_ID` / `GOOGLE_CALENDAR_CLIENT_SECRET` を設定し、`GOOGLE_CALENDAR_FAKE=false` にする(`sail artisan config:clear`)

### 通信に失敗したときの動き

- Google との通信に失敗しても、空き枠の表示・予約・キャンセルは止まりません。そのコーチは未連携と同じ空き判定になり、失敗は `storage/logs/laravel.log` に残ります
- アクセストークンの期限切れは、更新してから 1 回だけ再試行します。それ以外の失敗は再試行しません(タイムアウトは `GOOGLE_CALENDAR_TIMEOUT` 秒)
- トークンの更新を Google が拒否した(連携の取り消しなど)ときは、連携情報を削除してコーチに再連携を促す通知を送ります

### 本番運用での注意

連携情報(`google_credentials` のアクセストークン・リフレッシュトークン)は、**暗号化せずに保存しています**。本番で運用する場合は、Eloquent の `encrypted` cast などで暗号化して保存してください(`APP_KEY` の管理とローテーションの手順もあわせて決めてください)。

## Stripe 連携(追加面談の購入)

受講生は「追加面談の購入」から面談パックを選び、Stripe の決済画面で支払います。LMS はカード情報を受け取りません。
残面談回数は、Stripe からの通知(`POST /webhooks/stripe`)を受け取ったときに加算します。**完了画面を開いただけでは増えません**。

### 準備

1. Stripe のアカウントを作り、**テスト環境**のシークレットキー(`sk_test_…`)を `.env` の `STRIPE_SECRET` に設定する
2. [Stripe CLI](https://docs.stripe.com/stripe-cli) を入れ、`stripe login` で同じテスト環境につなぐ

### 通知の受信を試す

1. 通知をローカルへ転送する(ターミナルは開いたままにする)

   ```bash
   stripe listen \
     --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired \
     --forward-to localhost:8000/webhooks/stripe
   ```

2. 表示された署名用のシークレット(`whsec_…`)を `.env` の `STRIPE_WEBHOOK_SECRET` に設定する
3. 受講生でログインし、`/meeting-quota/checkout` でパックを選ぶ
4. テストカード `4242 4242 4242 4242`(有効期限は未来の年月、CVC は任意の 3 桁)で支払う
5. 面談回数履歴に「購入」が追加され、残面談回数が増えることを確認する

同じ通知をもう一度送っても、回数は増えません。

```bash
stripe events resend <evt_ で始まる ID>
```

### 通知ごとの動き

| 通知 | 動き |
|---|---|
| `checkout.session.completed`(支払い済み)/ `checkout.session.async_payment_succeeded` | 購入記録を完了にし、残面談回数を加算する |
| `checkout.session.async_payment_failed` / `checkout.session.expired` | 購入記録を失敗にする(回数は変わらない) |
| 上記以外 | 何もせず 200 を返す |

署名が不正なら 400、処理に失敗したときは 500 を返し、Stripe の再送に任せます。

## AI 相談(Gemini)

受講中の受講生は、全画面の右下のボタンと「AI 相談」の画面から、Gemini に学習の相談ができます。

### 準備

1. [Google AI Studio](https://aistudio.google.com/apikey) で API キーを作る
2. `.env` の `GEMINI_API_KEY` に設定する

キーが未設定でも画面は開けます。質問を送ると「AI 相談は現在利用できません。」と表示します。

### 設定

| 環境変数 | 既定 | 内容 |
|---|---|---|
| `AI_CHAT_ENABLED` | `true` | `false` でサイドバーとウィジェットを隠し、URL は 404 にする |
| `AI_CHAT_DAILY_MESSAGE_LIMIT` | `50` | 1 人が 1 日に送れる回数。日本時間 0 時で区切り、AI が失敗した送信も数える |
| `AI_CHAT_HISTORY_LIMIT` | `20` | AI に引き継ぐ直近のメッセージ数 |
| `AI_CHAT_AUTO_TITLE` | `true` | 最初の応答のあとに、AI がタイトルを付ける(送信回数には数えない) |
| `GEMINI_MODEL` | `gemini-3.5-flash-lite` | 使用するモデル |
| `GEMINI_TIMEOUT` / `GEMINI_TITLE_TIMEOUT` | `30` / `10` | 応答 / タイトルの 1 回の通信を待つ秒数 |

システムプロンプトは `config/ai-chat.php` にあります。設定をキャッシュしている環境では、変更後に `sail artisan optimize:clear` を実行してください。

### 通信に失敗したときの動き

- Gemini の 5xx だけ、最大 2 回まで再試行します。429 とタイムアウトは再試行しません
- 失敗しても質問は履歴に残ります。もう一度送ると、新しい質問として扱います
- 失敗の理由は `storage/logs/ai-chat-*.log` に残ります。モデル名・トークン数・応答時間は `ai_chat_messages` に記録し、受講生には表示しません

## 通知 API(Sanctum の Cookie 認証)

ヘッダーのベルから開く通知ポップオーバーは、`/api/v1/notifications` の JSON API を使います。トークンは発行せず、画面のログインで使うセッション Cookie で認証します。

- 認証: `SANCTUM_STATEFUL_DOMAINS` に載っているドメインの画面からのリクエストだけ、Cookie で認証します。載っていない画面からは 401 になります
- CSRF 対策: 書き込み(POST)には、`XSRF-TOKEN` Cookie の値を `X-XSRF-TOKEN` ヘッダーに付けて送ります。Cookie が無いときは `GET /sanctum/csrf-cookie` で発行します。トークンが無い・違うときは 419 になります
- 画面と API を別のオリジンに分ける場合は、`SANCTUM_STATEFUL_DOMAINS` と `CORS_ALLOWED_ORIGINS` に画面側のドメインを追加し、`SESSION_DOMAIN` を両方で共有できる親ドメインにします

## テスト

```bash
sail artisan test                  # 全テスト実行
sail artisan test --filter=Xxx    # クラス名・メソッド名で絞り込み
sail artisan test --group=external          # 外部 API 連携（Google カレンダー / Gemini / Stripe）のテストだけ
sail artisan test --exclude-group=external  # 外部 API 連携のテストを除く
```

テストは外部 API に接続しないため、API キーは不要です。モックしていない外部通信が起きると、そのテストは失敗します（`tests/Support/BlocksExternalRequests.php`）。
外部 API を使うテストを追加するときは、次の方法でモックし、クラスに `#[Group('external')]` を付けてください。

| 連携 | モックの方法 |
|---|---|
| Google カレンダー | 通信そのものは、SDK に渡す HTTP クライアントを差し替える。使う側は `GoogleCalendarClientContract` を差し替える |
| Gemini | 通信そのものは `Http::fake()`。使う側は `GeminiClientContract` を差し替える |
| Stripe | 通知の受信は、`SignsStripeWebhooks` で署名を付けて送る。決済画面の作成は `StripeCheckoutClientContract` を差し替える |

## コード整形

Laravel Pint を使用しています。コミット前に実行してください。

```bash
sail bin pint --dirty    # 変更ファイルのみ整形
sail bin pint --test     # 整形漏れの確認（CI 相当のチェック）
```

## 使用技術

- PHP 8.5 / Laravel 10
- MySQL 8.4
- Laravel Fortify（認証）/ Laravel Sanctum（API 認証）
- Blade + Tailwind CSS + Vite（JavaScript は素の JS、フレームワーク不使用）
- PHPUnit / Laravel Pint
- league/commonmark（教材本文の Markdown レンダリング）
- Pusher（チャットのリアルタイム配信）
- Docker（Laravel Sail）

## 環境変数

`.env.example` をコピーするだけで、追加面談の購入（Stripe のキーが必要）と AI 相談（Gemini のキーが必要）を除くすべての機能がローカルで動作します（メールは Mailpit に配信されます）。

- `QUEUE_CONNECTION` — 既定は `database`。通知・メールは worker が送ります（[キュー](#キュー通知メールの非同期送信)）。`sync` にすると、操作したその場で送ります（worker は不要）
- `DASHBOARD_ADMIN_CACHE_TTL_SECONDS` — 管理者ダッシュボードの集計を保存しておく秒数。既定は `300`（5 分）です
- `GOOGLE_CALENDAR_*` — Google カレンダー連携に使用します。既定の `GOOGLE_CALENDAR_FAKE=true` では Google に接続しません([Google カレンダー連携](#google-カレンダー連携面談予約))
- `STRIPE_SECRET` / `STRIPE_WEBHOOK_SECRET` — 追加面談の購入に使用します。未設定では決済画面へ進めません([Stripe 連携](#stripe-連携追加面談の購入))
- `AI_CHAT_*` / `GEMINI_*` — AI 相談に使用します。`GEMINI_API_KEY` が未設定では回答を受け取れません([AI 相談](#ai-相談gemini))
- `SANCTUM_STATEFUL_DOMAINS` — Cookie 認証で API を使える画面のドメイン。アプリの URL やポートを変えたら、合わせて変更します([通知 API](#通知-apisanctum-の-cookie-認証))
- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。
