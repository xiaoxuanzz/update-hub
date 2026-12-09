<div class="auth-wrap">
  <div class="auth-box">
    <h2><span>Update</span>Hub</h2>
    <p class="sub">登录管理面板</p>
    <form id="loginForm" onsubmit="return doLogin(event)">
      <!-- Token 由 Csrf::token() 统一下发；layout.php 的 meta 用的是同一个值。 -->
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(\UpdateHub\Csrf::token()) ?>">
      <div class="form-group">
        <label>用户名</label>
        <input class="input" name="username" placeholder="请输入用户名" required autofocus autocomplete="username">
      </div>
      <div class="form-group">
        <label>密码</label>
        <input class="input" name="password" type="password" placeholder="请输入密码" required autocomplete="current-password">
      </div>
      <button class="btn primary full" type="submit">登录</button>
    </form>
  </div>
</div>
