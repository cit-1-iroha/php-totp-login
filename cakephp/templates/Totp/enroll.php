<?php
/**
 * 初回だけ表示する、QR コードの画面
 *
 * @var \Cake\View\View $this
 * @var string $qr
 * @var string $secret
 * @var string $error
 * @var int $lockedFor
 */
$this->assign('title', '2要素認証の設定');
?>
<h1>2要素認証の設定</h1>

<?php if ($lockedFor > 0): ?>
<p>番号を続けて間違えたため、<?= h((string)$lockedFor) ?> 秒ほど入力できません。時間をおいて、ID・パスワードの入力からやり直してください。</p>
<?php else: ?>
<?php if ($qr !== ''): ?>
<p>スマホの Google Authenticator でこの QR コードを読み取ってください。</p>
<p><img src="<?= h($qr) ?>" alt="2要素認証の QR コード" width="240" height="240"></p>
<p>読み取れない場合は、次の文字を手で入力してください。<br><code><?= h($secret) ?></code></p>
<?php else: ?>
<p>QR コードを作れなかったため、QR コードを表示できません。次の文字を Google Authenticator に手で入力してください。<br><code><?= h($secret) ?></code></p>
<?php endif; ?>

<?php if ($error !== ''): ?>
<p><?= h($error) ?></p>
<?php endif; ?>
<?= $this->Form->create(null) ?>
<?= $this->Form->control('code', [
    'label' => 'アプリに表示された6桁の番号',
    'type' => 'text',
    'inputmode' => 'numeric',
    'pattern' => '[0-9]{6}',
    'maxlength' => 6,
    'autocomplete' => 'one-time-code',
    'required' => true,
    'value' => '',
]) ?>
<?= $this->Form->button('設定してログイン') ?>
<?= $this->Form->end() ?>
<?php endif; ?>
