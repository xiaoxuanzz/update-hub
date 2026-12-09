# UpdateHub

一个轻量级的软件更新管理系统，提供版本发布、下载分发、设备追踪和安全管理功能。

## 功能

- **项目管理**：创建和管理项目、文件夹，支持无限层级嵌套
- **版本管理**：上传版本包，手动推送/取消推送版本，自动清理旧版本
- **下载分发**：公网下载页面，版本检测 API（/check），支持客户端自动更新
- **下载日志**：记录每次下载的 IP、版本、地区、Referer、设备型号、MAC 地址，识别爬虫风险
- **安全中心**：实时监控面板，展示攻击指标、封禁 IP、限流 IP、攻击来源 TOP10、事件时间线，1秒自动刷新
- **白名单管理**：设备列表（按 IP 合并去重）、白名单增删、快速封禁、清除未添加设备
- **限流系统**：全局访问限流（30次/分钟/伪造IP）、真实IP限流（60次/分钟）、下载/检测/登录独立限流，配置项可调
- **攻击防护**：三级攻击状态（正常/防御中/被攻击中），自动封禁公网流量，文件级阻断（不消耗数据库连接）
- **封禁系统**：自动封禁触发限流超过阈值的 IP，解封/解限操作同步清理文件阻断
- **设备追踪**：基于 Client Hints API 准确识别 Windows 10/11，UUID 客户端标识，Cookie + Header 双通道上报
- **移动端适配**：侧边栏折叠，表格横滚，断点到 480px

## 环境要求

- PHP 7.4+
- MySQL 5.7+ / MariaDB 10.3+
- Nginx 或 Apache（推荐 Nginx）
- PDO MySQL 扩展
- fileinfo 扩展（文件上传）

## 快速部署

### 1. 下载源码

将项目文件放置到 Web 服务器的文档根目录，例如 `/var/www/updatehub`。

### 2. 配置 Nginx

```
server {
    listen 80;
    server_name your-domain.com;
    root /var/www/updatehub/public;
    index index.php;

    client_max_body_size 512M;

    location / {
        try_files $uri $uri/ /index.php?route=$uri&$args;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/var/run/php/php7.4-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param PATH_INFO $fastcgi_path_info;
    }
}
```

如果使用 Apache，启用 `mod_rewrite`：

```
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^(.*)$ index.php?route=$1 [QSA,L]
</IfModule>
```

### 3. 配置数据库

创建一个 MySQL 数据库，然后修改 `config.php`：

```php
'db' => [
    'host'     => '127.0.0.1',
    'port'     => 3306,
    'dbname'   => 'updatehub',
    'username' => 'root',
    'password' => 'your_password',
    'charset'  => 'utf8mb4',
],
```

### 4. 设置目录权限

确保以下目录可写：

```
chmod -R 755 data/
chmod -R 755 public/uploads/
```

### 5. 初次访问

访问 `http://your-domain.com/setup` 进入初始化页面，创建管理员账号。

### 6. 计划任务（可选）

如果需要自动清理旧版本的下载日志，可以添加定时任务：

```
0 3 * * * curl -s http://your-domain.com/index.php?route=/api/clean-old >/dev/null 2>&1
```

## 配置说明

`config.php` 中的可选配置项：

| 配置项 | 默认值 | 说明 |
|--------|--------|------|
| token_ttl | 86400 | 登录会话有效期（秒） |
| max_upload_bytes | 536870912 | 最大上传字节数（512MB） |
| allowed_exts | zip,tar,gz,tgz,7z,rar | 允许的上传扩展名 |
| login_limit | 5次/300秒/封禁180秒 | 登录频率限制 |
| dl_limit | 30次/60秒/封禁120秒 | 下载频率限制 |
| access_limit | 30次/60秒/封禁120秒 | 全局访问频率限制 |
| real_limit | 60次/60秒/封禁300秒 | 真实IP访问频率限制 |
| check_limit | 20次/60秒/封禁120秒 | 版本检测频率限制 |

## 目录结构

```
E:\update-hub\
├── config.php       # 全局配置
├── data/            # 数据文件（阻断文件、锁文件、缓存）
├── public/          # Web 入口
│   ├── index.php    # 入口路由
│   ├── assets/      # 静态资源（CSS、JS）
│   └── uploads/     # 上传文件目录
├── src/             # PHP 源码
│   ├── Auth.php     # 认证管理
│   ├── Database.php # 数据库连接
│   ├── Router.php   # 路由器（含安全逻辑）
│   ├── RateLimiter.php # 原子化限流器
│   └── Controller/  # 控制器
│       ├── PageController.php
│       ├── AuthController.php
│       ├── ProjectController.php
│       ├── SettingController.php
│       ├── VersionController.php
│       ├── DownloadController.php
│       ├── SecurityController.php
│       └── WhitelistController.php
└── views/           # 视图模板
    ├── layout.php
    ├── banned.php
    ├── rate_limited.php
    ├── security.php
    └── whitelist.php
```

## 安全机制

- 路由层拦截：所有请求先经过文件级阻断检查（零数据库开销），再经过 MySQL 限流
- 限流分层：伪造 IP 30次/分钟、真实 IP 60次/分钟，白名单和登录用户跳过所有限制
- 攻击检测：60秒内 20+ 次 rate_block 事件触发攻击锁，自动屏蔽公网流量
- 封禁策略：24小时内 3+ 次限流触发自动封禁，封禁 24 小时
- 爬虫识别：27 种爬虫 UA 规则库，爬虫访问返回虚假 1MB 文件



联系作者：https://space.bilibili.com/521205099
如果觉得对你有帮助的，可以支持一下up哦，感激不尽

<img src="https://raw.githubusercontent.com/xiaoxuanzz/zanshang/main/images/wx.png" alt="wx" width="25%">
<img src="https://raw.githubusercontent.com/xiaoxuanzz/zanshang/main/images/zfb.jpg" alt="zfb" width="25%">
