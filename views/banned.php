<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>IP 已被封禁</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;display:flex;height:100vh;align-items:center;justify-content:center;background:linear-gradient(135deg,#1a0a0a 0%,#2d0a0a 50%,#1a0a0a 100%);color:#eee;padding:20px}
.container{text-align:center;max-width:440px;padding:40px 24px;border:1px solid rgba(233,69,96,.15);border-radius:12px;background:rgba(0,0,0,.3)}
.icon{font-size:72px;margin-bottom:12px;line-height:1}
h1{font-size:clamp(1.5rem,5vw,2rem);margin-bottom:8px;color:#e94560;letter-spacing:1px}
p{color:#a0a0a0;line-height:1.7;margin-bottom:20px;font-size:.9rem}
.badge{display:inline-block;background:rgba(233,69,96,.15);color:#e94560;padding:5px 16px;border-radius:4px;font-size:.8rem;border:1px solid rgba(233,69,96,.3);font-weight:500}
.detail{margin-top:20px;padding:12px;background:rgba(233,69,96,.05);border-radius:6px;font-size:.78rem;color:#888;line-height:1.8}
.detail strong{color:#e94560}
.footer{margin-top:24px;font-size:.72rem;color:#555;letter-spacing:.5px}
</style>
</head>
<body>
<div class="container">
  <h1>访问已被阻止</h1>
  <p>此 IP 因异常活动触发安全策略，已被系统封禁。<br>封禁期间所有访问请求均被拒绝。</p>
  <div class="badge">自动封禁 · 24小时后自动解封</div>
  <div class="detail">
    <strong>原因</strong>：短时间内多次触发安全限制<br>
    <strong>时长</strong>：24 小时<br>
    <strong>提示</strong>：如有疑问请联系管理员申诉
  </div>
  <div class="footer">UpdateHub Security System</div>
</div>
</body>
</html>
