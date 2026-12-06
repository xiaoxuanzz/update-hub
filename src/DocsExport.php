<?php
namespace UpdateHub;

/**
 * 把接口文档导出为可直接使用的文件。
 *
 * 四种格式：
 *   md      Markdown，放进 README 就能看
 *   json    机器可读的接口清单，适合生成 SDK / CI 校验
 *   postman Postman Collection v2.1，导入即可发请求
 *   all     打包以上三种 + curl 速查脚本
 *
 * 安全约束：导出内容里的密钥位置一律是占位符，绝不写入真实 Token；
 *         生成过程不落盘到 web 目录，直接以流返回。
 */
class DocsExport
{
    /** @var array buildDocs() 的结果 */
    private array $docs;

    public function __construct(array $docs)
    {
        $this->docs = $docs;
    }

    // ── 入口 ───────────────────────────────────────────────────────

    /**
     * @return array{filename:string, mime:string, body:string}
     */
    public function render(string $format): array
    {
        switch ($format) {
            case 'md':
                return [
                    'filename' => 'updatehub-api-docs.md',
                    'mime'     => 'text/markdown; charset=utf-8',
                    'body'     => $this->toMarkdown(),
                ];
            case 'json':
                return [
                    'filename' => 'updatehub-api-docs.json',
                    'mime'     => 'application/json; charset=utf-8',
                    'body'     => $this->toJson(),
                ];
            case 'postman':
                return [
                    'filename' => 'updatehub-api.postman_collection.json',
                    'mime'     => 'application/json; charset=utf-8',
                    'body'     => $this->toPostman(),
                ];
            case 'all':
                return [
                    'filename' => 'updatehub-api-docs.zip',
                    'mime'     => 'application/zip',
                    'body'     => $this->toZip(),
                ];
            default:
                throw new \InvalidArgumentException('未知格式: ' . $format);
        }
    }

    // ── Markdown ───────────────────────────────────────────────────

