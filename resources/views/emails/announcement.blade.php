<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
</head>
<body style="font-family: sans-serif; color: #1f2937; line-height: 1.7;">
    <p>{{ $name }} さん</p>
    <h1 style="font-size: 18px;">{{ $title }}</h1>
    <p>{!! nl2br(e($body)) !!}</p>
    <p><a href="{{ $url }}">お知らせを画面で開く</a><br>{{ $url }}</p>
    <p>Certify LMS 運営チーム</p>
</body>
</html>
