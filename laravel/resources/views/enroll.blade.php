<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>2要素認証の設定</title>
</head>
<body>
<h1>2要素認証の設定</h1>

@if ($lockedFor > 0)
<p>番号を続けて間違えたため、{{ $lockedFor }} 秒ほど入力できません。時間をおいて、ID・パスワードの入力からやり直してください。</p>
@else
@if ($qr !== '')
<p>スマホの Google Authenticator でこの QR コードを読み取ってください。</p>
<p><img src="{{ $qr }}" alt="2要素認証の QR コード" width="240" height="240"></p>
<p>読み取れない場合は、次の文字を手で入力してください。<br><code>{{ $secret }}</code></p>
@else
<p>QR コードを作れなかったため、QR コードを表示できません。次の文字を Google Authenticator に手で入力してください。<br><code>{{ $secret }}</code></p>
@endif

@if ($error !== '')
<p>{{ $error }}</p>
@endif
<form method="post" action="{{ route('totp-login.enroll') }}">
    @csrf
    <p>
        <label for="code">アプリに表示された6桁の番号</label><br>
        <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
    </p>
    <p><button type="submit">設定してログイン</button></p>
</form>
@endif
</body>
</html>
