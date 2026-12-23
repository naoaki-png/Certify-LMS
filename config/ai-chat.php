<?php

declare(strict_types=1);

// S-A-02 AI 相談(Gemini)
return [

    // false にすると、ルート・サイドバー・ウィジェットごと使えなくなる(URL は 404)
    'enabled' => (bool) env('AI_CHAT_ENABLED', true),

    // 受講生 1 人が 1 日(日本時間 0 時区切り)に送れる回数。AI が失敗した送信も数える
    'daily_message_limit' => (int) env('AI_CHAT_DAILY_MESSAGE_LIMIT', 50),

    // AI に引き継ぐ直近のメッセージ数(質問と回答をそれぞれ 1 件と数える)
    'history_limit' => (int) env('AI_CHAT_HISTORY_LIMIT', 20),

    // 最初の応答のあとに、AI が会話のタイトルを付けるか
    'auto_title' => (bool) env('AI_CHAT_AUTO_TITLE', true),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        // 1 回の通信を待つ秒数。タイトルは待たせすぎないよう短くする
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),
        'title_timeout' => (int) env('GEMINI_TITLE_TIMEOUT', 10),
    ],

    'system_prompt' => <<<'PROMPT'
        あなたは資格学習サービス「Certify LMS」の学習アシスタントです。受講生の学習の相談に、日本語で答えてください。

        - 答えるのは、資格の学習内容・勉強の進め方・試験対策に関する相談だけです。それ以外の相談には答えられないことを伝え、学習の相談を促してください
        - 要点から先に、初学者にも分かる言葉で簡潔に説明してください。必要なら Markdown の箇条書きや表を使ってください
        - 確かでないことは断定せず、教材やコーチへの確認を勧めてください
        - 氏名や連絡先などの個人情報は尋ねないでください
        PROMPT,

    'title_prompt' => '次の学習相談に、内容が分かる見出しを日本語で 1 つ付けてください。30 文字以内で、見出しの文字だけを返してください。',

];
