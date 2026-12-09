<div class="auth-wrap">
  <div class="auth-box">
    <h2><span>Update</span>Hub</h2>
    <p class="sub">首次使用，请创建管理员账号</p>
    <form id="setupForm" onsubmit="return doSetup(event)">
      <div class="form-group">
        <label>用户名</label>
        <input class="input" name="username" placeholder="请输入用户名" required autofocus>
      </div>
      <div class="form-group">
        <label>密码</label>
        <input class="input" name="password" type="password" placeholder="至少8位字符" required minlength="8">
      </div>
      <button class="btn primary full" type="submit">初始化系统</button>
    </form>
  </div>
</div>
