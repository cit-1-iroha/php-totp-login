<?php
/**
 * 2回目以降に表示する、6桁の番号の画面
 *
 * @var \Cake\View\View $this
 * @var string $error
 * @var int $lockedFor
 * @var bool $broken
 */
$this->assign('title', '6桁の番号の確認');
?>
<h1>6桁の番号の確認</h1>

<?php if ($broken): ?>
<p>2要素認証の設定に問題があるため、ログインできません。管理者に再設定を依頼してください。</p>
<?php elseif ($lockedFor > 0): ?>
<p>番号を続けて間違えたため、<?= h((string)$lockedFor) ?> 秒ほど入力できません。時間をおいて、ID・パスワードの入力からやり直してください。</p>
<?php else: ?>
<?php if ($error !== ''): ?>
<p><?= h($error) ?></p>
<?php endif; ?>
<?= $this->Form->create(null) ?>
<?= $this->Form->control('code', [
    'label' => 'Google Authenticator に表示された6桁の番号',
    'type' => 'text',
    'inputmode' => 'numeric',
    'pattern' => '[0-9]{6}',
    'maxlength' => 6,
    'autocomplete' => 'one-time-code',
    'required' => true,
    'autofocus' => true,
    'value' => '',
]) ?>
<?= $this->Form->button('ログイン') ?>
<?= $this->Form->end() ?>
<?php endif; ?>
