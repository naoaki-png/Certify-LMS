<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
</head>
<body style="font-family: sans-serif; color: #1f2937; line-height: 1.7;">
    <p>{{ $name }} さん</p>
    <h1 style="font-size: 18px;">{{ $title }}</h1>
    <p>日時: {{ $scheduledAt }}<br>資格: {{ $certificationName }}</p>
    <p>相談内容:<br>{!! nl2br(e($topic)) !!}</p>
    @if ($meetingUrl)
        <p>面談URL(時間になったら参加してください):<br><a href="{{ $meetingUrl }}">{{ $meetingUrl }}</a></p>
    @endif
    <p><a href="{{ $url }}">面談の詳細を開く</a><br>{{ $url }}</p>
    <p>Certify LMS 運営チーム</p>
</body>
</html>
