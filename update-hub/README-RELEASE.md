UpdateHub 发布版
================

部署步骤
--------
1. 放到 Web 根目录（或独立站点目录）
2. 确认 PHP 7.4+，扩展：pdo_mysql / mbstring / fileinfo / openssl / zip / session
3. 编辑 config.php，填写 db 段的 host / port / dbname / username / password
4. 确认可写：data/、data/lim/、data/uploads/、public/uploads/
5. 浏览器访问 /setup 创建管理员账号（首次访问自动建表，无需导入 SQL）
6. 登录后到「系统设置」调整上传后缀、安全策略、限流参数

从旧版升级
----------
直接覆盖代码即可，但必须保留：
  data/auth_key     会话加密密钥（删掉会让所有人重新登录）
  public/uploads/   用户已上传的文件
  data/uploads/     历史上传目录
首次访问会自动补齐新增的数据表与字段，无需手动执行 SQL。

关于加密密钥
------------
config.php 的 encryption_key 保持占位值即可，系统会自动生成
data/auth_key（64 位十六进制）。请一并备份。

安全须知
--------
- public/uploads/ 已内置 .htaccess 禁止脚本执行。若用 Nginx，
  请自行添加规则禁止该目录解析 PHP
- 站点在 CDN / 反向代理之后时，必须在「系统设置 → 安全策略 → 可信代理」
  填入代理 IP 或网段，否则拿不到真实客户端 IP
- 外部 API 用密钥鉴权，密钥只在创建时显示一次，服务端只存 SHA-256
- 建议上线后开启 HTTPS，并在 public/.htaccess 取消 HSTS 注释

环境自检
--------
访问 /diagnose.php 查看环境、数据表、后缀策略、安全状态。
public/.htaccess 默认只允许本机访问该文件。