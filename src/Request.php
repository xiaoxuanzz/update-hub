<?php
namespace UpdateHub;

/**
 * 统一的请求体解析。
 *
 * 之前各 Controller 自己写 `json_decode(file_get_contents('php://input')) ?: []`，
 * 两个问题：
 *   1. json_decode 失败和「body 为空」被压成同一个结果，报错变成误导性的
 *      「名称和标识必填」，而真实原因是编码/语法错误；
 *   2. php://input 在 fcgid 下只能读一次，多处读取会拿到空串。
 *
 * 这里集中处理：只读一次、缓存、区分「空 body」与「非法 body」、
 * 并对非 UTF-8 输入给出明确提示（而不是静默失败）。
 */
class Request
{
    private static ?string $raw = null;
    private static ?array  $parsed = null;
    private static ?string $error = null;

    /**
     * 原始 body（只读一次并缓存）。
     *
     * multipart 请求直接返回空串：在 mod_fcgid 下，读 php://input 会让 PHP
     * 放弃填充 $_FILES / $_POST，文件上传就变成「请求体为空」。
     * 上传接口的字段从 $_POST 取，不需要走这里。
     */
    public static function raw(): string
    {
        if (self::$raw !== null) return self::$raw;

        $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (strpos($ct, 'multipart/form-data') !== false) {
            return self::$raw = '';
        }

        self::$raw = (string)@file_get_contents('php://input');
        return self::$raw;
    }

    /**
     * 解析结果。
     * @return array{ok:bool,data:array,error:?string,empty:bool}
     */
    public static function json(): array
    {
        if (self::$parsed !== null) {
            return self::$parsed;
        }

        $raw = self::raw();
        if ($raw === '') {
            return self::$parsed = ['ok' => true, 'data' => [], 'error' => null, 'empty' => true];
        }

        // 非 UTF-8（常见于 GBK 客户端或未声明 charset 的表单）会给出一句能看懂的话
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return self::$parsed = [
                'ok'    => false,
                'data'  => [],
                'error' => '请求体不是 UTF-8 编码，请以 UTF-8 提交 JSON',
                'empty' => false,
            ];
        }

        $data = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::$parsed = [
                'ok'    => false,
                'data'  => [],
                'error' => '请求体不是合法 JSON：' . json_last_error_msg(),
                'empty' => false,
            ];
        }
        if (!is_array($data)) {
            return self::$parsed = [
                'ok'    => false,
                'data'  => [],
                'error' => '请求体必须是 JSON 对象',
                'empty' => false,
            ];
        }

        return self::$parsed = ['ok' => true, 'data' => $data, 'error' => null, 'empty' => false];
    }

    /** 便捷：只要数据（解析失败时返回空数组）。 */
    public static function array(): array
    {
        $r = self::json();
        return $r['data'];
    }

    /** 便捷：解析错误文本，无错误返回 null。 */
    public static function error(): ?string
    {
        $r = self::json();
        return $r['error'];
    }

    /** 合并 $_POST 与 JSON body（表单与 JSON 都支持）。 */
    public static function input(): array
    {
        return array_merge($_POST, self::array());
    }
}
