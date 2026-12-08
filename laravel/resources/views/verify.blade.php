<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>6桁の番号の確認</title>
</head>
<body>
<h1>6桁の番号の確認</h1>

@if ($broken ?? false)
<p>2要素認証の設定に問題があるため、ログインできません。管理者に再設定を依頼してください。</p>
@elseif ($lockedFor > 0)
<p>番号を続けて間違えたため、{{ $lockedFor }} 秒ほど入力できません。時間をおいて、ID・パスワードの入力からやり直してください。</p>
@else
@if ($error !== '')
<p>{{ $error }}</p>
@endif
<form method="post" action="{{ route('totp-login.verify') }}">
    @csrf
    <p>
        <label for="code">Google Authenticator に表示された6桁の番号</label><br>
        <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus>
    </p>
    <p><button type="submit">ログイン</button></p>
</form>
@endif
</body>
</html>
