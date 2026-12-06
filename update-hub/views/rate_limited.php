<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>请求过于频繁</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;background:linear-gradient(135deg,#1a1a2e 0%,#16213e 100%);color:#eee;padding:20px}
.wrap{text-align:center;max-width:400px}
.icon{font-size:48px;margin-bottom:12px}
h1{font-size:clamp(1.5rem,5vw,2.5rem);margin-bottom:6px;color:#f59e0b}
p{color:#94a3b8;line-height:1.6;margin-top:8px;font-size:clamp(.85rem,3vw,1rem)}
.countdown{font-size:clamp(2.5rem,7vw,3.5rem);font-weight:700;color:#f59e0b;margin:20px 0 8px;font-family:'Courier New',monospace;letter-spacing:2px}
.countdown span{color:#e94560}
.badge{display:inline-block;background:rgba(245,158,11,.15);color:#f59e0b;padding:4px 14px;border-radius:20px;font-size:.78rem;border:1px solid rgba(245,158,11,.25)}
.msg{margin-top:12px;font-size:.8rem;color:#64748b}
button{display:inline-block;margin-top:20px;padding:10px 28px;background:transparent;color:#f59e0b;border:1px solid rgba(245,158,11,.4);border-radius:6px;cursor:pointer;font-size:.85rem;transition:.2s}
button:hover{background:rgba(245,158,11,.1);border-color:#f59e0b}
</style>
</head>
<body>
<div class="wrap">
  <h1>请求过于频繁</h1>
  <p>当前 IP 请求次数超出限制，已被临时管控</p>
  <div class="countdown" id="countdown">--</div>
  <div class="badge">临时限流 · 自动恢复</div>
  <div class="msg" id="tip">请稍作等待，耐心刷新</div>
  <button onclick="location.reload()">刷新重试</button>
</div>
<script>
(function(){
  var sec = Math.max(<?= (int)($wait ?? 120) ?>, 0);
  var el = document.getElementById('countdown');
  var tip = document.getElementById('tip');
  var endTime = Date.now() + sec * 1000;

  function tick(){
    var remain = Math.max(0, Math.round((endTime - Date.now()) / 1000));
    if(remain <= 0){
      el.textContent = '00:00';
      tip.textContent = '限制已解除，正在刷新...';
      setTimeout(function(){ location.reload(); }, 500);
      return;
    }
    var m = Math.floor(remain / 60);
    var s = remain % 60;
    el.textContent = (m<10?'0':'')+m+':'+(s<10?'0':'')+s;
    setTimeout(tick, 200);
  }
  tick();

  setInterval(function(){
    fetch('/index.php?route=api/rate-status', {cache:'no-store'}).then(function(r){
      if(r.status === 200) location.reload();
    }).catch(function(){});
  }, 5000);

  document.addEventListener('visibilitychange', function(){
    if(!document.hidden) tick();
  });
})();
</script>
</div>
</body>
</html>