    public function toMarkdown(): string
    {
        $d = $this->docs;
        $L = [];

        $L[] = '# ' . $d['name'] . ' ' . $d['version'];
        $L[] = '';
        $L[] = '> 由 UpdateHub 自动导出 · ' . date('Y-m-d H:i:s');
        $L[] = '';
        $L[] = 'Base URL: `' . $d['base'] . '`';
        $L[] = '';

        // 鉴权
        $L[] = '## 鉴权';
        $L[] = '';
        $L[] = '所有请求必须携带 API Key，二选一：';
        $L[] = '';
        $L[] = '```http';
        foreach ($d['auth']['headers'] as $h) {
            $L[] = $h;
        }
        $L[] = '```';
        $L[] = '';
        if (!empty($d['auth']['alt_method'])) {
            $L[] = '> ' . $d['auth']['alt_method'];
            $L[] = '';
        }
        if (!empty($d['auth']['note'])) {
            $L[] = $d['auth']['note'];
            $L[] = '';
        }

        // 权限
        $L[] = '## 权限范围';
        $L[] = '';
        $L[] = '| scope | 说明 |';
        $L[] = '| --- | --- |';
        foreach ($d['scopes'] as $s) {
            $L[] = '| `' . $s['scope'] . '` | ' . $this->cell($s['desc']) . ' |';
        }
        $L[] = '';

        // 目录
        $L[] = '## 接口一览';
        $L[] = '';
        $L[] = '| 方法 | 路径 | 需要的 scope | 说明 |';
        $L[] = '| --- | --- | --- | --- |';
        foreach ($d['endpoints'] as $e) {
            $L[] = '| `' . $e['method'] . '` | `' . $e['path'] . '` | `' . $e['scope'] . '` | '
                 . $this->cell($this->firstSentence($e['desc'])) . ' |';
        }
        $L[] = '';

        // 逐个接口
        $L[] = '## 接口详情';
        $L[] = '';
        foreach ($d['endpoints'] as $e) {
            $L[] = '### ' . $e['method'] . ' ' . $e['path'];
            $L[] = '';
            $L[] = '- **权限**: `' . $e['scope'] . '`';
            $L[] = '- **说明**: ' . $e['desc'];
            $L[] = '';

            if (!empty($e['params'])) {
                $L[] = '| 参数 | 类型 | 必填 | 说明 |';
                $L[] = '| --- | --- | --- | --- |';
                foreach ($e['params'] as $p) {
                    $L[] = '| `' . $p['name'] . '` | ' . ($p['type'] ?? 'string') . ' | '
                         . (!empty($p['required']) ? '是' : '否') . ' | ' . $this->cell($p['desc'] ?? '') . ' |';
                }
                $L[] = '';
            }

            $L[] = '**请求示例**';
            $L[] = '';
            $L[] = '```bash';
            $L[] = $this->curlBlock($e);
            $L[] = '```';
            $L[] = '';

            if (!empty($e['example_response'])) {
                $L[] = '**响应示例**';
                $L[] = '';
                $L[] = '```json';
                $L[] = trim((string)$e['example_response']);
                $L[] = '```';
                $L[] = '';
            }
        }

        // 错误码
        $L[] = '## 错误码';
        $L[] = '';
        $L[] = '失败响应统一为 `{ok:false, error:{code, message, hint}}`，`hint` 给出可执行的修复方向。';
        $L[] = '';
        $L[] = '| 状态码 | 含义 | 典型场景 |';
        $L[] = '| --- | --- | --- |';
        foreach ($d['errors'] as $er) {
            $L[] = '| ' . $er['code'] . ' | ' . $this->cell($er['meaning']) . ' | ' . $this->cell($er['detail']) . ' |';
        }
        $L[] = '';

        // 备注
        if (!empty($d['notes'])) {
            $L[] = '## 注意事项';
            $L[] = '';
            foreach ($d['notes'] as $n) {
                $L[] = '- ' . $n;
            }
            $L[] = '';
        }

        $L[] = '---';
        $L[] = '';
        $L[] = '文档中的 `$KEY` 是 API Key 占位符，请替换为你自己的 `uh_live_...`。';

        return implode("\n", $L) . "\n";
    }

    // ── JSON ───────────────────────────────────────────────────────

    public function toJson(): string
    {
        $d = $this->docs;
        $out = [
            'generator'   => 'UpdateHub',
            'generatedAt' => date('c'),
            'name'        => $d['name'],
            'version'     => $d['version'],
            'baseUrl'     => $d['base'],
            'auth'        => $d['auth'],
            'scopes'      => $d['scopes'],
            'errors'      => $d['errors'],
            'notes'       => $d['notes'] ?? [],
            'endpoints'   => $d['endpoints'],
        ];
        return json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    // ── Postman Collection v2.1 ────────────────────────────────────

    public function toPostman(): string
    {
        $d = $this->docs;
        $base = $d['base'];

        $items = [];
        foreach ($d['endpoints'] as $e) {
            $isPost = strtoupper($e['method']) === 'POST';
            $isUpload = strpos($e['path'], '/upload') !== false;

            // URL：path 拆成段，query 参数逐个列为 disabled
            $pathSegs = array_values(array_filter(explode('/', trim($e['path'], '/')), 'strlen'));
            $query = [];
            foreach ($e['params'] as $p) {
                if (in_array($p['name'], ['add', 'remove', 'block'], true)) continue; // body 字段
                if ($isPost && !$isUpload) continue;                                  // JSON body 字段
                $query[] = [
                    'key'         => $p['name'],
                    'value'       => '',
                    'description' => $p['desc'] ?? '',
                    'disabled'    => empty($p['required']),
                ];
            }

            $url = [
                'raw'  => '{{baseUrl}}' . $e['path'],
                'host' => ['{{baseUrl}}'],
                'path' => $pathSegs,
            ];
            if ($query) $url['query'] = $query;

            $item = [
                'name'        => $e['method'] . ' ' . $e['path'],
                'request'     => [
                    'method'      => strtoupper($e['method']),
                    'header'      => [
                        ['key' => 'X-Api-Key', 'value' => '{{apiKey}}', 'type' => 'text'],
                    ],
                    'url'         => $url,
                    'description' => $e['desc'],
                ],
                'response'    => [],
            ];

            if ($isPost && !$isUpload) {
                $item['request']['header'][] = ['key' => 'Content-Type', 'value' => 'application/json', 'type' => 'text'];
                $sample = $this->extractJsonBody($e);
                $item['request']['body'] = [
                    'mode'     => 'raw',
                    'raw'      => $sample,
                    'options'  => ['raw' => ['language' => 'json']],
                ];
            }

            if ($isUpload) {
                $item['request']['body'] = [
                    'mode'       => 'formdata',
                    'formdata'   => [
                        ['key' => 'file',      'type' => 'file', 'src' => '',   'description' => '要上传的文件'],
                        ['key' => 'slug',      'type' => 'text', 'value' => 'desktop-client'],
                        ['key' => 'version',   'type' => 'text', 'value' => '1.0.0'],
                        ['key' => 'changelog', 'type' => 'text', 'value' => ''],
                        ['key' => 'push',      'type' => 'text', 'value' => '1'],
                    ],
                ];
            }

            if (!empty($e['example_response'])) {
                $item['response'][] = [
                    'name'    => '示例响应',
                    'status'  => 'OK',
                    'code'    => 200,
                    'header'  => [['key' => 'Content-Type', 'value' => 'application/json']],
                    'body'    => (string)$e['example_response'],
                ];
            }

            $items[] = $item;
        }

        $collection = [
            'info' => [
                'name'        => $d['name'] . ' ' . $d['version'],
                'description' => "由 UpdateHub 自动导出 · " . date('Y-m-d H:i')
                               . "\n\n先在本集合的 Variables 里填好 baseUrl 与 apiKey 再发请求。",
                'schema'      => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'variable' => [
                ['key' => 'baseUrl', 'value' => $base,  'type' => 'string'],
                ['key' => 'apiKey',  'value' => '',     'type' => 'string'],
            ],
            'item' => $items,
        ];

        return json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    // ── ZIP ────────────────────────────────────────────────────────

    private function toZip(): string
    {
        if (!class_exists('\ZipArchive')) {
            throw new \RuntimeException('服务器未启用 zip 扩展，无法打包。请分别下载 .md / .json / Postman 文件。');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'uhdocs');
        if ($tmp === false) throw new \RuntimeException('无法创建临时文件');

        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('无法创建压缩包');
        }

        $zip->addFromString('updatehub-api-docs.md', $this->toMarkdown());
        $zip->addFromString('updatehub-api-docs.json', $this->toJson());
        $zip->addFromString('updatehub-api.postman_collection.json', $this->toPostman());
        $zip->addFromString('curl-examples.sh', $this->toCurlScript());
        $zip->addFromString('README.txt', $this->toReadme());
        $zip->close();

        $body = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $body;
    }

    /** 可直接 chmod +x 跑起来的 curl 速查脚本。 */
    private function toCurlScript(): string
    {
        $d = $this->docs;
        $L = [];
        $L[] = '#!/usr/bin/env bash';
        $L[] = '# ' . $d['name'] . ' ' . $d['version'] . ' — curl 速查';
        $L[] = '# 用法：BASE="https://your-domain.com/api/v1" KEY="uh_live_xxx" bash curl-examples.sh';
        $L[] = 'set -u';
        $L[] = '';
        $L[] = 'BASE="${BASE:-' . $d['base'] . '}"';
        $L[] = 'KEY="${KEY:-YOUR_API_KEY_HERE}"';
        $L[] = '';
        $L[] = 'if [ "$KEY" = "YOUR_API_KEY_HERE" ]; then';
        $L[] = '  echo "请先设置 KEY 环境变量：KEY=uh_live_xxx bash curl-examples.sh" >&2';
        $L[] = '  exit 1';
        $L[] = 'fi';
        $L[] = '';
        $L[] = '# 统一携带鉴权头';
        $L[] = 'H=(-H "X-Api-Key: $KEY")';
        $L[] = '';

        foreach ($d['endpoints'] as $e) {
            $L[] = '# ── ' . $e['method'] . ' ' . $e['path'] . ' — ' . $this->firstSentence($e['desc']);
            $L[] = $this->curlBlock($e, '$BASE', '$KEY');
            $L[] = '';
        }

        return implode("\n", $L) . "\n";
    }

    private function toReadme(): string
    {
        return implode("\n", [
            'UpdateHub API 文档包',
            '====================',
            '',
            '文件说明：',
            '  updatehub-api-docs.md                    Markdown 版，可直接放进项目 README',
            '  updatehub-api-docs.json                  机器可读接口清单（生成 SDK / CI 校验用）',
            '  updatehub-api.postman_collection.json    Postman Collection v2.1，导入即用',
            '  curl-examples.sh                         curl 速查脚本',
            '',
            'Postman 使用：',
            '  1. Postman → Import → 选择 postman_collection.json',
            '  2. 打开集合 → Variables → 填 apiKey（uh_live_...），baseUrl 已预填',
            '  3. 选一个请求直接 Send',
            '',
            'curl 使用：',
            '  KEY=uh_live_xxx bash curl-examples.sh',
            '',
            '安全提示：',
            '  本包内所有示例的密钥位置都是占位符，不包含任何真实 Token。',
            '  真实 key 只在控制台创建时显示一次，服务端只保存 SHA-256 哈希。',
            '',
            '生成时间：' . date('Y-m-d H:i:s'),
        ]) . "\n";
    }

    // ── 小工具 ─────────────────────────────────────────────────────

    /** 从 example_curl 里拼出可复制的一行（保留原始换行）。 */
    private function curlBlock(array $e, string $baseVar = '{BASE}', string $keyVar = '$KEY'): string
    {
        $c = (string)($e['example_curl'] ?? '');
        if ($c === '') return '# 无示例';
        // buildDocs 用的是 $KEY / {BASE} 占位，保持原样即可被用户替换
        return trim($c);
    }

    /** 取接口说明的第一句，用于表格与列表。 */
    private function firstSentence(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        $pos = mb_strpos($s, '。');
        if ($pos !== false) return mb_substr($s, 0, $pos + 1);
        return $s;
    }

    /** Markdown 表格单元格：转义竖线，压平换行。 */
    private function cell(string $s): string
    {
        $s = str_replace(["\r\n", "\n", "\r"], ' ', $s);
        return str_replace('|', '\|', trim($s));
    }

    /** 为 POST 接口生成一份最小可用 JSON body。 */
    private function extractJsonBody(array $e): string
    {
        $body = [];
        foreach ($e['params'] as $p) {
            switch ($p['type'] ?? 'string') {
                case 'int':   $body[$p['name']] = 0; break;
                case 'bool':  $body[$p['name']] = false; break;
                case 'array': $body[$p['name']] = []; break;
                default:      $body[$p['name']] = '';
            }
        }
        // 常见接口给一份更贴近真实的样例
        $path = $e['path'];
        if ($path === '/projects') {
            $body = ['name' => 'desktop-client', 'slug' => 'desktop-client', 'description' => '桌面客户端'];
        } elseif ($path === '/push') {
            $body = ['slug' => 'desktop-client', 'version' => '1.8.3'];
        } elseif ($path === '/delete') {
            $body = ['type' => 'version', 'slug' => 'desktop-client', 'version' => '1.8.1'];
        } elseif ($path === '/exts') {
            $body = ['add' => ['dmg'], 'remove' => [], 'block' => ['msi']];
        }
        return json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
